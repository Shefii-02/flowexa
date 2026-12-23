<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per (person + call) that was refused with a 403 — what the company admin sees under Settings → Access denied, so they
 * can tell which staff member hit which wall, what permission would open it and how to fix it. Repeats bump `hits`.
 */
class PermissionDenial extends Model
{
    protected $fillable = [
        'company_id', 'user_id', 'actor_role', 'method', 'path', 'route_name', 'client', 'error_code', 'message',
        'required_permission', 'solution', 'hits', 'status', 'solved_at', 'solved_by', 'last_at',
    ];

    protected $casts = ['solved_at' => 'datetime', 'last_at' => 'datetime'];

    public function user(): BelongsTo { return $this->belongsTo(User::class); }

    /**
     * Plain-words fix for the admin, from what the refusal said.
     * @param string[] $perms
     */
    public static function solutionFor(?string $errorCode, array $perms, ?string $role, ?string $section = null): string
    {
        $who = $role ? "the \"{$role}\" role" : 'their role';

        return match (true) {
            $errorCode === 'section_not_available'
                => 'This menu section is hidden for the person. Turn it on in Staff access (or Settings → Mobile App for the layout), then ask them to reload.',
            $errorCode === 'module_not_available' || $errorCode === 'plan_limit_reached'
                => 'The company plan does not include this. Upgrade the plan or buy the add-on from Billing.',
            $errorCode === 'view_as_read_only'
                => 'Nothing to fix: the person was viewing in read-only "View as" mode.',
            $perms !== []
                => 'Open Settings → Permissions and give ' . $who . ' ' . (count($perms) > 1 ? 'any one of: ' : 'the permission: ') . implode(', ', $perms)
                    . '. Or change the person\'s role in Staff.',
            default
                => 'This action is for the company owner or a company admin. Give the person the Company admin access section in Staff access if they should do it.',
        };
    }
}
