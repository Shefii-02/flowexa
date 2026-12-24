<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

// ════════════════════════════════════════════════════════════════════════════
// FlowNode
// ════════════════════════════════════════════════════════════════════════════
class FlowNode extends Model
{
    protected $fillable = [
        'company_id',
        'flow_builder_id',
        'parent_id',
        'title',
        'message',
        'option_description',
        'options_prompt',
        'show_shortcuts',
        'multi_messages',
        'type',
        'reply_id',
        'redirect_to_reply_id',
        'lead_category', 'lead_categories', 'capture_mode', 'capture_topic', 'send_with_parent',
        'sort_order',
        'is_active',
        'media_type',
        'media_url',
        'media_id',
        'media_caption',
        'media_filename',
        'location_lat',
        'location_lng',
        'location_name',
        'location_address',
        'dynamic_api_url',
        'dynamic_api_method',
        'dynamic_api_headers',
        'dynamic_label_field',
        'dynamic_value_field',
        'dynamic_description_field',
        'dynamic_image_field',
        'dynamic_subtitle_field',
        'trigger_count',
        'is_dead_end',
        // survey / template nodes (columns existed but were never mass-assignable, so the chosen form/template was dropped)
        'survey_form_id',
        'wa_template_id',
        'ai_agent_id',
        'ai_kb_ids',
        // interactive header / footer / list button label / non-reply buttons
        'header_type',
        'header_text',
        'footer_text',
        'list_button_label',
        'action_buttons',
        'canvas_x',
        'canvas_y',
    ];

    // protected $fillable = [
    //     'company_id',
    //     'parent_id',
    //     'title',
    //     'message',
    //     'type',
    //     'reply_id',
    //     'lead_category',
    //     'sort_order',
    //     'is_active',
    //     'trigger_count',
    // ];

    protected $casts = [
        'is_active'     => 'boolean',
        'sort_order'    => 'integer',
        'trigger_count' => 'integer',
        'multi_messages' => 'array',
        'location_lat'   => 'float',
        'location_lng'   => 'float',
        'is_dead_end' => 'boolean',
        'action_buttons' => 'array',
        'lead_categories' => 'array',
        'send_with_parent' => 'boolean',
        'show_shortcuts' => 'boolean',
        'ai_kb_ids'      => 'array',
        'canvas_x'       => 'float',
        'canvas_y'       => 'float',
    ];


    // ── Relationships ─────────────────────────────────────────────────────────
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
    public function parent(): BelongsTo
    {
        return $this->belongsTo(FlowNode::class, 'parent_id');
    }
    public function children(): HasMany
    {
        return $this->hasMany(FlowNode::class, 'parent_id')->orderBy('sort_order');
    }
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class, 'flow_node_id');
    }
    public function sessions(): HasMany
    {
        return $this->hasMany(FlowSession::class, 'current_node_id');
    }

    // ── Scopes ────────────────────────────────────────────────────────────────
    public function scopeActive($q)
    {
        return $q->where('is_active', true);
    }
    public function scopeRoots($q)
    {
        return $q->whereNull('parent_id');
    }
    public function scopeOrdered($q)
    {
        return $q->orderBy('sort_order');
    }

    // ── Helpers ───────────────────────────────────────────────────────────────
    public function isButton(): bool
    {
        return $this->type === 'button';
    }
    public function isList(): bool
    {
        return $this->type === 'list';
    }
    public function isText(): bool
    {
        return $this->type === 'text';
    }

    /**
     * A "Knowledge Base" node hands the conversation over to the RAG-powered AI agent —
     * once a customer reaches it, their free-text messages are answered from the company's
     * knowledge base instead of being matched against fixed child button/list options, until
     * they type "menu" to go back. See WebhookService::matchTextToNode().
     */
    public function isKnowledgeBase(): bool
    {
        return $this->type === 'knowledge_base';
    }

    public function maxChildren(): int
    {
        return match ($this->type) {
            'button' => 3,
            'list'   => 10,
            default  => 0,
        };
    }

    public function builder()
    {
        return $this->belongsTo(FlowBuilder::class, 'flow_builder_id');
    }

    public function hasMultipleMessages(): bool
    {
        return !empty($this->multi_messages) && count($this->multi_messages) > 0;
    }


    public function mediaAssets()
    {
        return $this->hasMany(MediaAsset::class);
    }

    /** Does tapping / reaching this node capture the customer — as a lead, or as an "other conversation" held for review? */
    public function capturesContact(): bool
    {
        return $this->capture_mode === 'other' || filled($this->lead_category) || !empty($this->lead_categories);
    }

    /** Every category a captured lead gets: the chosen list, or the single older category. */
    public function captureCategories(): array
    {
        $list = array_values(array_filter(array_map(fn ($c) => trim((string) $c), (array) ($this->lead_categories ?? []))));
        return $list ?: array_values(array_filter([trim((string) $this->lead_category)]));
    }

    /** Children shown as buttons / list rows (the "extra cards" are not options). */
    public function optionChildren()
    {
        return $this->children()->where('is_active', true)->where('send_with_parent', false)->orderBy('sort_order');
    }

    /** Extra cards sent right after this node's message, in order (at most 3). */
    public function cardChildren()
    {
        return $this->children()->where('is_active', true)->where('send_with_parent', true)->orderBy('sort_order')->limit(3);
    }
}
