<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class McpOAuthCode extends Model
{
    protected $table = 'mcp_oauth_codes';
    protected $fillable = ['code_hash', 'client_id', 'user_id', 'company_id', 'redirect_uri', 'code_challenge', 'scopes', 'expires_at', 'used_at'];
    protected $casts = ['scopes' => 'array', 'expires_at' => 'datetime', 'used_at' => 'datetime'];
}
