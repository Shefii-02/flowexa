<?php

namespace App\Modules\BaileysButtons\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Modules\BaileysButtons\Models\BaileysFlow;
use App\Modules\BaileysButtons\Models\BaileysFlowSession;
use App\Modules\BaileysButtons\Models\BaileysNode;
use App\Modules\BaileysButtons\Models\BaileysNumber;
use App\Modules\BaileysButtons\Models\BaileysSurvey;
use App\Modules\BaileysButtons\Models\BaileysSurveyAnswer;
use App\Modules\BaileysButtons\Models\BaileysSurveyResponse;
use App\Modules\BaileysButtons\Services\ActivityLogger;
use App\Modules\Flow\Support\BaileysGatewayClient;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The company's linked WhatsApp numbers: add (asks for the number → pairing code), list as cards, rename, reconnect, delete. */
class NumberController extends Controller
{
    public const DEFAULT_LIMIT = 3;

    public function __construct(private BaileysGatewayClient $gw, private ActivityLogger $log) {}

    public static function limitFor(int $companyId): int
    {
        return (int) (Company::whereKey($companyId)->value('baileys_number_limit') ?: self::DEFAULT_LIMIT);
    }

    private function number(Request $r, int $id): BaileysNumber
    {
        return BaileysNumber::where('company_id', $r->user()->company_id)->findOrFail($id);
    }

    /** The number plus what the gateway says right now (state, QR, pairing code, linked phone / name). */
    private function present(BaileysNumber $n): array
    {
        try { $live = $this->gw->sessionQuick($n->session_id); } catch (ConnectionException) { $live = ['state' => 'none']; }
        $state = $live['state'] ?? 'none';
        if ($state === 'open' && !empty($live['phone']) && $live['phone'] !== $n->phone
            && !BaileysNumber::where('company_id', $n->company_id)->where('phone', $live['phone'])->whereKeyNot($n->id)->exists()) {   // never create a duplicate
            $n->update(['phone' => $live['phone']]);
        }
        return [
            'id' => $n->id, 'label' => $n->label, 'phone' => $n->phone, 'session_id' => $n->session_id,
            'state' => $state, 'qr' => $live['qr'] ?? null, 'pairing_code' => $live['pairingCode'] ?? null, 'name' => $live['name'] ?? null,
            'flows_count' => $n->flows_count ?? $n->flows()->count(), 'surveys_count' => $n->surveys_count ?? $n->surveys()->count(),
        ];
    }

    public function index(Request $r)
    {
        $cid = $r->user()->company_id;
        return response()->json([
            'numbers' => BaileysNumber::where('company_id', $cid)->withCount(['flows', 'surveys'])->orderBy('id')->get()->map(fn ($n) => $this->present($n))->all(),
            'limit'   => self::limitFor($cid),
        ]);
    }

    public function store(Request $r)
    {
        $cid = $r->user()->company_id;
        $d = $r->validate(['label' => 'required|string|max:100', 'phone' => 'required|string|max:30']);
        $phone = preg_replace('/\D/', '', $d['phone']);
        if (strlen($phone) < 8 || strlen($phone) > 15) { return response()->json(['message' => 'Enter the WhatsApp number with country code, digits only (8–15 digits).'], 422); }
        $limit = self::limitFor($cid);

        // The checks and the insert run under a lock on the company row, so two simultaneous adds cannot both pass (the unique index is the backstop).
        try {
            $n = DB::transaction(function () use ($cid, $d, $phone, $limit) {
                Company::whereKey($cid)->lockForUpdate()->first();
                if (BaileysNumber::where('company_id', $cid)->where('phone', $phone)->exists()) { return 'This number is already added.'; }
                if (BaileysNumber::where('company_id', $cid)->count() >= $limit) { return "You can connect up to {$limit} numbers."; }
                $n = BaileysNumber::create(['company_id' => $cid, 'label' => $d['label'], 'phone' => $phone, 'session_id' => 'pending-' . Str::uuid()]);
                $n->update(['session_id' => "c{$cid}n{$n->id}"]);
                return $n;
            });
        } catch (QueryException) {
            return response()->json(['message' => 'This number is already added.'], 422);
        }
        if (is_string($n)) { return response()->json(['message' => $n], 422); }
        try { $started = $this->gw->startSession($n->session_id, $phone); } catch (ConnectionException) { $started = false; }
        if (!$started) {
            $n->delete();
            return response()->json(['message' => 'The button gateway could not start the session.'], 502);
        }
        $this->log->log($cid, 'number.created', "Added number \"{$n->label}\" ({$phone})", null, [], $r->user()->id, $n->id);
        return response()->json(['number' => $this->present($n)], 201);
    }

    public function show(Request $r, int $id)
    {
        return response()->json(['number' => $this->present($this->number($r, $id))]);
    }

    public function update(Request $r, int $id)
    {
        $n = $this->number($r, $id);
        $d = $r->validate(['label' => 'required|string|max:100']);
        $n->update(['label' => $d['label']]);
        $this->log->log($n->company_id, 'number.updated', "Renamed a number to \"{$n->label}\"", null, [], $r->user()->id, $n->id);
        return response()->json(['number' => $this->present($n)]);
    }

    public function reconnect(Request $r, int $id)
    {
        $n = $this->number($r, $id);
        try { $started = $this->gw->startSession($n->session_id, $n->phone); } catch (ConnectionException) { $started = false; }
        if (!$started) { return response()->json(['message' => 'The button gateway could not start the session.'], 502); }
        $this->log->log($n->company_id, 'number.reconnected', "Reconnecting \"{$n->label}\"", null, [], $r->user()->id, $n->id);
        return response()->json(['number' => $this->present($n)]);
    }

    public function destroy(Request $r, int $id)
    {
        $n = $this->number($r, $id);
        $live = $n->flows()->where('status', 'active')->count() + $n->surveys()->where('status', 'active')->count();
        if ($live > 0) { return response()->json(['message' => 'Deactivate this number\'s flows and surveys first.'], 422); }

        // Take the session off the gateway first: if that fails nothing is deleted, so the number can't live on there with no owner.
        try { $removed = $this->gw->removeSession($n->session_id); } catch (ConnectionException) { $removed = false; }
        if (!$removed) { return response()->json(['message' => 'The button gateway could not remove this number. Try again in a moment.'], 502); }

        DB::transaction(function () use ($n) {
            $flowIds = $n->flows()->pluck('id');
            BaileysNode::whereIn('flow_id', $flowIds)->delete();
            $n->flows()->delete();
            BaileysFlowSession::where('number_id', $n->id)->delete();
            $surveyIds = $n->surveys()->pluck('id');
            BaileysSurveyAnswer::whereIn('response_id', BaileysSurveyResponse::whereIn('survey_id', $surveyIds)->pluck('id'))->delete();
            BaileysSurveyResponse::whereIn('survey_id', $surveyIds)->delete();
            \App\Modules\BaileysButtons\Models\BaileysSurveyQuestion::whereIn('survey_id', $surveyIds)->delete();
            $n->surveys()->delete();
            \App\Modules\BaileysButtons\Models\BaileysMessage::where('number_id', $n->id)->delete();
            \App\Modules\BaileysButtons\Models\BaileysConversation::where('number_id', $n->id)->delete();
            // the old single-session channel (Cloud flows sent through this number) dies with its session
            Company::whereKey($n->company_id)->where('baileys_session_id', $n->session_id)->update(['baileys_session_id' => null, 'wa_channel' => 'cloud']);
        });
        $this->log->log($n->company_id, 'number.deleted', "Deleted number \"{$n->label}\"", null, ['phone' => $n->phone], $r->user()->id);
        $n->delete();
        return response()->json(['message' => 'Deleted.']);
    }

    public function setLimit(Request $r, int $company)
    {
        $d = $r->validate(['limit' => 'nullable|integer|min:1|max:50']);
        $c = Company::findOrFail($company);
        Company::whereKey($c->id)->update(['baileys_number_limit' => $d['limit'] ?? null]);   // query update: no model events (CompanyObserver)
        $this->log->log($c->id, 'number.limit_changed', 'Number limit set to ' . ($d['limit'] ?? 'default'), null, [], $r->user()->id);
        return response()->json(['limit' => $d['limit'] ?? null]);
    }
}
