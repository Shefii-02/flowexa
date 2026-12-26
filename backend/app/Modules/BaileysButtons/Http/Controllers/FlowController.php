<?php

namespace App\Modules\BaileysButtons\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Modules\BaileysButtons\Models\BaileysFlow;
use App\Modules\BaileysButtons\Models\BaileysNumber;
use App\Modules\BaileysButtons\Services\ActivityLogger;
use App\Modules\BaileysButtons\Services\SampleFlows;
use App\Modules\BaileysButtons\Services\SessionCheck;
use Illuminate\Http\Request;

class FlowController extends Controller
{
    public const DEFAULT_NODE_LIMIT = 30;

    public function __construct(private ActivityLogger $log, private SessionCheck $session) {}

    public static function nodeLimit(int $companyId): int
    {
        return (int) (Company::whereKey($companyId)->value('baileys_node_limit') ?: self::DEFAULT_NODE_LIMIT);
    }

    private function flow(Request $r, int $id): BaileysFlow
    {
        return BaileysFlow::where('company_id', $r->user()->company_id)->findOrFail($id);
    }

    public function index(Request $r)
    {
        $cid = $r->user()->company_id;
        return response()->json([
            'flows'      => BaileysFlow::where('company_id', $cid)->when($r->filled('number_id'), fn ($q) => $q->where('number_id', (int) $r->input('number_id')))->withCount('nodes')->orderByDesc('id')->get(),
            'node_limit' => self::nodeLimit($cid),
        ]);
    }

    public function store(Request $r)
    {
        $d = $r->validate(['number_id' => 'required|integer', 'name' => 'required|string|max:150', 'trigger_type' => 'sometimes|in:keyword,any', 'trigger_keywords' => 'nullable|array', 'trigger_keywords.*' => 'string|max:100']);
        if (!BaileysNumber::where('company_id', $r->user()->company_id)->whereKey($d['number_id'])->exists()) { return response()->json(['message' => 'Choose one of your connected numbers.'], 422); }
        $flow = BaileysFlow::create(['company_id' => $r->user()->company_id, 'number_id' => $d['number_id'], 'name' => $d['name'], 'trigger_type' => $d['trigger_type'] ?? 'keyword', 'trigger_keywords' => array_values($d['trigger_keywords'] ?? [])]);
        $this->log->log($flow->company_id, 'flow.created', "Created flow \"{$flow->name}\"", $flow, [], $r->user()->id, $flow->number_id);
        return response()->json(['flow' => $flow], 201);
    }

    public function seedSamples(Request $r, SampleFlows $samples)
    {
        $d = $r->validate(['number_id' => 'required|integer']);
        $cid = $r->user()->company_id;
        if (!BaileysNumber::where('company_id', $cid)->whereKey($d['number_id'])->exists()) { return response()->json(['message' => 'Choose one of your connected numbers.'], 422); }
        $made = $samples->create($cid, $d['number_id'], $r->user()->id);
        return response()->json(['flows' => $made], $made ? 201 : 200);
    }

    public function show(Request $r, int $id)
    {
        $flow = $this->flow($r, $id);
        return response()->json(['flow' => $flow, 'nodes' => $flow->nodes, 'node_limit' => self::nodeLimit($flow->company_id)]);
    }

    public function update(Request $r, int $id)
    {
        $flow = $this->flow($r, $id);
        $d = $r->validate(['name' => 'sometimes|string|max:150', 'trigger_type' => 'sometimes|in:keyword,any', 'trigger_keywords' => 'nullable|array', 'trigger_keywords.*' => 'string|max:100']);
        if (array_key_exists('trigger_keywords', $d)) { $d['trigger_keywords'] = array_values($d['trigger_keywords'] ?? []); }
        $flow->update($d);
        $this->log->log($flow->company_id, 'flow.updated', "Updated flow \"{$flow->name}\"", $flow, [], $r->user()->id, $flow->number_id);
        return response()->json(['flow' => $flow]);
    }

    public function destroy(Request $r, int $id)
    {
        $flow = $this->flow($r, $id);
        $flow->nodes()->delete();
        $flow->delete();
        $this->log->log($flow->company_id, 'flow.deleted', "Deleted flow \"{$flow->name}\"", null, ['flow_id' => $flow->id], $r->user()->id, $flow->number_id);
        return response()->json(['message' => 'Deleted.']);
    }

    public function activate(Request $r, int $id)
    {
        $flow = $this->flow($r, $id);
        if ($flow->trigger_type === 'any') {
            if (BaileysFlow::where('company_id', $flow->company_id)->where('number_id', $flow->number_id)->where('trigger_type', 'any')->where('status', 'active')->whereKeyNot($flow->id)->exists()) {
                return response()->json(['message' => 'Another active flow already answers first messages on this number.'], 422);
            }
        } elseif (count(array_filter((array) $flow->trigger_keywords, fn ($k) => trim((string) $k) !== '')) === 0) {
            return response()->json(['message' => 'Add at least one keyword, or set the flow to start on a customer\'s first message.'], 422);
        }
        if (!$this->session->isOpen($flow->company_id, $flow->number_id)) { return response()->json(['message' => 'Connect a Baileys number first.'], 422); }
        $flow->update(['status' => 'active']);
        $this->log->log($flow->company_id, 'flow.activated', "Activated flow \"{$flow->name}\"", $flow, [], $r->user()->id, $flow->number_id);
        return response()->json(['flow' => $flow]);
    }

    public function deactivate(Request $r, int $id)
    {
        $flow = $this->flow($r, $id);
        $flow->update(['status' => 'draft']);
        $this->log->log($flow->company_id, 'flow.deactivated', "Deactivated flow \"{$flow->name}\"", $flow, [], $r->user()->id, $flow->number_id);
        return response()->json(['flow' => $flow]);
    }

    public function setNodeLimit(Request $r, int $company)
    {
        $d = $r->validate(['limit' => 'nullable|integer|min:1|max:1000']);
        $c = Company::findOrFail($company);
        Company::whereKey($c->id)->update(['baileys_node_limit' => $d['limit'] ?? null]);   // query update: no model events (CompanyObserver)
        $this->log->log($c->id, 'flow.limit_changed', 'Node limit set to ' . ($d['limit'] ?? 'default'), null, [], $r->user()->id);
        return response()->json(['limit' => $d['limit'] ?? null]);
    }
}
