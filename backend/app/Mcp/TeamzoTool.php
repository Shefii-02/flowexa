<?php

namespace App\Mcp;

use App\Models\McpOAuthGrant;
use App\Models\McpToolSetting;
use App\Models\User;
use App\Support\AccessGate;
use App\Support\Entitlements;
use App\Support\PlanLimits;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Support\ValidationMessages;
use Throwable;

/**
 * Base for every Teamzo MCP tool. A subclass declares what it needs and implements run(); handle() is final and, on every
 * call, re-reads the current state and runs the gates in this order:
 *   feature switched on for the company (McpToolSetting) → grant scope → plan module → role permission (any-of) → plan limit.
 * It then calls run() as the grant's user, turns the result into an MCP response and writes a `tool_call` row to the
 * activity log (refusals and failures included). Raw exception text never reaches the AI app or the log.
 */
abstract class TeamzoTool extends Tool
{
    /** teamzo.read | teamzo.write | teamzo.send | teamzo.delete (write includes read; send and delete are separate and off unless the person ticked them). */
    protected string $scope = 'teamzo.read';

    /** Modules::REGISTRY key the company's plan must include, or null for none. */
    protected ?string $module = null;

    /** The user needs any one of these permissions; empty = no permission check. */
    protected array $permissions = [];

    /** PlanLimits::REGISTRY key checked before a create, or null. */
    protected ?string $planLimit = null;

    /** True for a tool the company cannot switch off (whoami): always listed, never refused as switched off. */
    protected bool $alwaysOn = false;

    public const MSG_SWITCHED_OFF = 'This feature is switched off for your company.';
    public const MSG_NOT_SIGNED_IN = 'This AI connection is not signed in to Teamzo any more. Reconnect it and try again.';
    public const MSG_NO_WRITE = 'Your AI connection does not have permission to make changes in Teamzo. Reconnect it and allow changes to do this.';
    public const MSG_NO_SEND = 'Your AI connection is not allowed to send messages or spend from your wallet. Reconnect it and allow sending to do this.';
    public const MSG_NO_DELETE = 'Your AI connection is not allowed to delete things in Teamzo. Reconnect it and allow deleting to do this.';
    public const MSG_NO_READ = 'Your AI connection does not have access to read your Teamzo data. Reconnect it to continue.';
    public const MSG_NOT_FOUND = 'Not found.';
    public const MSG_UNEXPECTED = 'Something went wrong while doing this in Teamzo. Please try again.';

    /** The work itself, run only after every gate passed. Return an array (sent as JSON text) or a Response. */
    abstract protected function run(Request $request, User $user): array|Response|ResponseFactory;

    // ── Public description, for tools/list filtering and the settings catalogue ──────────────────────────────
    public function scope(): string { return $this->scope; }
    public function moduleKey(): ?string { return $this->module; }
    public function permissions(): array { return $this->permissions; }
    public function planLimitKey(): ?string { return $this->planLimit; }
    public function alwaysOn(): bool { return $this->alwaysOn; }

    /** Whether the company has this tool switched on (read fresh; a missing row means on). Used by tools/list and the gate. */
    public function enabledFor(int $companyId): bool
    {
        return $this->alwaysOn || McpToolSetting::isEnabled($companyId, $this->name());
    }

    final public function handle(Request $request): Response|ResponseFactory
    {
        $started = hrtime(true);
        $grant = request()->attributes->get('mcp_grant');
        $grant = $grant instanceof McpOAuthGrant ? $grant : null;
        $user = null;
        $logError = null;
        $result = null;

        try {
            [$user, $refusal] = $this->gate($grant);
            if ($refusal !== null) {
                $response = Response::error($refusal);
            } else {
                $result = $this->run($request, $user);
                $response = is_array($result) ? Response::text(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)) : $result;
            }
        } catch (ModelNotFoundException) {
            $response = Response::error(self::MSG_NOT_FOUND);
        } catch (ValidationException $e) {
            $response = Response::error(ValidationMessages::from($e));
        } catch (Throwable $e) {
            if (($message = $this->userFacingError($e)) !== null) {
                $response = Response::error($message);   // logged with this same message
            } else {
                report($e);
                $response = Response::error(self::MSG_UNEXPECTED);
                $logError = 'Unexpected error';
            }
        }

        $isError = $this->isError($response);
        $this->log($grant, $user, $request, $isError ? ($logError ?? $this->text($response)) : null, $isError ? null : $result, $started);

        return $response;
    }

    /** @return array{0: ?User, 1: ?string} the grant's user and, when refused, the sentence to give the AI app */
    private function gate(?McpOAuthGrant $grant): array
    {
        if (!$grant || !$grant->isActive()) { return [null, self::MSG_NOT_SIGNED_IN]; }

        // Fresh from the database every call: role permissions, plan and switches are read as they are now (nothing cached on the token).
        $user = User::find($grant->user_id);
        if (!$user || (int) $user->company_id !== (int) $grant->company_id) { return [null, self::MSG_NOT_SIGNED_IN]; }
        McpToolSetting::forgetCache();
        Entitlements::forget();
        if (method_exists(PlanLimits::class, 'forgetCache')) { PlanLimits::forgetCache(); }

        if (!$this->enabledFor((int) $grant->company_id)) { return [$user, self::MSG_SWITCHED_OFF]; }
        if (!$grant->hasScope($this->scope)) {
            return [$user, match ($this->scope) { 'teamzo.write' => self::MSG_NO_WRITE, 'teamzo.send' => self::MSG_NO_SEND, 'teamzo.delete' => self::MSG_NO_DELETE, default => self::MSG_NO_READ }];
        }
        if ($this->module !== null && ($deny = AccessGate::module($user, $this->module))) { return [$user, $deny['message']]; }
        if ($this->permissions && ($deny = AccessGate::permission($user, $this->permissions))) { return [$user, $deny['message']]; }
        if ($this->planLimit !== null && ($deny = AccessGate::planLimit($user, $this->planLimit))) { return [$user, $deny['message']]; }

        return [$user, null];
    }

    private function log(?McpOAuthGrant $grant, ?User $user, Request $request, ?string $error, mixed $result, int $started): void
    {
        try {
            McpActivity::record('tool_call', [
                'grant_id'       => $grant?->id,
                'user_id'        => $grant?->user_id ?? $user?->id,
                'company_id'     => $grant?->company_id ?? $user?->company_id,
                'client_name'    => $grant?->client_name,
                'module'         => $this->module,
                'tool'           => $this->name(),
                'arguments'      => $request->all(),
                'result_summary' => is_array($result) ? $this->summarize($result) : null,
                'ok'             => $error === null,
                'error'          => $error === null ? null : mb_substr($error, 0, 500),
                'duration_ms'    => (int) round((hrtime(true) - $started) / 1e6),
            ]);
        } catch (Throwable $e) {
            report($e);   // a failed log write must not change what the AI app gets back
        }
    }

    /** One line for the activity log; override for a better one. Default: "N items" for list results. */
    protected function summarize(array $result): ?string
    {
        return isset($result['items']) && is_array($result['items']) ? count($result['items']) . ' items' : null;
    }

    /**
     * A message safe and useful to show the user for an exception the tool's own service layer throws on purpose, or null to treat it
     * as unexpected (reported, generic message). Subclasses opt in to their module's exception types.
     */
    protected function userFacingError(Throwable $e): ?string
    {
        return null;
    }

    private function isError(Response|ResponseFactory $r): bool
    {
        return $r instanceof ResponseFactory ? $r->responses()->contains(fn (Response $x) => $x->isError()) : $r->isError();
    }

    private function text(Response|ResponseFactory $r): string
    {
        $first = $r instanceof ResponseFactory ? $r->responses()->first() : $r;
        return $first ? (string) $first->content() : '';
    }

    // ── Helpers for subclasses ─────────────────────────────────────────────────────────────────────────────

    /** The connection this call came in on (set by the mcp.auth middleware). Only valid inside run(). */
    protected function grant(): McpOAuthGrant
    {
        return request()->attributes->get('mcp_grant');
    }

    /** The `cursor` and `limit` inputs every list tool takes; spread into schema(). */
    protected function pageSchema(JsonSchema $schema): array
    {
        return [
            'cursor' => $schema->string()->description('Opaque cursor from a previous next_cursor, to get the next page.'),
            'limit'  => $schema->integer()->min(1)->max(50)->description('Items per page, 20 by default, 50 at most.'),
        ];
    }

    /** Page number from the opaque `cursor` (base64 of the page number) and page size from `limit` (default 20, 1..50). */
    protected function page(Request $r): array
    {
        $cursor = $r->get('cursor');
        $decoded = is_string($cursor) ? base64_decode($cursor, true) : false;
        $page = ($decoded !== false && ctype_digit($decoded) && (int) $decoded >= 1) ? (int) $decoded : 1;
        $limit = $r->get('limit');
        $perPage = is_numeric($limit) ? max(1, min(50, (int) $limit)) : 20;
        return ['page' => $page, 'per_page' => $perPage];
    }

    /** A list result: {items, next_cursor (null on the last page), total}. `$shape` turns one row into what the AI app sees. */
    protected function paginated(LengthAwarePaginator $p, callable $shape): array
    {
        return [
            'items'       => array_values(array_map($shape, $p->items())),
            'next_cursor' => $p->hasMorePages() ? base64_encode((string) ($p->currentPage() + 1)) : null,
            'total'       => $p->total(),
        ];
    }

    /** A link into the Teamzo web app, e.g. portalUrl('/leads/12'). */
    protected function portalUrl(string $path): string
    {
        return rtrim((string) config('app.frontend_url'), '/') . '/' . ltrim($path, '/');
    }
}
