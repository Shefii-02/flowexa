<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;


// ════════════════════════════════════════════════════════════════════════════
// Addon
// ════════════════════════════════════════════════════════════════════════════
class Addon extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'name','slug','description','type','price','price_yearly','billing_cycle','config','is_active',
    ];

    protected $appends = ['group', 'feature_list'];

    protected $casts = [
        'config'    => 'array',
        'is_active' => 'boolean',
        'price'     => 'decimal:2',
        'price_yearly' => 'decimal:2',
    ];

    /** Which feature group this add-on belongs to (for the grouped list); non-limit add-ons go under "Other". */
    public function getGroupAttribute(): array
    {
        if ($this->type === 'module' && !empty($this->config['module']) && ($m = \App\Support\Modules::get($this->config['module']))) {
            return ['key' => 'module', 'title' => 'Features', 'icon' => $m['icon']];
        }
        $g = ($this->type === 'limit' && !empty($this->config['resource'])) ? \App\Support\PlanLimits::groupKeyOf($this->config['resource']) : null;
        return $g ? ['key' => $g, 'title' => \App\Support\PlanLimits::GROUPS[$g][0], 'icon' => \App\Support\PlanLimits::GROUPS[$g][1]] : ['key' => 'other', 'title' => 'Other add-ons', 'icon' => '✨'];
    }

    /** What buying this gives, as short lines for the purchase screen and invoice. */
    public function getFeatureListAttribute(): array
    {
        $c = (array) $this->config; $out = [];
        if ($this->type === 'module' && !empty($c['module']) && ($m = \App\Support\Modules::get($c['module']))) { $out[] = ($m['icon'] ?? '') . ' ' . $m['label'] . ' feature'; }
        if ($this->type === 'limit' && !empty($c['resource'])) { $out[] = '+' . number_format((int) ($c['amount'] ?? 0)) . ' ' . strtolower(\App\Support\PlanLimits::label($c['resource'])); }
        if ($this->type === 'message_pack' && !empty($c['messages'])) { $out[] = '+' . number_format((int) $c['messages']) . ' messages'; }
        if ($this->description) { $out[] = $this->description; }
        return $out;
    }

    public function companyAddons(): HasMany { return $this->hasMany(CompanyAddon::class); }

    public function scopeActive($q) { return $q->where('is_active', true); }
}
