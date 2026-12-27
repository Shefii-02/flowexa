<?php

namespace App\Models;

use App\Models\LeadAssignment;
use App\Models\StaffAvailability;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use PHPOpenSourceSaver\JWTAuth\Contracts\JWTSubject;

class User extends Authenticatable implements JWTSubject
{
    use Notifiable, SoftDeletes;

    protected $fillable = [
        'company_id', 'role_id', 'name', 'email', 'phone',
        'avatar', 'department', 'password', 'is_active',
        'max_leads', 'lead_weight', 'last_login_at', 'portal_access', 'mobile_access', 'ai_access', 'mobile_screens', 'web_screens', 'extra_permissions', 'designation', 'joined_on', 'accessible_user_ids', 'languages',
    ];

    protected $hidden = ['password', 'remember_token'];

    protected $casts = [
        'is_active'       => 'boolean',
        'sessions_revoked_at' => 'datetime',
        'portal_access'   => 'boolean',
        'mobile_access'   => 'boolean',
        'ai_access'       => 'boolean',
        'mobile_screens'  => 'array',
        'web_screens'     => 'array',
        'extra_permissions' => 'array',
        'accessible_user_ids' => 'array',
        'languages'       => 'array',
        'joined_on'       => 'date:Y-m-d',
        'last_login_at'   => 'datetime',
        'email_verified_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        // deactivated → their open leads and follow-ups go to the rest of the team (never blocks the save)
        static::updated(function (User $u) {
            if ($u->wasChanged('is_active') && ! $u->is_active && $u->company_id) {
                try {
                    StaffAvailability::where('staff_id', $u->id)->update(['status' => 'offline', 'is_available' => false, 'is_online' => false]);   // nothing is routed to a deactivated person
                    app(\App\Services\LeadAssignment\LeadHandoverService::class)->handOver((int) $u->company_id, (int) $u->id, 'deactivated', auth()->id());
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('Lead hand-over on deactivation failed: ' . $e->getMessage(), ['user' => $u->id]);
                }
            }
        });
    }

    // ── JWT ───────────────────────────────────────────────────────────────────
    public function getJWTIdentifier(): mixed        { return $this->getKey(); }
    public function getJWTCustomClaims(): array      { return []; }

    // ── Relationships ─────────────────────────────────────────────────────────
    public function company(): BelongsTo  { return $this->belongsTo(Company::class); }
    public function role(): BelongsTo    { return $this->belongsTo(Role::class); }
    public function leads(): HasMany        { return $this->hasMany(Lead::class, 'assigned_to'); }
    public function leadEvents(): HasMany  { return $this->hasMany(LeadEvent::class); }
    public function availability(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(StaffAvailability::class, 'staff_id');
    }
    public function leadAssignments(): HasMany { return $this->hasMany(LeadAssignment::class, 'staff_id'); }
    public function devices(): HasMany { return $this->hasMany(UserDevice::class); }

    // ── Permission helpers ────────────────────────────────────────────────────
    public function isSuperAdmin(): bool
    {
        return $this->role?->name === 'superadmin';
    }

    public function isOwner(): bool
    {
        return $this->role?->name === 'owner';
    }

    public function accessSections(): HasMany { return $this->hasMany(StaffAccessSection::class); }

    /** Assigned access section keys (main first), memoised for the request. */
    public function accessSectionKeys(): array
    {
        if ($this->_sectionKeys !== null) return $this->_sectionKeys;
        $own = $this->accessSections()->orderByDesc('is_main')->pluck('section_key')->all();
        // No personal sections → inherit the role's defaults (Roles → Access sections).
        if (!$own && $this->role && ($this->role->access_main || $this->role->access_subs)) {
            $own = array_values(array_filter(array_merge([$this->role->access_main], $this->role->access_subs ?? [])));
        }
        return $this->_sectionKeys = $own;
    }

    /** Role permissions plus every assigned access section's permissions (see config/access_sections.php). */
    public function effectivePermissions(): array
    {
        if ($this->_effectivePerms !== null) return $this->_effectivePerms;

        $perms = $this->role?->permissions ?? [];
        foreach ($this->accessSectionKeys() as $key) {
            $section = config("access_sections.$key.permissions");
            if (!$section) continue;
            $perms = in_array('*', $section, true)
                ? array_merge($perms, Permission::pluck('key')->all())
                : array_merge($perms, $section);
        }
        // Individual additional access: permissions granted to this one person on top of their role and sections.
        $perms = array_merge($perms, array_values((array) ($this->extra_permissions ?? [])));
        $perms = array_values(array_unique($perms));
        // Manage (create, edit) and Delete in an area include viewing it: whoever holds them also gets that area's View, whether or not it was ticked.
        static $keys = null;
        $keys ??= array_flip(array_column(\Database\Seeders\PermissionsSeeder::catalogue(), 'key'));
        foreach ($perms as $k) {
            if (!is_string($k) || !preg_match('/^(.+)\.(manage|delete)$/', $k, $m)) { continue; }
            foreach ([$m[1] . '.view', $m[1] . '.read'] as $v) { if (isset($keys[$v])) { $perms[] = $v; } }
        }
        $perms = array_values(array_unique($perms));
        // The company's plan caps what its roles can use inside each feature (Plan → Included features → permissions).
        if (!$this->isSuperAdmin() && ($plan = $this->company?->plan) && $plan->permissions !== null) {
            // A feature that is not in the plan's own list but is switched on another way — complimentary for a while, or a bought add-on —
            // brings all its permissions with it; the plan's permission list only caps the features the plan itself includes.
            $e = \App\Support\Entitlements::forCompany($this->company);
            $viaOther = array_merge($e['from_complimentary'] ?? [], $e['from_addons'] ?? []);
            $perms = array_values(array_filter($perms, fn ($k) => $plan->allowsPermission($k) || in_array(\App\Support\Modules::permissionModule($k), $viaOther, true)));
        }
        // Whatever the plan's own permission list says, a permission is only granted while its service is on: in the plan, bought as an add-on, or
        // complimentary and not yet expired. After a complimentary period ends, its permissions disappear on their own.
        if (!$this->isSuperAdmin() && $this->company?->plan_id && $this->company->plan) {
            $perms = \App\Support\Entitlements::onlyAvailable($perms, \App\Support\Entitlements::forCompany($this->company));
        }
        return $this->_effectivePerms = $perms;
    }

    /** Whether this account may use the given channel: 'portal' (web), 'mobile' or 'ai' (AI apps over MCP). Owners/superadmins always can. */
    public function canUseChannel(string $channel): bool
    {
        if ($this->isSuperAdmin() || $this->isOwner()) return true;
        return match ($channel) {
            'mobile' => (bool) $this->mobile_access,
            'ai'     => (bool) $this->ai_access,
            default  => (bool) $this->portal_access,
        };
    }

    /** Whose leads this person may see: themselves plus anyone listed under "Accessible users" on their staff profile. */
    /**
     * Whose HR records (attendance, profiles, salaries, day reports, payroll) this person may see: null = everyone in the company, otherwise
     * their own id plus the people they oversee. Only a role set to "my team only" narrows it; owners and super admins always see everyone.
     */
    public function hrScopeIds(): ?array
    {
        if ($this->isSuperAdmin() || $this->isOwner() || ($this->role?->hr_scope ?? 'company') !== 'team') return null;
        return $this->leadOwnerIds();
    }

    public function leadOwnerIds(): array
    {
        return array_values(array_unique(array_merge([$this->id], array_map('intval', (array) ($this->accessible_user_ids ?? [])))));
    }

    private ?array $_sectionKeys = null;
    private ?array $_effectivePerms = null;

    public function hasPermission(string $permission): bool
    {
        if ($this->isSuperAdmin()) return true;
        return in_array($permission, $this->effectivePermissions(), true);
    }

    public function hasAnyPermission(array $permissions): bool
    {
        if ($this->isSuperAdmin()) return true;
        return !empty(array_intersect($permissions, $this->effectivePermissions()));
    }

    /** Permission key that fully unrestricts each account_type — see StaffAccountAccess. */
    private const ACCOUNT_VIEW_ALL_PERMISSION = [
        'wa_session'        => 'wa_chat.sessions.view_all',
        'phone_number'      => 'inbox.view_all',
        'instagram_account' => 'instagram.view_all',
        'meta_ads_account'  => 'meta_ads.view_all',
    ];

    /**
     * The account ids of the given type this user may see, or null when unrestricted.
     *
     * Restriction is opt-in: a user with the matching "view_all" permission, or one
     * who has never been given any StaffAccountAccess row of this type at all, is
     * unrestricted — so granting a company multiple WA Chat sessions / WA Cloud numbers
     * / Instagram accounts / ad accounts never silently locks existing staff out of
     * everything. Restriction only starts once an admin explicitly grants at least one
     * row for that (user, account_type).
     */
    public function allowedAccountIds(string $type): ?array
    {
        if ($this->isSuperAdmin() || $this->isOwner()) return null;

        $viewAllPermission = self::ACCOUNT_VIEW_ALL_PERMISSION[$type] ?? null;
        if ($viewAllPermission && $this->hasPermission($viewAllPermission)) return null;

        $ids = StaffAccountAccess::where('user_id', $this->id)->where('account_type', $type)->pluck('account_id');
        return $ids->isEmpty() ? null : $ids->all();
    }

    // ── Scopes ────────────────────────────────────────────────────────────────
    public function scopeActive($q)  { return $q->where('is_active', true); }
    public function scopeForCompany($q, int $companyId) { return $q->where('company_id', $companyId); }
}
