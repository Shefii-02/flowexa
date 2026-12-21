<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One user's connection of one AI app to one company. Tokens are stored only as SHA-256 hashes. */
class McpOAuthGrant extends Model
{
    /** client_id prefix of a grant that is an API key (tzk_ token, created in the portal) rather than an OAuth connection. */
    public const KEY_CLIENT_PREFIX = 'apikey_';

    protected $table = 'mcp_oauth_grants';
    protected $fillable = [
        'user_id', 'company_id', 'client_id', 'client_name', 'scopes', 'access_hash', 'access_expires_at',
        'refresh_hash', 'refresh_expires_at', 'last_used_at', 'revoked_at', 'prev_refresh_hash', 'rotated_at', 'key_encrypted',
    ];
    protected $hidden = ['access_hash', 'refresh_hash', 'prev_refresh_hash', 'key_encrypted'];
    protected $casts = [
        'scopes' => 'array', 'access_expires_at' => 'datetime', 'refresh_expires_at' => 'datetime',
        'last_used_at' => 'datetime', 'revoked_at' => 'datetime', 'rotated_at' => 'datetime',
    ];

    public function user(): BelongsTo { return $this->belongsTo(User::class); }

    /** Write includes read; send is separate. */
    public function hasScope(string $scope): bool
    {
        $have = (array) $this->scopes;
        if (in_array($scope, $have, true)) return true;
        return $scope === 'teamzo.read' && in_array('teamzo.write', $have, true);
    }

    public function isApiKey(): bool { return str_starts_with((string) $this->client_id, self::KEY_CLIENT_PREFIX); }

    public function isActive(): bool { return $this->revoked_at === null; }
}
