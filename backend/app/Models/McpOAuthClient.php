<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class McpOAuthClient extends Model
{
    protected $table = 'mcp_oauth_clients';
    protected $fillable = ['client_id', 'name', 'redirect_uris', 'created_ip'];
    protected $casts = ['redirect_uris' => 'array'];
}
