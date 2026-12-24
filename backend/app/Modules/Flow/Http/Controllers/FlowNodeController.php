<?php

namespace App\Modules\Flow\Http\Controllers;

use App\Models\FlowBuilder;
use App\Models\FlowNode;
use App\Models\MediaAsset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class FlowNodeController extends Controller
{
    // Verify builder belongs to company
    private function builder(int $bid): FlowBuilder
    {
        return FlowBuilder::where('id', $bid)
            ->where('company_id', auth()->user()->company_id)
            ->firstOrFail();
    }

    // GET /flow-builders/{bid}/nodes — flat list
    public function index(int $bid): JsonResponse
    {
        $this->builder($bid);

        $nodes = FlowNode::where('flow_builder_id', $bid)
            ->where('company_id', auth()->user()->company_id)
            ->orderByRaw('ISNULL(parent_id) DESC')
            ->orderBy('sort_order')
            ->get();

        return response()->json(['nodes' => $nodes]);
    }

    private function sharedRules(): array
    {
        return [
            'multi_messages'             => ['nullable', 'array', 'max:10'],
            'multi_messages.*.type'      => ['required_with:multi_messages', Rule::in(['text', 'image', 'video', 'document', 'audio', 'location'])],
            'multi_messages.*.content'   => ['nullable', 'string', 'max:4096'],
            'multi_messages.*.url'       => ['nullable', 'url'],
            'multi_messages.*.caption'   => ['nullable', 'string', 'max:255'],
            'multi_messages.*.filename'  => ['nullable', 'string', 'max:150'],
            'multi_messages.*.size'      => ['nullable', 'integer'],
            'multi_messages.*.mime_type' => ['nullable', 'string', 'max:150'],
            'multi_messages.*.lat'       => ['nullable', 'numeric'],
            'multi_messages.*.lng'       => ['nullable', 'numeric'],
            'multi_messages.*.name'      => ['nullable', 'string'],
            'multi_messages.*.address'   => ['nullable', 'string'],
            'is_dead_end'                => ['nullable', 'boolean'],

            'lead_category'    => ['nullable', 'string', 'max:100'],
            'lead_categories'  => ['nullable', 'array', 'max:10'],
            'lead_categories.*' => ['string', 'max:100'],
            'send_with_parent' => ['nullable', 'boolean'],
            'capture_mode'     => ['nullable', 'in:lead,other'],
            'capture_topic'    => ['nullable', 'in:technical,billing,complaint,existing_customer,other'],
            'sort_order'       => ['nullable', 'integer'],
            'is_active'        => ['nullable', 'boolean'],

            'media_type'       => ['nullable', Rule::in(['image', 'video', 'document', 'audio', 'location'])],
            'media_url'        => ['nullable', 'url'],
            'media_caption'    => ['nullable', 'string', 'max:255'],
            'media_filename'   => ['nullable', 'string', 'max:150'],
            'location_lat'     => ['nullable', 'numeric'],
            'location_lng'     => ['nullable', 'numeric'],
            'location_name'    => ['nullable', 'string', 'max:150'],
            'location_address' => ['nullable', 'string', 'max:255'],

            // Text under this option's title in its parent's list (the reply sent when tapped is `message`)
            'option_description' => ['nullable', 'string', 'max:72'],
            // list / button nodes: the options as a second message with this text, and the M / E hint under it
            'options_prompt'     => ['nullable', 'string', 'max:1024'],
            'show_shortcuts'     => ['nullable', 'boolean'],
            // Interactive header / footer / list button label
            'header_type'       => ['nullable', Rule::in(['text', 'image', 'video', 'document'])],
            'header_text'       => ['nullable', 'string', 'max:60'],
            'footer_text'       => ['nullable', 'string', 'max:60'],
            'list_button_label' => ['nullable', 'string', 'max:20'],
            // Non-reply buttons (reply buttons / list rows are child nodes)
            'action_buttons'              => ['nullable', 'array', 'max:3'],
            'action_buttons.*.type'       => ['required_with:action_buttons', Rule::in(['url', 'phone', 'copy_code'])],
            'action_buttons.*.text'       => ['required_with:action_buttons', 'string', 'max:20'],
            'action_buttons.*.url'        => ['nullable', 'url', 'max:2000'],
            'action_buttons.*.phone'      => ['nullable', 'string', 'regex:/^\+?[0-9 ()\-]{7,20}$/'],
            'action_buttons.*.code'       => ['nullable', 'string', 'max:15'],
            'survey_form_id'    => ['nullable', 'integer', Rule::exists('survey_forms', 'id')->where('company_id', auth()->user()->company_id)],
            'wa_template_id'    => ['nullable', 'integer', Rule::exists('wa_templates', 'id')->where('company_id', auth()->user()->company_id)],
            // AI-agent node: an existing agent playbook (voice) and the knowledge-base documents it may answer from
            'ai_agent_id'       => ['nullable', 'integer', Rule::exists('agent_playbooks', 'id')->where('company_id', auth()->user()->company_id)],
            'ai_kb_ids'         => ['nullable', 'array', 'max:50'],
            'ai_kb_ids.*'       => ['integer', Rule::exists('ai_knowledge_base', 'id')->where('company_id', auth()->user()->company_id)],

            // Dynamic node (options loaded from an external API at runtime)
            'is_dynamic'                 => ['nullable', 'boolean'],
            'dynamic_api_url'            => ['nullable', 'required_if:is_dynamic,true', 'url', 'max:500'],
            'dynamic_api_method'         => ['nullable', Rule::in(['GET', 'POST'])],
            'dynamic_api_headers'        => ['nullable', 'string'],
            'dynamic_label_field'        => ['nullable', 'string', 'max:100'],
            'dynamic_value_field'        => ['nullable', 'string', 'max:100'],
            'dynamic_description_field'  => ['nullable', 'string', 'max:100'],
            'dynamic_image_field'        => ['nullable', 'string', 'max:100'],
            'dynamic_subtitle_field'     => ['nullable', 'string', 'max:100'],
        ];
    }

    // If the lead_category name typed in doesn't match an existing LeadCategory row for
    // this company, create one silently instead of leaving the node pointing at a name
    // that doesn't exist anywhere else in the system (lead lists, reporting filters, etc).
    // Mirrors LeadCategoryController::store()'s defaults, but never blocks the node save —
    // "skip if it already exists, create it if not", not an error on duplicates.
    /**
     * One consistent capture setting: "other" keeps no lead categories (it is not a lead) and needs a topic; "lead" keeps the category list, with the
     * first one also in lead_category (the older single field every report / analytics already reads); no mode = a plain node (older lead_category still works).
     */
    private function normalizeCapture(array $d): array
    {
        $mode = $d['capture_mode'] ?? null;
        $cats = array_values(array_unique(array_filter(array_map(fn ($c) => trim((string) $c), (array) ($d['lead_categories'] ?? [])))));
        if ($mode === 'other') {
            $d['lead_categories'] = null; $d['lead_category'] = null; $d['capture_topic'] = $d['capture_topic'] ?? 'other';
        } else {
            $d['capture_topic'] = null;
            if ($cats) { $d['lead_categories'] = $cats; $d['lead_category'] = $cats[0]; }
            elseif (!empty($d['lead_category'])) { $d['lead_categories'] = [trim((string) $d['lead_category'])]; }
            else { $d['lead_categories'] = null; }
            if ($mode === 'lead' && !$cats && empty($d['lead_category'])) { $d['capture_mode'] = null; }   // "capture as lead" with no category picked = nothing to capture
        }
        return $d;
    }

    private function ensureLeadCategoryExists(int $companyId, ?string $name): void
    {
        $name = trim((string) $name);
        if ($name === '') return;

        $exists = \App\Models\LeadCategory::where('company_id', $companyId)
            ->where('name', $name)
            ->exists();

        if ($exists) return;

        \App\Models\LeadCategory::create([
            'company_id'  => $companyId,
            'name'        => $name,
            'color'       => '#1D9E75',
            'description' => null,
            'sort_order'  => (\App\Models\LeadCategory::where('company_id', $companyId)->max('sort_order') ?? 0) + 1,
            'is_active'   => true,
        ]);
    }

    // Blocks whose type needs media/location must actually have it — url:null slips
    // past `nullable|url` silently otherwise, which is how empty uploads got saved.
    private function assertMultiMessagesComplete(array $messages): ?JsonResponse
    {
        foreach ($messages as $i => $m) {
            if (in_array($m['type'], ['image', 'video', 'document', 'audio']) && empty($m['url'])) {
                return response()->json(['message' => "Message block #" . ($i + 1) . " ({$m['type']}) is missing a media URL — upload the file first."], 422);
            }
            if ($m['type'] === 'location' && (empty($m['lat']) || empty($m['lng']))) {
                return response()->json(['message' => "Message block #" . ($i + 1) . " (location) is missing lat/lng."], 422);
            }
        }
        return null;
    }

    // Backfill flow_node_id on media_assets uploaded for this node's blocks — covers
    // the "create" path where files were uploaded before the node existed.
    private function linkNodeMediaAssets(FlowNode $node): void
    {
        $urls = collect($node->multi_messages ?? [])->pluck('url')->filter()->values();
        if ($node->media_url) $urls->push($node->media_url);
        if ($urls->isEmpty()) return;

        MediaAsset::where('company_id', $node->company_id)
            ->whereIn('url', $urls->all())
            ->update(['flow_node_id' => $node->id]);
    }

    // Delete every media_assets row (+ file + credit storage back) linked to this node
    private function deleteNodeMediaAssets(FlowNode $node): void
    {
        $assets = MediaAsset::where('flow_node_id', $node->id)->get();
        if ($assets->isEmpty()) return;

        foreach ($assets as $asset) {
            Storage::disk($asset->disk)->delete($asset->path);
        }

        auth()->user()->company()->decrement('storage_used_bytes', $assets->sum('size'));
        MediaAsset::whereIn('id', $assets->pluck('id'))->delete();
    }

    // POST /flow-builders/{bid}/nodes/positions — remember where nodes sit on the drag-and-drop canvas
    public function savePositions(Request $request, int $bid): JsonResponse
    {
        $this->builder($bid);

        $d = $request->validate([
            'positions'     => ['required', 'array', 'max:500'],
            'positions.*.id' => ['required', 'integer'],
            'positions.*.x'  => ['required', 'numeric'],
            'positions.*.y'  => ['required', 'numeric'],
        ]);

        DB::transaction(function () use ($d, $bid) {
            foreach ($d['positions'] as $p) {
                FlowNode::where('id', $p['id'])
                    ->where('flow_builder_id', $bid)
                    ->where('company_id', auth()->user()->company_id)
                    ->update(['canvas_x' => $p['x'], 'canvas_y' => $p['y']]);
            }
        });

        return response()->json(['message' => 'Saved.']);
    }

    // POST /flow-builders/{bid}/nodes — create node
    /**
     * Header / button rules that depend on the node's type, and the room left in a parent for one more option.
     * A list holds at most 10 options; a button node at most 3 buttons in total (reply buttons are child nodes,
     * link / call / copy-code buttons live on the node). Existing flows that already exceed this keep working —
     * the cap only stops *adding* more.
     */
    private function assertRichConstraints(array $d, string $type, ?FlowNode $node): ?JsonResponse
    {
        $h = $d['header_type'] ?? null;
        if ($h && !in_array($type, ['list', 'button'], true)) {
            return response()->json(['message' => 'A header can only be set on list and button nodes.'], 422);
        }
        if ($h === 'text' && trim((string) ($d['header_text'] ?? '')) === '') {
            return response()->json(['message' => 'Enter the header text.'], 422);
        }
        if (in_array($h, ['image', 'video', 'document'], true)) {
            if ($type === 'list') { return response()->json(['message' => 'A list can only have a text header — WhatsApp does not allow image, video or document headers on lists.'], 422); }
            if (($d['media_type'] ?? null) !== $h || empty($d['media_url'])) { return response()->json(['message' => "Upload or enter the {$h} for the header."], 422); }
        }

        foreach (($d['action_buttons'] ?? []) as $i => $b) {
            $n = $i + 1;
            if ($b['type'] === 'url' && empty($b['url']))        { return response()->json(['message' => "Button #{$n}: enter the website link."], 422); }
            if ($b['type'] === 'phone' && empty($b['phone']))    { return response()->json(['message' => "Button #{$n}: enter the phone number."], 422); }
            if ($b['type'] === 'copy_code' && empty($b['code'])) { return response()->json(['message' => "Button #{$n}: enter the offer code."], 422); }
        }
        if (!empty($d['action_buttons'])) {
            if ($type !== 'button') { return response()->json(['message' => 'Link, call and copy-code buttons are only for button nodes.'], 422); }
            $replies = $node ? $node->children()->where('send_with_parent', false)->count() : 0;   // the extra cards are not buttons
            if ($replies + count($d['action_buttons']) > 3) {
                return response()->json(['message' => 'A button node can have at most 3 buttons in total (reply buttons + link / call / copy-code).'], 422);
            }
        }
        return null;
    }

    /** Is there room under $parent for one more child — an option (button / list row), or, with $asCard, one of its (at most 3) extra cards? */
    private function assertParentHasRoom(FlowNode $parent, ?int $ignoreChildId = null, bool $asCard = false): ?JsonResponse
    {
        $others = fn () => $parent->children()->when($ignoreChildId, fn ($q) => $q->where('id', '!=', $ignoreChildId));
        if ($asCard) {
            if ($others()->where('send_with_parent', true)->count() >= 3) {
                return response()->json(['message' => "\"{$parent->title}\" already sends 3 extra cards after its message — that is the most."], 422);
            }
            return null;
        }
        $count = $others()->where('send_with_parent', false)->count();
        if ($parent->type === 'list' && $count >= 10) {
            return response()->json(['message' => "\"{$parent->title}\" is a list and already has 10 options — WhatsApp lists allow at most 10."], 422);
        }
        if ($parent->type === 'button' && $count + count($parent->action_buttons ?? []) >= 3) {
            return response()->json(['message' => "\"{$parent->title}\" is a button node and already has 3 buttons — WhatsApp allows at most 3. Switch it to a list for more options."], 422);
        }
        return null;
    }

    public function store(Request $request, int $bid): JsonResponse
    {
        $this->builder($bid);
        $cid = auth()->user()->company_id;

        $d = $request->validate([
            'parent_id'   => ['nullable', 'integer'],
            'title'       => ['required', 'string', 'max:100'],
            'message'     => ['nullable', 'string', 'max:4096'],
            'type'        => ['required', Rule::in(['text', 'button', 'list', 'image', 'video', 'document', 'audio', 'location', 'survey', 'template', 'knowledge_base'])],
            'reply_id'    => [
                'required',
                'string',
                'max:200'
            ],
            'redirect_to_reply_id' => ['nullable', 'string', 'max:200'],
            ...$this->sharedRules(),
        ]);

        if ($err = $this->assertMultiMessagesComplete($d['multi_messages'] ?? [])) return $err;
        if ($err = $this->assertRichConstraints($d, $d['type'], null)) return $err;

        if (FlowNode::where('flow_builder_id', $bid)->where('reply_id', $d['reply_id'])->exists()) {
            return response()->json(['message' => "reply_id '{$d['reply_id']}' already used in this builder."], 422);
        }

        if (!empty($d['parent_id'])) {
            $ok = FlowNode::where('id', $d['parent_id'])->where('flow_builder_id', $bid)->exists();
            if (!$ok) return response()->json(['message' => 'Parent node not found in this builder.'], 422);
            if ($err = $this->assertParentHasRoom(FlowNode::find($d['parent_id']), null, !empty($d['send_with_parent']))) return $err;
        }

        // Auto-create the LeadCategory if the typed name doesn't exist yet for this
        // company — never blocks node creation, just keeps the category list in sync.
        $d = $this->normalizeCapture($d);
        foreach ((array) ($d['lead_categories'] ?? []) as $cat) { $this->ensureLeadCategoryExists($cid, $cat); }
        $this->ensureLeadCategoryExists($cid, $d['lead_category'] ?? null);

        $node = FlowNode::create([
            'company_id'       => $cid,
            'flow_builder_id'  => $bid,
            'parent_id'        => $d['parent_id']      ?? null,
            'title'            => $d['title'],
            'message'          => $d['message'],
            'options_prompt'    => isset($d['options_prompt']) && trim($d['options_prompt']) !== '' ? trim($d['options_prompt']) : null,
            'show_shortcuts'    => (bool) ($d['show_shortcuts'] ?? false),
            'option_description' => isset($d['option_description']) && trim($d['option_description']) !== '' ? trim($d['option_description']) : null,
            'multi_messages'   => $d['multi_messages']  ?? null,
            'type'             => $d['type'],
            'reply_id'         => $d['reply_id'],
            'lead_category'    => $d['lead_category']   ?? null,
            'lead_categories'  => $d['lead_categories'] ?? null,
            'send_with_parent' => (bool) ($d['send_with_parent'] ?? false),
            'capture_mode'     => $d['capture_mode']    ?? null,
            'capture_topic'    => $d['capture_topic']   ?? null,
            'sort_order'       => $d['sort_order']       ?? 0,
            'is_active'        => $d['is_active']        ?? true, // was hardcoded true before, ignoring the form's toggle
            'media_type'       => $d['media_type']       ?? null,
            'media_url'        => $d['media_url']        ?? null,
            'media_caption'    => $d['media_caption']    ?? null,
            'media_filename'   => $d['media_filename']   ?? null,
            'location_lat'     => $d['location_lat']     ?? null,
            'location_lng'     => $d['location_lng']     ?? null,
            'location_name'    => $d['location_name']    ?? null,
            'location_address' => $d['location_address'] ?? null,
            'is_dead_end'      => $d['is_dead_end'] ?? false,
            'redirect_to_reply_id' => $d['redirect_to_reply_id'] ?? null,
            'survey_form_id'    => $d['type'] === 'survey'   ? ($d['survey_form_id'] ?? null) : null,
            'wa_template_id'    => $d['type'] === 'template' ? ($d['wa_template_id'] ?? null) : null,
            'ai_agent_id'       => $d['type'] === 'knowledge_base' ? ($d['ai_agent_id'] ?? null) : null,
            'ai_kb_ids'         => $d['type'] === 'knowledge_base' && !empty($d['ai_kb_ids']) ? array_values(array_unique($d['ai_kb_ids'])) : null,
            'header_type'       => $d['header_type']       ?? null,
            'header_text'       => ($d['header_type'] ?? null) === 'text' ? ($d['header_text'] ?? null) : null,
            'footer_text'       => $d['footer_text']       ?? null,
            'list_button_label' => $d['list_button_label'] ?? null,
            'action_buttons'    => !empty($d['action_buttons']) ? array_values($d['action_buttons']) : null,

            'is_dynamic'                => $d['is_dynamic']                ?? false,
            'dynamic_api_url'           => $d['dynamic_api_url']           ?? null,
            'dynamic_api_method'        => $d['dynamic_api_method']        ?? 'GET',
            'dynamic_api_headers'       => $d['dynamic_api_headers']       ?? null,
            'dynamic_label_field'       => $d['dynamic_label_field']       ?? 'name',
            'dynamic_value_field'       => $d['dynamic_value_field']       ?? 'id',
            'dynamic_description_field' => $d['dynamic_description_field'] ?? null,
            'dynamic_image_field'       => $d['dynamic_image_field']       ?? null,
            'dynamic_subtitle_field'    => $d['dynamic_subtitle_field']    ?? null,
        ]);

        $this->linkNodeMediaAssets($node);

        return response()->json(['node' => $node->load('children')], 201);
    }

    // PUT /flow-builders/{bid}/nodes/{id}
    public function update(Request $request, int $bid, int $id): JsonResponse
    {
        $this->builder($bid);

        $node = FlowNode::where('id', $id)
            ->where('flow_builder_id', $bid)
            ->where('company_id', auth()->user()->company_id)
            ->firstOrFail();

        $d = $request->validate([
            'title'    => ['sometimes', 'string', 'max:100'],
            'message'  => ['nullable', 'string', 'max:4096'],
            'type'     => ['sometimes', Rule::in(['text', 'button', 'list', 'image', 'video', 'document', 'audio', 'location', 'survey', 'template', 'knowledge_base'])],
            'parent_id'   => ['nullable', 'integer'],
            'reply_id'    => ['required', 'string', 'max:200'],
            'redirect_to_reply_id' => ['nullable', 'string', 'max:200'],
            ...$this->sharedRules(),
        ]);

        if (array_key_exists('multi_messages', $d) && $err = $this->assertMultiMessagesComplete($d['multi_messages'] ?? [])) {
            return $err;
        }

        if (array_key_exists('lead_category', $d) || array_key_exists('lead_categories', $d) || array_key_exists('capture_mode', $d)) {
            $d = $this->normalizeCapture($d);
            foreach ((array) ($d['lead_categories'] ?? []) as $cat) { $this->ensureLeadCategoryExists($node->company_id, $cat); }
            $this->ensureLeadCategoryExists($node->company_id, $d['lead_category'] ?? null);
        }

        // Header / button rules use the values this save will leave on the node.
        $effective = $d + ['header_type' => $node->header_type, 'header_text' => $node->header_text, 'media_type' => $node->media_type, 'media_url' => $node->media_url, 'action_buttons' => $node->action_buttons];
        if ($err = $this->assertRichConstraints($effective, $d['type'] ?? $node->type, $node)) return $err;
        if (array_key_exists('header_type', $d) && $d['header_type'] !== 'text') { $d['header_text'] = null; }
        if (array_key_exists('action_buttons', $d)) { $d['action_buttons'] = !empty($d['action_buttons']) ? array_values($d['action_buttons']) : null; }
        if (array_key_exists('options_prompt', $d)) { $d['options_prompt'] = trim((string) $d['options_prompt']) !== '' ? trim($d['options_prompt']) : null; }
        if (array_key_exists('option_description', $d)) { $d['option_description'] = trim((string) $d['option_description']) !== '' ? trim($d['option_description']) : null; }
        if (array_key_exists('ai_kb_ids', $d)) { $d['ai_kb_ids'] = !empty($d['ai_kb_ids']) ? array_values(array_unique($d['ai_kb_ids'])) : null; }
        // AI settings only mean something on a knowledge_base node — clear them if the node is switched to another type
        if (isset($d['type']) && $d['type'] !== 'knowledge_base') { $d['ai_agent_id'] = null; $d['ai_kb_ids'] = null; }


        if (array_key_exists('parent_id', $d) && $d['parent_id'] !== null) {
            // Prevent circular reference — node cannot become its own descendant
            $this->assertNotCircular($node->id, $d['parent_id']);

            $parentOk = FlowNode::where('id', $d['parent_id'])
                ->where('flow_builder_id', $bid)
                ->exists();
            if (!$parentOk) {
                return response()->json(['message' => 'Parent node not in this builder.'], 422);
            }
            $asCard = array_key_exists('send_with_parent', $d) ? (bool) $d['send_with_parent'] : (bool) $node->send_with_parent;
            $flipped = array_key_exists('send_with_parent', $d) && (bool) $d['send_with_parent'] !== (bool) $node->send_with_parent;
            if ((int) $d['parent_id'] !== (int) $node->parent_id || $flipped) {
                if ($err = $this->assertParentHasRoom(FlowNode::find($d['parent_id']), $node->id, $asCard)) return $err;
            }
        }


        $node->update($d);
        $node = $node->fresh();

        $this->linkNodeMediaAssets($node);

        return response()->json(['node' => $node->load('children')]);
    }


    private function assertNotCircular(int $nodeId, int $newParentId): void
    {
        // Walk up the tree from newParentId — if we ever reach nodeId, it's circular
        $current = $newParentId;
        $visited = [];
        while ($current !== null) {
            if ($current === $nodeId) {
                throw new \InvalidArgumentException("Cannot set parent — circular reference detected.");
            }
            if (in_array($current, $visited)) break; // safety
            $visited[] = $current;
            $parent = FlowNode::find($current);
            $current = $parent?->parent_id;
        }
    }

    // DELETE /flow-builders/{bid}/nodes/{id}
    // ─── DELETE /flow-builders/{bid}/nodes/{id} ───────────────────────────────
    // Recursively deletes the node + ALL descendants + their media assets.
    // Uses a CTE (MySQL 8+) to fetch the full subtree in one query,
    // then deletes media and nodes in the correct order (leaves first).

    public function destroy(int $bid, int $id): JsonResponse
    {
        $this->builder($bid);
        $cid = auth()->user()->company_id;

        $node = FlowNode::where('id', $id)
            ->where('flow_builder_id', $bid)
            ->where('company_id', $cid)
            ->firstOrFail();

        // Collect ALL descendant IDs (including the node itself) via recursive CTE
        // Works on MySQL 8.0+ and MariaDB 10.2+
        $allIds = $this->collectDescendantIds($id, $bid, $cid);

        DB::transaction(function () use ($allIds, $node) {
            // Delete all media assets for every node in the subtree
            $assets = MediaAsset::whereIn('flow_node_id', $allIds)->get();
            foreach ($assets as $asset) {
                Storage::disk($asset->disk)->delete($asset->path);
            }
            if ($assets->isNotEmpty()) {
                $totalBytes = $assets->sum('size');
                $node->company()->decrement('storage_used_bytes', $totalBytes);
                MediaAsset::whereIn('flow_node_id', $allIds)->delete();
            }

            // Delete all nodes (FK constraints: delete children before parents)
            // Reversing allIds gives leaves-first order since we built it BFS top-down
            FlowNode::whereIn('id', array_reverse($allIds))->delete();
        });

        $count = count($allIds);
        return response()->json([
            'message'       => "Node and {$count} descendant(s) deleted.",
            'deleted_count' => $count,
            'deleted_ids'   => $allIds,
        ]);
    }

    // ─── Recursive subtree collector ──────────────────────────────────────────
    // Returns flat array of IDs: [rootId, child1, child2, grandchild1, ...]
    // Uses recursive CTE — single DB round-trip regardless of tree depth.
    private function collectDescendantIds(int $rootId, int $bid, int $cid): array
    {
        // MySQL 8+ recursive CTE
        $rows = DB::select("
        WITH RECURSIVE subtree AS (
            -- anchor: the node itself
            SELECT id
            FROM flow_nodes
            WHERE id = ?
              AND flow_builder_id = ?
              AND company_id = ?

            UNION ALL

            -- recursive: children of nodes already in the CTE
            SELECT fn.id
            FROM flow_nodes fn
            INNER JOIN subtree s ON fn.parent_id = s.id
            WHERE fn.flow_builder_id = ?
              AND fn.company_id = ?
        )
        SELECT id FROM subtree
    ", [$rootId, $bid, $cid, $bid, $cid]);

        return array_column($rows, 'id');
    }


    // ─── FALLBACK: PHP-side BFS (for MySQL 5.7 or MariaDB < 10.2) ────────────
    // Use this instead of collectDescendantIds() if your DB doesn't support CTEs.
    private function collectDescendantIdsBFS(int $rootId, int $bid, int $cid): array
    {
        $ids   = [$rootId];
        $queue = [$rootId];

        while (!empty($queue)) {
            $children = FlowNode::whereIn('parent_id', $queue)
                ->where('flow_builder_id', $bid)
                ->where('company_id', $cid)
                ->pluck('id')
                ->toArray();

            $ids   = array_merge($ids, $children);
            $queue = $children;  // next level to expand
        }

        return $ids;
    }
    // public function destroy(int $bid, int $id): JsonResponse
    // {
    //     $this->builder($bid);

    //     $node = FlowNode::where('id', $id)
    //         ->where('flow_builder_id', $bid)
    //         ->where('company_id', auth()->user()->company_id)
    //         ->firstOrFail();

    //     $childCount = FlowNode::where('parent_id', $id)->count();
    //     if ($childCount > 0) {
    //         return response()->json([
    //             'message' => "Delete {$childCount} child node(s) first before deleting this node.",
    //         ], 422);
    //     }

    //     $this->deleteNodeMediaAssets($node);

    //     $node->delete();

    //     return response()->json(['message' => 'Node deleted.']);
    // }

    // POST /flow-builders/{bid}/nodes/{id}/toggle — activate / deactivate
    public function toggle(int $bid, int $id): JsonResponse
    {
        $this->builder($bid);

        $node = FlowNode::where('id', $id)
            ->where('flow_builder_id', $bid)
            ->where('company_id', auth()->user()->company_id)
            ->firstOrFail();

        $node->update(['is_active' => !$node->is_active]);

        return response()->json([
            'message' => 'Node ' . ($node->is_active ? 'activated' : 'deactivated') . '.',
            'node'    => $node->fresh(),
        ]);
    }

    // POST /flow-builders/{bid}/nodes/{id}/toggle — activate / deactivate
    public function activate(int $bid, int $id): JsonResponse
    {
        $this->builder($bid);

        $node = FlowNode::where('id', $id)
            ->where('flow_builder_id', $bid)
            ->where('company_id', auth()->user()->company_id)
            ->firstOrFail();

        $node->update(['is_active' => true]);

        return response()->json([
            'message' => 'Node ' . ($node->is_active ? 'activated' : 'deactivated') . '.',
            'node'    => $node->fresh(),
        ]);
    }

    // POST /flow-builders/{bid}/nodes/{id}/toggle — activate / deactivate
    public function deactivate(int $bid, int $id): JsonResponse
    {
        $this->builder($bid);

        $node = FlowNode::where('id', $id)
            ->where('flow_builder_id', $bid)
            ->where('company_id', auth()->user()->company_id)
            ->firstOrFail();

        $node->update(['is_active' => false]);

        return response()->json([
            'message' => 'Node ' . ($node->is_active ? 'activated' : 'deactivated') . '.',
            'node'    => $node->fresh(),
        ]);
    }




    // POST /flow-builders/{bid}/nodes/reorder — drag-drop sort
    // POST /flow-builders/{bid}/nodes/reorder — drag-drop sort
    public function reorder(Request $request, int $bid): JsonResponse
    {
        $this->builder($bid);
        $cid = auth()->user()->company_id;

        // The frontend's flowNodeApi.reorder(builderId, order) call sends `order`
        // itself — an array of {id, sort_order} — as the JSON body. If the api
        // client posts that array directly (rather than wrapping it as
        // {order: [...]}), $request->validate(['order' => 'required|array'])
        // fails every time because there's no top-level "order" key — the body
        // IS the array. Accept both shapes here so a client-side wrapping
        // mismatch doesn't silently break every drag-and-drop reorder.
        $raw = $request->all();
        $orderList = $raw['order'] ?? (array_is_list($raw) ? $raw : null);

        if (!is_array($orderList) || empty($orderList)) {
            return response()->json([
                'message' => 'Invalid payload: expected an "order" array of {id, sort_order} objects.',
            ], 422);
        }

        foreach ($orderList as $i => $item) {
            if (!isset($item['id'], $item['sort_order']) || !is_numeric($item['id']) || !is_numeric($item['sort_order'])) {
                return response()->json([
                    'message' => "order[{$i}] must have integer 'id' and 'sort_order'.",
                ], 422);
            }
        }

        $updated = DB::transaction(function () use ($orderList, $bid, $cid) {
            $count = 0;
            foreach ($orderList as $item) {
                $count += FlowNode::where('id', (int) $item['id'])
                    ->where('flow_builder_id', $bid)
                    ->where('company_id', $cid)
                    ->update(['sort_order' => (int) $item['sort_order']]);
            }
            return $count;
        });

        // If nothing matched, every id in the payload belonged to a different
        // builder/company (or didn't exist) — that's worth surfacing rather
        // than returning a false "success".
        if ($updated === 0) {
            return response()->json([
                'message' => 'No matching nodes were updated — check that the node ids belong to this builder.',
            ], 422);
        }

        return response()->json(['message' => 'Nodes reordered.', 'updated' => $updated]);
    }
    // public function reorder(Request $request, int $bid): JsonResponse
    // {
    //     $this->builder($bid);
    //     $cid = auth()->user()->company_id;

    //     $d = $request->validate([
    //         'order'              => ['required', 'array'],
    //         'order.*.id'         => ['required', 'integer'],
    //         'order.*.sort_order' => ['required', 'integer'],
    //     ]);

    //     DB::transaction(function () use ($d, $bid, $cid) {
    //         foreach ($d['order'] as $item) {
    //             FlowNode::where('id', $item['id'])
    //                 ->where('flow_builder_id', $bid)
    //                 ->where('company_id', $cid)
    //                 ->update(['sort_order' => $item['sort_order']]);
    //         }
    //     });

    //     return response()->json(['message' => 'Nodes reordered.']);
    // }

    // POST /flow-builders/{bid}/nodes/{id}/move — drag-and-drop: reparent AND
    // reposition among the new siblings in ONE atomic call.
    //
    // Why this exists instead of reusing update() + reorder(): the frontend's
    // drag-and-drop previously called update() alone for a "before"/"after"
    // drop onto a node under a DIFFERENT parent — it reparented correctly but
    // never actually positioned the node next to the drop target (reorder()
    // was only ever called for the same-parent case). That gap existed at
    // every depth in the tree, not just root level, since it's driven by
    // whatever parent_id the drop zone resolves to. This endpoint always does
    // both steps together so there's no path that reparents without
    // positioning, however deep the node being moved is.
    //
    // Body: { parent_id: number|null, before_id?: number, after_id?: number }
    // At most one of before_id/after_id should be sent; if neither is given,
    // the node is appended to the end of its new parent's children.
    public function move(Request $request, int $bid, int $id): JsonResponse
    {
        $this->builder($bid);
        $cid = auth()->user()->company_id;

        $node = FlowNode::where('id', $id)
            ->where('flow_builder_id', $bid)
            ->where('company_id', $cid)
            ->firstOrFail();

        $d = $request->validate([
            'parent_id' => ['nullable', 'integer'],
            'before_id' => ['nullable', 'integer'],
            'after_id'  => ['nullable', 'integer'],
        ]);

        $newParentId = $d['parent_id'] ?? null;

        if ($newParentId === $node->id) {
            return response()->json(['message' => "A node can't be its own parent."], 422);
        }

        if ($newParentId !== null) {
            // Reuses the same circular-reference guard update() already has —
            // a node can't be moved into its own descendant.
            $this->assertNotCircular($node->id, $newParentId);

            $parentOk = FlowNode::where('id', $newParentId)
                ->where('flow_builder_id', $bid)
                ->where('company_id', $cid)
                ->exists();
            if (!$parentOk) {
                return response()->json(['message' => 'Target parent not found in this builder.'], 422);
            }
            if ((int) $newParentId !== (int) $node->parent_id) {
                if ($err = $this->assertParentHasRoom(FlowNode::find($newParentId), $node->id, (bool) $node->send_with_parent)) return $err;
            }
        }

        $result = DB::transaction(function () use ($node, $newParentId, $d, $bid, $cid) {
            $node->update(['parent_id' => $newParentId]);

            // Recompute sort_order for every sibling under the (new) parent,
            // inserting $node at the requested position. Same single
            // source of truth as reorder() — sequential 0..N — so a
            // drag-drop move and a manual reorder can never disagree about
            // how sort_order is assigned.
            $siblings = FlowNode::where('flow_builder_id', $bid)
                ->where('company_id', $cid)
                ->where('parent_id', $newParentId)
                ->orderBy('sort_order')
                ->get();

            $ordered = $siblings->reject(fn($n) => $n->id === $node->id)->values();

            $insertAt = $ordered->count(); // default: append at the end
            if (!empty($d['before_id'])) {
                $idx = $ordered->search(fn($n) => $n->id === (int) $d['before_id']);
                if ($idx !== false) $insertAt = $idx;
            } elseif (!empty($d['after_id'])) {
                $idx = $ordered->search(fn($n) => $n->id === (int) $d['after_id']);
                if ($idx !== false) $insertAt = $idx + 1;
            }

            $ordered->splice($insertAt, 0, [$node]);

            foreach ($ordered->values() as $i => $n) {
                if ($n->sort_order !== $i) {
                    FlowNode::where('id', $n->id)->update(['sort_order' => $i]);
                }
            }

            return $node->fresh();
        });

        return response()->json(['message' => 'Node moved.', 'node' => $result]);
    }

    // GET /flow-builders/{builder}/nodes/check-reply-id
    public function checkReplyId(FlowBuilder $builder, Request $request): JsonResponse
    {
        $request->validate(['reply_id' => 'required|string|max:200']);

        $exists = FlowNode::where('company_id', $request->user()->company_id)
            ->where('flow_builder_id', $builder->id)
            ->where('reply_id', $request->reply_id)
            ->when($request->exclude_id, fn($q, $id) => $q->where('id', '!=', $id))
            ->exists();

        return response()->json(['exists' => $exists]);
    }

    // POST /flow-builders/{bid}/nodes/upload-media
    // NOTE: route passes {builder}, method binds it positionally as int $bid — verifies
    // ownership now (previously this endpoint didn't check the builder at all).
    public function uploadMedia(Request $request, int $bid): JsonResponse
    {
        $this->builder($bid);

        $request->validate([
            'file'    => ['required', 'file', 'max:102400'], // 100MB hard cap
            'old_url' => ['nullable', 'string'],  // set when REPLACING an existing block's file (edit mode)
            'node_id' => ['nullable', 'integer'], // set when editing an existing node — links immediately
        ]);

        $company = $request->user()->company;
        $file    = $request->file('file');
        $size    = $file->getSize();

        // Replacing an existing block's file → delete the old one first and credit storage back
        if ($request->filled('old_url')) {
            $old = MediaAsset::where('company_id', $company->id)
                ->where('url', $request->old_url)
                ->first();

            if ($old) {
                Storage::disk($old->disk)->delete($old->path);
                $company->decrement('storage_used_bytes', $old->size);
                $old->delete();
            }
        }

        $limit = $company->storage_limit_bytes + \App\Support\PlanLimits::mediaBonusMb($company->id) * 1048576;   // + storage add-ons
        if ($company->fresh()->storage_used_bytes + $size > $limit) {
            return response()->json([
                'message' => 'Storage limit reached. Free up space or upgrade your plan to upload more media.',
            ], 422);
        }

        $path = $file->store("flow-media/{$company->id}", 'public');
        $url  = Storage::disk('public')->url($path);

        $flowNodeId = null;
        if ($request->filled('node_id')) {
            $ok = FlowNode::where('id', $request->node_id)->where('flow_builder_id', $bid)->exists();
            if ($ok) $flowNodeId = (int) $request->node_id;
        }

        $asset = MediaAsset::create([
            'company_id'    => $company->id,
            'flow_node_id'  => $flowNodeId, // null for a brand-new node — linkNodeMediaAssets() backfills it on save
            'disk'          => 'public',
            'path'          => $path,
            'url'           => $url,
            'mime_type'     => $file->getClientMimeType(),
            'original_name' => $file->getClientOriginalName(),
            'size'          => $size,
        ]);

        $company->increment('storage_used_bytes', $size);

        return response()->json([
            'url'       => $url,
            'size'      => $size,
            'mime_type' => $asset->mime_type,
            'asset_id'  => $asset->id,
        ]);
    }
}

// class FlowNodeController extends Controller
// {
//     // Verify builder belongs to company
//     private function builder(int $bid): FlowBuilder
//     {
//         return FlowBuilder::where('id', $bid)
//             ->where('company_id', auth()->user()->company_id)
//             ->firstOrFail();
//     }

//     // GET /flow-builders/{bid}/nodes — flat list
//     public function index(int $bid): JsonResponse
//     {
//         $this->builder($bid);

//         $nodes = FlowNode::where('flow_builder_id', $bid)
//             ->where('company_id', auth()->user()->company_id)
//             ->orderByRaw('ISNULL(parent_id) DESC')
//             ->orderBy('sort_order')
//             ->get();

//         return response()->json(['nodes' => $nodes]);
//     }

//     private function sharedRules(): array
//     {
//         return [
//             'multi_messages'             => ['nullable', 'array', 'max:10'],
//             'multi_messages.*.type'      => ['required_with:multi_messages', Rule::in(['text', 'image', 'video', 'document', 'audio', 'location'])],
//             'multi_messages.*.content'   => ['nullable', 'string', 'max:4096'],
//             'multi_messages.*.url'       => ['nullable', 'url'],
//             'multi_messages.*.caption'   => ['nullable', 'string', 'max:255'],
//             'multi_messages.*.filename'  => ['nullable', 'string', 'max:150'],
//             'multi_messages.*.size'      => ['nullable', 'integer'],
//             'multi_messages.*.mime_type' => ['nullable', 'string', 'max:150'],
//             'multi_messages.*.lat'       => ['nullable', 'numeric'],
//             'multi_messages.*.lng'       => ['nullable', 'numeric'],
//             'multi_messages.*.name'      => ['nullable', 'string'],
//             'multi_messages.*.address'   => ['nullable', 'string'],

//             'lead_category'    => ['nullable', 'string', 'max:100'],
//             'sort_order'       => ['nullable', 'integer'],
//             'is_active'        => ['nullable', 'boolean'],

//             'media_type'       => ['nullable', Rule::in(['image', 'video', 'document', 'audio', 'location'])],
//             'media_url'        => ['nullable', 'url'],
//             'media_caption'    => ['nullable', 'string', 'max:255'],
//             'media_filename'   => ['nullable', 'string', 'max:150'],
//             'location_lat'     => ['nullable', 'numeric'],
//             'location_lng'     => ['nullable', 'numeric'],
//             'location_name'    => ['nullable', 'string', 'max:150'],
//             'location_address' => ['nullable', 'string', 'max:255'],

//             // Dynamic node (options loaded from an external API at runtime)
//             'is_dynamic'                 => ['nullable', 'boolean'],
//             'dynamic_api_url'            => ['nullable', 'required_if:is_dynamic,true', 'url', 'max:500'],
//             'dynamic_api_method'         => ['nullable', Rule::in(['GET', 'POST'])],
//             'dynamic_api_headers'        => ['nullable', 'string'],
//             'dynamic_label_field'        => ['nullable', 'string', 'max:100'],
//             'dynamic_value_field'        => ['nullable', 'string', 'max:100'],
//             'dynamic_description_field'  => ['nullable', 'string', 'max:100'],
//             'dynamic_image_field'        => ['nullable', 'string', 'max:100'],
//             'dynamic_subtitle_field'     => ['nullable', 'string', 'max:100'],
//         ];
//     }

//     // Blocks whose type needs media/location must actually have it — url:null slips
//     // past `nullable|url` silently otherwise, which is how empty uploads got saved.
//     private function assertMultiMessagesComplete(array $messages): ?JsonResponse
//     {
//         foreach ($messages as $i => $m) {
//             if (in_array($m['type'], ['image', 'video', 'document', 'audio']) && empty($m['url'])) {
//                 return response()->json(['message' => "Message block #" . ($i + 1) . " ({$m['type']}) is missing a media URL — upload the file first."], 422);
//             }
//             if ($m['type'] === 'location' && (empty($m['lat']) || empty($m['lng']))) {
//                 return response()->json(['message' => "Message block #" . ($i + 1) . " (location) is missing lat/lng."], 422);
//             }
//         }
//         return null;
//     }

//     // Backfill flow_node_id on media_assets uploaded for this node's blocks — covers
//     // the "create" path where files were uploaded before the node existed.
//     private function linkNodeMediaAssets(FlowNode $node): void
//     {
//         $urls = collect($node->multi_messages ?? [])->pluck('url')->filter()->values();
//         if ($node->media_url) $urls->push($node->media_url);
//         if ($urls->isEmpty()) return;

//         MediaAsset::where('company_id', $node->company_id)
//             ->whereIn('url', $urls->all())
//             ->update(['flow_node_id' => $node->id]);
//     }

//     // Delete every media_assets row (+ file + credit storage back) linked to this node
//     private function deleteNodeMediaAssets(FlowNode $node): void
//     {
//         $assets = MediaAsset::where('flow_node_id', $node->id)->get();
//         if ($assets->isEmpty()) return;

//         foreach ($assets as $asset) {
//             Storage::disk($asset->disk)->delete($asset->path);
//         }

//         auth()->user()->company()->decrement('storage_used_bytes', $assets->sum('size'));
//         MediaAsset::whereIn('id', $assets->pluck('id'))->delete();
//     }

//     // POST /flow-builders/{bid}/nodes — create node
//     public function store(Request $request, int $bid): JsonResponse
//     {
//         $this->builder($bid);
//         $cid = auth()->user()->company_id;

//         $d = $request->validate([
//             'parent_id'   => ['nullable', 'integer'],
//             'title'       => ['required', 'string', 'max:100'],
//             'message'     => ['required', 'string', 'max:4096'],
//             'type'        => ['required', Rule::in(['text', 'button', 'list', 'image', 'video', 'document', 'audio', 'location'])],
//             'reply_id'    => ['required', 'string', 'max:200'],
//             ...$this->sharedRules(),
//         ]);

//         if ($err = $this->assertMultiMessagesComplete($d['multi_messages'] ?? [])) return $err;

//         if (FlowNode::where('flow_builder_id', $bid)->where('reply_id', $d['reply_id'])->exists()) {
//             return response()->json(['message' => "reply_id '{$d['reply_id']}' already used in this builder."], 422);
//         }

//         if (!empty($d['parent_id'])) {
//             $ok = FlowNode::where('id', $d['parent_id'])->where('flow_builder_id', $bid)->exists();
//             if (!$ok) return response()->json(['message' => 'Parent node not found in this builder.'], 422);
//         }

//         $node = FlowNode::create([
//             'company_id'       => $cid,
//             'flow_builder_id'  => $bid,
//             'parent_id'        => $d['parent_id']      ?? null,
//             'title'            => $d['title'],
//             'message'          => $d['message'],
//             'multi_messages'   => $d['multi_messages']  ?? null,
//             'type'             => $d['type'],
//             'reply_id'         => $d['reply_id'],
//             'lead_category'    => $d['lead_category']   ?? null,
//             'sort_order'       => $d['sort_order']       ?? 0,
//             'is_active'        => $d['is_active']        ?? true, // was hardcoded true before, ignoring the form's toggle
//             'media_type'       => $d['media_type']       ?? null,
//             'media_url'        => $d['media_url']        ?? null,
//             'media_caption'    => $d['media_caption']    ?? null,
//             'media_filename'   => $d['media_filename']   ?? null,
//             'location_lat'     => $d['location_lat']     ?? null,
//             'location_lng'     => $d['location_lng']     ?? null,
//             'location_name'    => $d['location_name']    ?? null,
//             'location_address' => $d['location_address'] ?? null,

//             'is_dynamic'                => $d['is_dynamic']                ?? false,
//             'dynamic_api_url'           => $d['dynamic_api_url']           ?? null,
//             'dynamic_api_method'        => $d['dynamic_api_method']        ?? 'GET',
//             'dynamic_api_headers'       => $d['dynamic_api_headers']       ?? null,
//             'dynamic_label_field'       => $d['dynamic_label_field']       ?? 'name',
//             'dynamic_value_field'       => $d['dynamic_value_field']       ?? 'id',
//             'dynamic_description_field' => $d['dynamic_description_field'] ?? null,
//             'dynamic_image_field'       => $d['dynamic_image_field']       ?? null,
//             'dynamic_subtitle_field'    => $d['dynamic_subtitle_field']    ?? null,
//         ]);

//         $this->linkNodeMediaAssets($node);

//         return response()->json(['node' => $node->load('children')], 201);
//     }

//     // PUT /flow-builders/{bid}/nodes/{id}
//     public function update(Request $request, int $bid, int $id): JsonResponse
//     {
//         $this->builder($bid);

//         $node = FlowNode::where('id', $id)
//             ->where('flow_builder_id', $bid)
//             ->where('company_id', auth()->user()->company_id)
//             ->firstOrFail();

//         $d = $request->validate([
//             'title'    => ['sometimes', 'string', 'max:100'],
//             'message'  => ['sometimes', 'string', 'max:4096'],
//             'type'     => ['sometimes', Rule::in(['text', 'button', 'list', 'image', 'video', 'document', 'audio', 'location'])],
//             ...$this->sharedRules(),
//         ]);

//         if (array_key_exists('multi_messages', $d) && $err = $this->assertMultiMessagesComplete($d['multi_messages'] ?? [])) {
//             return $err;
//         }

//         $node->update($d);
//         $node = $node->fresh();

//         $this->linkNodeMediaAssets($node);

//         return response()->json(['node' => $node->load('children')]);
//     }

//     // DELETE /flow-builders/{bid}/nodes/{id}
//     public function destroy(int $bid, int $id): JsonResponse
//     {
//         $this->builder($bid);

//         $node = FlowNode::where('id', $id)
//             ->where('flow_builder_id', $bid)
//             ->where('company_id', auth()->user()->company_id)
//             ->firstOrFail();

//         $childCount = FlowNode::where('parent_id', $id)->count();
//         if ($childCount > 0) {
//             return response()->json([
//                 'message' => "Delete {$childCount} child node(s) first before deleting this node.",
//             ], 422);
//         }

//         $this->deleteNodeMediaAssets($node);

//         $node->delete();
//         return response()->json(['message' => 'Node deleted.']);
//     }

//     // POST /flow-builders/{bid}/nodes/{id}/toggle — activate / deactivate
//     public function toggle(int $bid, int $id): JsonResponse
//     {
//         $this->builder($bid);

//         $node = FlowNode::where('id', $id)
//             ->where('flow_builder_id', $bid)
//             ->where('company_id', auth()->user()->company_id)
//             ->firstOrFail();

//         $node->update(['is_active' => !$node->is_active]);

//         return response()->json([
//             'message' => 'Node ' . ($node->is_active ? 'activated' : 'deactivated') . '.',
//             'node'    => $node->fresh(),
//         ]);
//     }

//     // POST /flow-builders/{bid}/nodes/reorder — drag-drop sort
//     public function reorder(Request $request, int $bid): JsonResponse
//     {
//         $this->builder($bid);
//         $cid = auth()->user()->company_id;

//         $d = $request->validate([
//             'order'              => ['required', 'array'],
//             'order.*.id'         => ['required', 'integer'],
//             'order.*.sort_order' => ['required', 'integer'],
//         ]);

//         DB::transaction(function () use ($d, $bid, $cid) {
//             foreach ($d['order'] as $item) {
//                 FlowNode::where('id', $item['id'])
//                     ->where('flow_builder_id', $bid)
//                     ->where('company_id', $cid)
//                     ->update(['sort_order' => $item['sort_order']]);
//             }
//         });

//         return response()->json(['message' => 'Nodes reordered.']);
//     }

//     // GET /flow-builders/{builder}/nodes/check-reply-id
//     public function checkReplyId(FlowBuilder $builder, Request $request): JsonResponse
//     {
//         $request->validate(['reply_id' => 'required|string|max:200']);

//         $exists = FlowNode::where('company_id', $request->user()->company_id)
//             ->where('flow_builder_id', $builder->id)
//             ->where('reply_id', $request->reply_id)
//             ->when($request->exclude_id, fn($q, $id) => $q->where('id', '!=', $id))
//             ->exists();

//         return response()->json(['exists' => $exists]);
//     }

//     // POST /flow-builders/{bid}/nodes/upload-media
//     // NOTE: route passes {builder}, method binds it positionally as int $bid — verifies
//     // ownership now (previously this endpoint didn't check the builder at all).
//     public function uploadMedia(Request $request, int $bid): JsonResponse
//     {
//         $this->builder($bid);

//         $request->validate([
//             'file'    => ['required', 'file', 'max:102400'], // 100MB hard cap
//             'old_url' => ['nullable', 'string'],  // set when REPLACING an existing block's file (edit mode)
//             'node_id' => ['nullable', 'integer'], // set when editing an existing node — links immediately
//         ]);

//         $company = $request->user()->company;
//         $file    = $request->file('file');
//         $size    = $file->getSize();

//         // Replacing an existing block's file → delete the old one first and credit storage back
//         if ($request->filled('old_url')) {
//             $old = MediaAsset::where('company_id', $company->id)
//                 ->where('url', $request->old_url)
//                 ->first();

//             if ($old) {
//                 Storage::disk($old->disk)->delete($old->path);
//                 $company->decrement('storage_used_bytes', $old->size);
//                 $old->delete();
//             }
//         }

//         $limit = $company->storage_limit_bytes;
//         if ($company->fresh()->storage_used_bytes + $size > $limit) {
//             return response()->json([
//                 'message' => 'Storage limit reached. Free up space or upgrade your plan to upload more media.',
//             ], 422);
//         }

//         $path = $file->store("flow-media/{$company->id}", 'public');
//         $url  = Storage::disk('public')->url($path);

//         $flowNodeId = null;
//         if ($request->filled('node_id')) {
//             $ok = FlowNode::where('id', $request->node_id)->where('flow_builder_id', $bid)->exists();
//             if ($ok) $flowNodeId = (int) $request->node_id;
//         }

//         $asset = MediaAsset::create([
//             'company_id'    => $company->id,
//             'flow_node_id'  => $flowNodeId, // null for a brand-new node — linkNodeMediaAssets() backfills it on save
//             'disk'          => 'public',
//             'path'          => $path,
//             'url'           => $url,
//             'mime_type'     => $file->getClientMimeType(),
//             'original_name' => $file->getClientOriginalName(),
//             'size'          => $size,
//         ]);

//         $company->increment('storage_used_bytes', $size);

//         return response()->json([
//             'url'       => $url,
//             'size'      => $size,
//             'mime_type' => $asset->mime_type,
//             'asset_id'  => $asset->id,
//         ]);
//     }
// }

// namespace App\Modules\Flow\Http\Controllers;

// use App\Models\FlowBuilder;
// use App\Models\FlowNode;
// use App\Modules\Flow\Http\Resources\FlowNodeResource;
// use App\Modules\Flow\Services\FlowService;
// use Illuminate\Http\JsonResponse;
// use Illuminate\Http\Request;
// use Illuminate\Routing\Controller;
// use Illuminate\Support\Facades\DB;
// use Illuminate\Support\Facades\Storage;
// use Illuminate\Validation\Rule;

// class FlowNodeController extends Controller
// {
//     // Verify builder belongs to company
//     private function builder(int $bid): FlowBuilder
//     {
//         return FlowBuilder::where('id', $bid)
//             ->where('company_id', auth()->user()->company_id)
//             ->firstOrFail();
//     }

//     // GET /flow-builders/{bid}/nodes — flat list
//     public function index(int $bid): JsonResponse
//     {
//         $this->builder($bid);

//         $nodes = FlowNode::where('flow_builder_id', $bid)
//             ->where('company_id', auth()->user()->company_id)
//             ->orderByRaw('ISNULL(parent_id) DESC')
//             ->orderBy('sort_order')
//             ->get();

//         return response()->json(['nodes' => $nodes]);
//     }

//     // POST /flow-builders/{bid}/nodes — create node
//     public function store(Request $request, int $bid): JsonResponse
//     {
//         $this->builder($bid);
//         $cid = auth()->user()->company_id;

//         $d = $request->validate([
//             'parent_id'        => ['nullable', 'integer'],
//             'title'            => ['required', 'string', 'max:100'],
//             'message'          => ['required', 'string', 'max:4096'],

//             // Multi-message: array of sequential messages sent one by one
//             'multi_messages'            => ['nullable', 'array', 'max:10'],
//             'multi_messages.*.type'     => [
//                 'required_with:multi_messages',
//                 Rule::in(['text', 'image', 'video', 'document', 'audio', 'location'])
//             ],
//             'multi_messages.*.content'  => ['nullable', 'string', 'max:4096'],
//             'multi_messages.*.url'      => ['nullable', 'url'],
//             'multi_messages.*.caption'  => ['nullable', 'string', 'max:255'],
//             'multi_messages.*.filename' => ['nullable', 'string', 'max:150'],
//             'multi_messages.*.lat'      => ['nullable', 'numeric'],
//             'multi_messages.*.lng'      => ['nullable', 'numeric'],
//             'multi_messages.*.name'     => ['nullable', 'string'],
//             'multi_messages.*.address'  => ['nullable', 'string'],

//             'type'             => ['required', Rule::in(['text', 'button', 'list', 'image', 'video', 'document', 'audio', 'location'])],
//             'reply_id'         => ['required', 'string', 'max:200'],
//             'lead_category'    => ['nullable', 'string', 'max:100'],
//             'sort_order'       => ['nullable', 'integer'],

//             // Single media (header image/video/document for button nodes)
//             'media_type'       => ['nullable', Rule::in(['image', 'video', 'document', 'audio', 'location'])],
//             'media_url'        => ['nullable', 'url'],
//             'media_caption'    => ['nullable', 'string', 'max:255'],
//             'media_filename'   => ['nullable', 'string', 'max:150'],
//             'location_lat'     => ['nullable', 'numeric'],
//             'location_lng'     => ['nullable', 'numeric'],
//             'location_name'    => ['nullable', 'string', 'max:150'],
//             'location_address' => ['nullable', 'string', 'max:255'],
//         ]);

//         // reply_id must be unique within this builder
//         if (FlowNode::where('flow_builder_id', $bid)->where('reply_id', $d['reply_id'])->exists()) {
//             return response()->json(['message' => "reply_id '{$d['reply_id']}' already used in this builder."], 422);
//         }

//         // parent_id must belong to same builder
//         if (!empty($d['parent_id'])) {
//             $ok = FlowNode::where('id', $d['parent_id'])->where('flow_builder_id', $bid)->exists();
//             if (!$ok) return response()->json(['message' => 'Parent node not found in this builder.'], 422);
//         }

//         $node = FlowNode::create([
//             'company_id'       => $cid,
//             'flow_builder_id'  => $bid,
//             'parent_id'        => $d['parent_id']      ?? null,
//             'title'            => $d['title'],
//             'message'          => $d['message'],
//             'multi_messages'   => $d['multi_messages']  ?? null,
//             'type'             => $d['type'],
//             'reply_id'         => $d['reply_id'],
//             'lead_category'    => $d['lead_category']   ?? null,
//             'sort_order'       => $d['sort_order']      ?? 0,
//             'is_active'        => true,
//             'media_type'       => $d['media_type']      ?? null,
//             'media_url'        => $d['media_url']       ?? null,
//             'media_caption'    => $d['media_caption']   ?? null,
//             'media_filename'   => $d['media_filename']  ?? null,
//             'location_lat'     => $d['location_lat']    ?? null,
//             'location_lng'     => $d['location_lng']    ?? null,
//             'location_name'    => $d['location_name']   ?? null,
//             'location_address' => $d['location_address'] ?? null,
//         ]);

//         return response()->json(['node' => $node->load('children')], 201);
//     }

//     // PUT /flow-builders/{bid}/nodes/{id}
//     public function update(Request $request, int $bid, int $id): JsonResponse
//     {
//         $this->builder($bid);

//         $node = FlowNode::where('id', $id)
//             ->where('flow_builder_id', $bid)
//             ->where('company_id', auth()->user()->company_id)
//             ->firstOrFail();

//         $d = $request->validate([
//             'title'            => ['sometimes', 'string', 'max:100'],
//             'message'          => ['sometimes', 'string', 'max:4096'],
//             'multi_messages'   => ['nullable', 'array', 'max:10'],
//             'multi_messages.*.type'     => [
//                 'required_with:multi_messages',
//                 Rule::in(['text', 'image', 'video', 'document', 'audio', 'location'])
//             ],
//             'multi_messages.*.content'  => ['nullable', 'string'],
//             'multi_messages.*.url'      => ['nullable', 'url'],
//             'multi_messages.*.caption'  => ['nullable', 'string'],
//             'multi_messages.*.filename' => ['nullable', 'string'],
//             'multi_messages.*.lat'      => ['nullable', 'numeric'],
//             'multi_messages.*.lng'      => ['nullable', 'numeric'],
//             'multi_messages.*.name'     => ['nullable', 'string'],
//             'multi_messages.*.address'  => ['nullable', 'string'],
//             'type'             => ['sometimes', Rule::in(['text', 'button', 'list', 'image', 'video', 'document', 'audio', 'location'])],
//             'lead_category'    => ['nullable', 'string', 'max:100'],
//             'sort_order'       => ['nullable', 'integer'],
//             'media_type'       => ['nullable', Rule::in(['image', 'video', 'document', 'audio', 'location'])],
//             'media_url'        => ['nullable', 'url'],
//             'media_caption'    => ['nullable', 'string', 'max:255'],
//             'media_filename'   => ['nullable', 'string', 'max:150'],
//             'location_lat'     => ['nullable', 'numeric'],
//             'location_lng'     => ['nullable', 'numeric'],
//             'location_name'    => ['nullable', 'string', 'max:150'],
//             'location_address' => ['nullable', 'string', 'max:255'],
//         ]);

//         $node->update($d);

//         return response()->json(['node' => $node->fresh()->load('children')]);
//     }

//     // DELETE /flow-builders/{bid}/nodes/{id}
//     public function destroy(int $bid, int $id): JsonResponse
//     {
//         $this->builder($bid);

//         $node = FlowNode::where('id', $id)
//             ->where('flow_builder_id', $bid)
//             ->where('company_id', auth()->user()->company_id)
//             ->firstOrFail();

//         $childCount = FlowNode::where('parent_id', $id)->count();
//         if ($childCount > 0) {
//             return response()->json([
//                 'message' => "Delete {$childCount} child node(s) first before deleting this node.",
//             ], 422);
//         }

//         $node->delete();
//         return response()->json(['message' => 'Node deleted.']);
//     }

//     // POST /flow-builders/{bid}/nodes/{id}/toggle — activate / deactivate
//     public function toggle(int $bid, int $id): JsonResponse
//     {
//         $this->builder($bid);

//         $node = FlowNode::where('id', $id)
//             ->where('flow_builder_id', $bid)
//             ->where('company_id', auth()->user()->company_id)
//             ->firstOrFail();

//         $node->update(['is_active' => !$node->is_active]);

//         return response()->json([
//             'message' => 'Node ' . ($node->is_active ? 'activated' : 'deactivated') . '.',
//             'node'    => $node->fresh(),
//         ]);
//     }

//     // POST /flow-builders/{bid}/nodes/reorder — drag-drop sort
//     public function reorder(Request $request, int $bid): JsonResponse
//     {
//         $this->builder($bid);
//         $cid = auth()->user()->company_id;

//         $d = $request->validate([
//             'order'              => ['required', 'array'],
//             'order.*.id'         => ['required', 'integer'],
//             'order.*.sort_order' => ['required', 'integer'],
//         ]);

//         DB::transaction(function () use ($d, $bid, $cid) {
//             foreach ($d['order'] as $item) {
//                 FlowNode::where('id', $item['id'])
//                     ->where('flow_builder_id', $bid)
//                     ->where('company_id', $cid)
//                     ->update(['sort_order' => $item['sort_order']]);
//             }
//         });

//         return response()->json(['message' => 'Nodes reordered.']);
//     }

//     // GET /api/flow-builders/{builder}/nodes/check-reply-id
//     public function checkReplyId(FlowBuilder $builder, Request $request): JsonResponse
//     {
//         $request->validate(['reply_id' => 'required|string|max:200']);

//         $exists = FlowNode::where('company_id', $request->user()->company_id)
//             ->where('flow_builder_id', $builder->id)
//             ->where('reply_id', $request->reply_id)
//             ->when($request->exclude_id, fn($q, $id) => $q->where('id', '!=', $id))
//             ->exists();

//         return response()->json(['exists' => $exists]);
//     }

//     // POST /api/flow-nodes/upload-media
//     public function uploadMedia(Request $request): JsonResponse
//     {
//         $request->validate(['file' => 'required|file|max:102400']); // 100MB hard cap

//         $company = $request->user()->company;
//         $file    = $request->file('file');
//         $size    = $file->getSize();

//         $limit = $company->storage_limit_bytes;
//         if ($company->storage_used_bytes + $size > $limit) {
//             return response()->json([
//                 'message' => 'Storage limit reached. Free up space or upgrade your plan to upload more media.',
//             ], 422);
//         }

//         $path = $file->store("flow-media/{$company->id}", 'public');
//         $url  = Storage::disk('public')->url($path);

//         $asset = \App\Models\MediaAsset::create([
//             'company_id'    => $company->id,
//             'disk'          => 'public',
//             'path'          => $path,
//             'url'           => $url,
//             'mime_type'     => $file->getClientMimeType(),
//             'original_name' => $file->getClientOriginalName(),
//             'size'          => $size,
//         ]);

//         $company->increment('storage_used_bytes', $size);

//         return response()->json([
//             'url' => $url,
//             'size' => $size,
//             'mime_type' => $asset->mime_type,
//             'asset_id' => $asset->id,
//         ]);
//     }
// }
