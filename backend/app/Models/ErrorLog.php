<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per uncaught exception the app reported, tagged with whichever
 * company/user was making the request — lets superadmin see "what bug did
 * this specific company hit" instead of grepping the shared laravel.log.
 */
class ErrorLog extends Model
{
    const UPDATED_AT = null;

    /** 'laravel' (default) | 'frontend' — see the migration for why. */
    const SOURCE_LARAVEL  = 'laravel';
    const SOURCE_FRONTEND = 'frontend';

    /** Which client made the failing request: the phone app sends `X-Client: mobile`, anything else on the API is the website. Null for commands and queue jobs. */
    public static function clientOf(?\Illuminate\Http\Request $request): ?string
    {
        if (!$request || (app()->runningInConsole() && !app()->runningUnitTests())) { return null; }

        return strtolower((string) $request->header('X-Client')) === 'mobile' ? 'app' : 'portal';
    }

    protected $fillable = [
        'company_id', 'user_id', 'actor_role', 'source', 'client', 'exception_class', 'message',
        'file', 'line', 'trace', 'method', 'url', 'user_agent', 'status_code', 'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
