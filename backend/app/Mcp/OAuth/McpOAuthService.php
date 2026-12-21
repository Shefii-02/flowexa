<?php

namespace App\Mcp\OAuth;

use App\Mcp\McpActivity;
use App\Models\McpOAuthClient;
use App\Models\McpOAuthCode;
use App\Models\McpOAuthGrant;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * OAuth 2.1 authorization server for the MCP connector: public clients, PKCE (S256) only,
 * single-use 60 s codes, opaque `tzm_` tokens stored only as SHA-256 hashes, rotating refresh
 * tokens with reuse detection (replaying a rotated refresh token revokes the whole grant).
 * One grant row per user + client; re-connecting replaces it.
 */
class McpOAuthService
{
    public const SCOPES = OAuthMetadataController::SCOPES;
    public const KEY_PREFIX = 'tzk_';
    public const CODE_TTL = 60;
    public const ACCESS_TTL = 3600;
    public const REFRESH_TTL_DAYS = 30;
    /** Seconds after a rotation during which replaying the previous refresh token is refused without revoking (parallel refreshes). */
    public const REFRESH_GRACE = 30;

    /** Validates an authorize request (also re-checked on approve/deny). Client and redirect first, so later errors may be redirected. */
    public function validateAuthorizeRequest(array $q): McpOAuthClient
    {
        $clientId = $q['client_id'] ?? null;
        $client = is_string($clientId) && $clientId !== '' ? McpOAuthClient::where('client_id', $clientId)->first() : null;
        if (! $client) {
            throw new OAuthException('invalid_request', 'Unknown client_id.');
        }
        $redirect = $q['redirect_uri'] ?? null;
        if (! is_string($redirect) || ! in_array($redirect, (array) $client->redirect_uris, true) || ! ClientRegistrationController::validRedirect($redirect)) {
            throw new OAuthException('invalid_request', 'redirect_uri is not registered for this client.');
        }

        // From here the redirect_uri is trusted: errors can go back to the client.
        if (($q['response_type'] ?? null) !== 'code') {
            throw new OAuthException('unsupported_response_type', 'response_type must be code.', true);
        }
        if (($q['code_challenge_method'] ?? null) !== 'S256') {
            throw new OAuthException('invalid_request', 'code_challenge_method must be S256.', true);
        }
        $challenge = $q['code_challenge'] ?? null;
        if (! is_string($challenge) || ! preg_match('/^[A-Za-z0-9_-]{43,128}$/', $challenge)) {
            throw new OAuthException('invalid_request', 'code_challenge is missing or malformed.', true);
        }
        $state = $q['state'] ?? null;
        if (! is_string($state) || $state === '' || strlen($state) > 500) {
            throw new OAuthException('invalid_request', 'state is required.', true);
        }
        if (isset($q['scope'])) {
            $scopes = is_string($q['scope']) ? preg_split('/\s+/', trim($q['scope']), -1, PREG_SPLIT_NO_EMPTY) : null;
            if ($scopes === null || array_diff($scopes, self::SCOPES)) {
                throw new OAuthException('invalid_scope', 'Unknown scope requested.', true);
            }
        }

        return $client;
    }

    /** Scopes in canonical order with teamzo.read always included. Unknown scopes are the caller's job to refuse. */
    public static function normalizeScopes(array $scopes): array
    {
        return array_values(array_intersect(self::SCOPES, array_merge(['teamzo.read'], $scopes)));
    }

    /** Creates (or replaces) the user's grant for this client: tokens cleared, not revoked, new scopes. */
    public function connect(User $u, McpOAuthClient $c, array $scopes): McpOAuthGrant
    {
        $grant = McpOAuthGrant::updateOrCreate(
            ['user_id' => $u->id, 'client_id' => $c->client_id],
            [
                'company_id' => $u->company_id, 'client_name' => $c->name, 'scopes' => self::normalizeScopes($scopes),
                'access_hash' => null, 'access_expires_at' => null, 'refresh_hash' => null, 'refresh_expires_at' => null,
                'revoked_at' => null, 'prev_refresh_hash' => null, 'rotated_at' => null,
            ],
        );
        // A re-connect reuses the row, so restart its clock: "log out everywhere" compares sessions_revoked_at with created_at.
        if (! $grant->wasRecentlyCreated) {
            $grant->forceFill(['created_at' => now()])->save();
        }
        McpActivity::record('connected', ['grant_id' => $grant->id, 'user_id' => $u->id, 'company_id' => $u->company_id, 'client_name' => $c->name]);
        return $grant;
    }

    /** Returns the plain code; only its hash is stored. */
    public function issueCode(User $u, McpOAuthClient $c, string $redirectUri, string $challenge, array $scopes): string
    {
        $code = Str::random(48);
        McpOAuthCode::create([
            'code_hash' => self::hash($code), 'client_id' => $c->client_id, 'user_id' => $u->id, 'company_id' => $u->company_id,
            'redirect_uri' => $redirectUri, 'code_challenge' => $challenge, 'scopes' => self::normalizeScopes($scopes),
            'expires_at' => now()->addSeconds(self::CODE_TTL),
        ]);
        return $code;
    }

    public function exchangeCode(#[\SensitiveParameter] string $code, string $clientId, string $redirectUri, #[\SensitiveParameter] string $verifier): array
    {
        $result = DB::transaction(function () use ($code, $clientId, $redirectUri, $verifier) {
            $used = new OAuthException('invalid_grant', 'The authorization code is invalid or was already used.');
            $row = McpOAuthCode::where('code_hash', self::hash($code))->lockForUpdate()->first();
            if (! $row) return $used;
            if ($row->used_at !== null) {
                // RFC 6749 §4.1.2: a replayed code means it leaked; revoke what it produced.
                $grant = McpOAuthGrant::where('user_id', $row->user_id)->where('client_id', $row->client_id)->lockForUpdate()->first();
                if ($grant && $grant->isActive()) $this->revokeGrant($grant, 'Authorization code reused; connection revoked.');
                return $used;
            }
            // Burn it on first presentation, whatever happens next (no second guesses at the verifier).
            if (McpOAuthCode::whereKey($row->id)->whereNull('used_at')->update(['used_at' => now()]) !== 1) return $used;

            if ($row->expires_at->isPast()) {
                return new OAuthException('invalid_grant', 'The authorization code has expired.');
            }
            if (! hash_equals($row->client_id, $clientId) || ! hash_equals($row->redirect_uri, $redirectUri)) {
                return new OAuthException('invalid_grant', 'client_id or redirect_uri does not match the authorization request.');
            }
            if (! preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) || ! hash_equals($row->code_challenge, self::challengeFor($verifier))) {
                return new OAuthException('invalid_grant', 'PKCE verification failed.');
            }
            $grant = McpOAuthGrant::where('user_id', $row->user_id)->where('client_id', $row->client_id)->lockForUpdate()->first();
            if (! $grant || ! $grant->isActive() || (int) $grant->company_id !== (int) $row->company_id || ! $this->userActive((int) $row->user_id)) {
                return new OAuthException('invalid_grant', 'This connection is no longer active.');
            }

            $grant->scopes = $row->scopes;
            return $this->issueTokens($grant, null);
        });

        // Thrown outside the transaction so the code stays burned.
        if ($result instanceof OAuthException) throw $result;
        return $result;
    }

    public function refresh(#[\SensitiveParameter] string $refreshToken, string $clientId): array
    {
        $hash = self::hash($refreshToken);
        $result = DB::transaction(function () use ($hash, $clientId) {
            $grant = McpOAuthGrant::where('refresh_hash', $hash)->lockForUpdate()->first();
            if (! $grant) {
                // A rotated-out refresh token being replayed: assume theft and kill the whole connection — unless it is
                // within REFRESH_GRACE seconds of the rotation, which is an AI app refreshing in parallel, not a thief.
                // prev_refresh_hash is indexed, so this locks one row, not the table.
                $stale = McpOAuthGrant::where('prev_refresh_hash', $hash)->lockForUpdate()->first();
                $rotatedAt = $stale?->rotated_at?->getTimestamp() ?? 0;
                if ($stale && $stale->isActive() && now()->getTimestamp() - $rotatedAt > self::REFRESH_GRACE) {
                    $this->revokeGrant($stale, 'Refresh token reused; connection revoked.');
                }
                return null;
            }
            if (! $grant->isActive() || ! hash_equals($grant->client_id, $clientId)
                || ! $grant->refresh_expires_at || $grant->refresh_expires_at->isPast() || ! $this->userActive((int) $grant->user_id)) {
                return null;
            }
            return $this->issueTokens($grant, $hash);
        });

        // Thrown outside the transaction so a reuse revocation is committed, not rolled back.
        if ($result === null) {
            throw new OAuthException('invalid_grant', 'The refresh token is invalid, expired or revoked.');
        }
        return $result;
    }

    /** RFC 7009: accepts an access or refresh token; unknown tokens are ignored. */
    public function revoke(#[\SensitiveParameter] string $token, ?string $clientId = null): void
    {
        $hash = self::hash($token);
        $grant = McpOAuthGrant::where('access_hash', $hash)->orWhere('refresh_hash', $hash)->first();
        if (! $grant || ! $grant->isActive()) return;
        if ($clientId !== null && ! hash_equals($grant->client_id, $clientId)) return;
        $this->revokeGrant($grant, 'Revoked by the AI app.');
    }

    /** The active grant behind a bearer token (`tzm_` OAuth access token or `tzk_` API key), or null if unknown, expired or revoked. */
    public function resolveAccessToken(#[\SensitiveParameter] string $bearer): ?McpOAuthGrant
    {
        $isKey = str_starts_with($bearer, self::KEY_PREFIX);
        if (! $isKey && ! str_starts_with($bearer, 'tzm_')) return null;
        $hash = self::hash($bearer);
        $grant = McpOAuthGrant::where('access_hash', $hash)->whereNull('revoked_at')->first();
        if (! $grant || ! hash_equals((string) $grant->access_hash, $hash)) return null;
        // An API key is a grant whose client_id starts with `apikey_`; it may carry an optional expiry, an OAuth token must have one.
        if ($isKey !== $grant->isApiKey()) return null;
        if ($grant->access_expires_at ? $grant->access_expires_at->isPast() : ! $isKey) return null;
        return $grant;
    }

    /** Creates an API key for the user. Returns the grant and the plain key, which is shown once and never stored. */
    public function createApiKey(User $u, string $name, array $scopes, ?\DateTimeInterface $expiresAt): array
    {
        $plain = self::KEY_PREFIX . Str::random(48);
        $grant = McpOAuthGrant::create([
            'user_id' => $u->id, 'company_id' => $u->company_id, 'client_id' => McpOAuthGrant::KEY_CLIENT_PREFIX . Str::lower(Str::random(16)),
            'client_name' => $name, 'scopes' => self::normalizeScopes($scopes),
            'access_hash' => self::hash($plain), 'access_expires_at' => $expiresAt, 'key_encrypted' => Crypt::encryptString($plain),
        ]);
        McpActivity::record('connected', [
            'grant_id' => $grant->id, 'user_id' => $u->id, 'company_id' => $u->company_id, 'client_name' => $name,
            'result_summary' => 'API key created',
        ]);
        return [$grant, $plain];
    }

    public static function challengeFor(#[\SensitiveParameter] string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    public static function hash(#[\SensitiveParameter] string $token): string { return hash('sha256', $token); }

    // ── internals ──────────────────────────────────────────────────────────
    /** $rotatedFrom is the refresh hash being rotated out (null on a code exchange). */
    private function issueTokens(McpOAuthGrant $grant, ?string $rotatedFrom): array
    {
        $access = 'tzm_' . Str::random(48);
        $refresh = 'tzm_' . Str::random(48);
        $grant->forceFill([
            'access_hash' => self::hash($access), 'access_expires_at' => now()->addSeconds(self::ACCESS_TTL),
            'refresh_hash' => self::hash($refresh), 'refresh_expires_at' => now()->addDays(self::REFRESH_TTL_DAYS),
            'prev_refresh_hash' => $rotatedFrom, 'rotated_at' => $rotatedFrom === null ? null : now(),
        ])->save();

        return [
            'access_token' => $access, 'token_type' => 'Bearer', 'expires_in' => self::ACCESS_TTL,
            'refresh_token' => $refresh, 'scope' => implode(' ', (array) $grant->scopes),
        ];
    }

    /** Marks the grant revoked (its tokens stop working at once) and writes a `revoked` activity row. */
    public function revokeGrant(McpOAuthGrant $grant, string $why): void
    {
        $grant->forceFill(['revoked_at' => now()])->save();
        McpActivity::record('revoked', [
            'grant_id' => $grant->id, 'user_id' => $grant->user_id, 'company_id' => $grant->company_id,
            'client_name' => $grant->client_name, 'result_summary' => $why,
        ]);
    }

    private function userActive(int $userId): bool
    {
        return (bool) User::whereKey($userId)->value('is_active');
    }
}
