<?php

namespace App\Modules\Flow\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Modules\BaileysButtons\Services\ActivityLogger;
use App\Modules\Flow\Support\BaileysGatewayClient;
use Illuminate\Http\Request;

/** The company's own Baileys session (one per company): connect (QR), status, disconnect. Also what the AI connector reaches. */
class BaileysSessionController extends Controller
{
    public function __construct(private BaileysGatewayClient $gw, private ActivityLogger $log) {}

    private function company(Request $r): Company { return Company::findOrFail($r->user()->company_id); }

    public function show(Request $r)
    {
        $c = $this->company($r);
        if (!$c->baileys_session_id) { return response()->json(['channel' => $c->wa_channel, 'state' => 'none', 'qr' => null, 'phone' => null, 'name' => null]); }
        $s = $this->gw->session($c->baileys_session_id);
        return response()->json(['channel' => $c->wa_channel, 'session' => $c->baileys_session_id, 'state' => $s['state'] ?? 'none', 'qr' => $s['qr'] ?? null, 'phone' => $s['phone'] ?? null, 'name' => $s['name'] ?? null]);
    }

    public function connect(Request $r)
    {
        $c = $this->company($r);
        $c->forceFill(['baileys_session_id' => $c->baileys_session_id ?: 'c' . $c->id])->save();
        if (!$this->gw->startSession($c->baileys_session_id)) { return response()->json(['message' => 'The button gateway could not start the session.'], 502); }
        $this->log->log($c->id, 'session.connected', 'Started the Baileys number connection', null, ['session' => $c->baileys_session_id], $r->user()->id);
        return response()->json(['session' => $c->baileys_session_id], 201);
    }

    public function channel(Request $r)
    {
        $data = $r->validate(['channel' => 'required|in:cloud,baileys']);
        $c = $this->company($r);
        if ($data['channel'] === 'baileys' && !$c->baileys_session_id) { return response()->json(['message' => 'Connect a Baileys session first.'], 422); }
        $c->forceFill(['wa_channel' => $data['channel']])->save();
        $this->log->log($c->id, 'channel.switched', "Flow channel switched to {$c->wa_channel}", null, [], $r->user()->id);
        return response()->json(['channel' => $c->wa_channel]);
    }

    public function destroy(Request $r)
    {
        $c = $this->company($r);
        if ($c->baileys_session_id) { $this->gw->removeSession($c->baileys_session_id); }
        $c->forceFill(['baileys_session_id' => null, 'wa_channel' => 'cloud'])->save();
        $this->log->log($c->id, 'session.disconnected', 'Disconnected the Baileys number', null, [], $r->user()->id);
        return response()->json(['message' => 'Disconnected. Flows send through the Cloud API again.']);
    }
}
