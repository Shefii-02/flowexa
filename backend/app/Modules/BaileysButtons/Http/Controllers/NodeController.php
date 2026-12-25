<?php

namespace App\Modules\BaileysButtons\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\BaileysButtons\Models\BaileysFlow;
use App\Modules\BaileysButtons\Models\BaileysNode;
use App\Modules\BaileysButtons\Services\ActivityLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class NodeController extends Controller
{
    public const TYPES = ['text', 'button', 'list', 'media', 'delay', 'capture'];
    public const MAX_CHILDREN = ['button' => 3, 'list' => 10];   // every other step continues to exactly one next step

    public function __construct(private ActivityLogger $log) {}

    private function flow(Request $r, int $id): BaileysFlow
    {
        return BaileysFlow::where('company_id', $r->user()->company_id)->findOrFail($id);
    }

    private function rules(): array
    {
        return [
            'type'          => ['required', Rule::in(self::TYPES)],
            'parent_id'     => 'nullable|integer',
            'title'         => 'nullable|string|max:100',
            'message'       => 'nullable|string|max:4000',
            'reply_id'      => 'nullable|string|max:100',
            'media_type'    => ['nullable', Rule::in(['image', 'video', 'document'])],
            'media_url'     => ['nullable', 'url', 'starts_with:https://', 'max:1000'],   // the gateway fetches it: https only
            'delay_seconds' => 'nullable|integer|min:1|max:86400',
            'capture_key'   => 'nullable|string|max:60|regex:/^[A-Za-z0-9_]+$/',
            'sort_order'    => 'nullable|integer|min:0',
        ];
    }

    /** @return string|null a 422 message when the step lacks what its type needs */
    private function typeProblem(array $n): ?string
    {
        return match ($n['type'] ?? null) {
            'media'   => empty($n['media_type']) || empty($n['media_url']) ? 'A media step needs a media type and a file URL.' : null,
            'capture' => empty($n['capture_key']) || trim((string) ($n['message'] ?? '')) === '' ? 'An ask step needs a question and a name to save the answer as.' : null,
            'delay'   => empty($n['delay_seconds']) ? 'A delay step needs the number of seconds to wait.' : null,
            default   => null,
        };
    }

    public function index(Request $r, int $flowId)
    {
        return response()->json(['nodes' => $this->flow($r, $flowId)->nodes]);
    }

    public function store(Request $r, int $flowId)
    {
        $flow = $this->flow($r, $flowId);
        $d = $r->validate($this->rules());

        if ($problem = $this->typeProblem($d)) { return response()->json(['message' => $problem], 422); }
        $limit = FlowController::nodeLimit($flow->company_id);
        if ($flow->nodes()->count() >= $limit) {
            return response()->json(['message' => "This flow has reached its limit of {$limit} nodes."], 422);
        }
        if (!empty($d['parent_id'])) {
            $parent = BaileysNode::where('flow_id', $flow->id)->find($d['parent_id']);
            if (!$parent) { return response()->json(['message' => 'Parent node not found in this flow.'], 422); }
            $max = self::MAX_CHILDREN[$parent->type] ?? 1;
            if ($parent->children()->count() >= $max) {
                return response()->json(['message' => $max === 1 ? 'This step can only continue to one next step.' : "A {$parent->type} node can have at most {$max} options."], 422);
            }
        }

        $siblings = BaileysNode::where('flow_id', $flow->id)->where('parent_id', $d['parent_id'] ?? null)->count();
        $node = BaileysNode::create($d + ['flow_id' => $flow->id, 'sort_order' => $d['sort_order'] ?? $siblings]);
        if (!$node->reply_id) { $node->update(['reply_id' => 'n' . $node->id]); }
        $this->log->log($flow->company_id, 'node.created', "Added {$node->type} node to \"{$flow->name}\"", $node, [], $r->user()->id, $flow->number_id);
        return response()->json(['node' => $node->fresh()], 201);
    }

    public function update(Request $r, int $flowId, int $id)
    {
        $flow = $this->flow($r, $flowId);
        $node = BaileysNode::where('flow_id', $flow->id)->findOrFail($id);
        $d = $r->validate(array_map(fn ($rule) => is_string($rule) ? 'sometimes|' . $rule : $rule, array_diff_key($this->rules(), ['parent_id' => 1])) + ['type' => ['sometimes', Rule::in(self::TYPES)]]);
        if ($problem = $this->typeProblem(array_merge($node->only(['type', 'message', 'media_type', 'media_url', 'delay_seconds', 'capture_key']), $d))) { return response()->json(['message' => $problem], 422); }
        $node->update($d);
        $this->log->log($flow->company_id, 'node.updated', "Edited {$node->type} node in \"{$flow->name}\"", $node, [], $r->user()->id, $flow->number_id);
        return response()->json(['node' => $node]);
    }

    public function destroy(Request $r, int $flowId, int $id)
    {
        $flow = $this->flow($r, $flowId);
        $node = BaileysNode::where('flow_id', $flow->id)->findOrFail($id);
        $ids = [$node->id];
        for ($frontier = [$node->id]; $frontier;) {   // remove the whole branch
            $frontier = BaileysNode::whereIn('parent_id', $frontier)->pluck('id')->all();
            $ids = array_merge($ids, $frontier);
        }
        BaileysNode::whereIn('id', $ids)->delete();
        $this->log->log($flow->company_id, 'node.deleted', "Deleted node from \"{$flow->name}\"", null, ['nodes' => count($ids)], $r->user()->id, $flow->number_id);
        return response()->json(['message' => 'Deleted.']);
    }
}
