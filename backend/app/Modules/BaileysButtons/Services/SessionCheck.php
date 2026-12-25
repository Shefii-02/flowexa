<?php

namespace App\Modules\BaileysButtons\Services;

use App\Models\Company;
use App\Modules\BaileysButtons\Models\BaileysNumber;
use App\Modules\Flow\Support\BaileysGatewayClient;
use Illuminate\Http\Client\ConnectionException;

/** Is this company's Baileys number connected right now? Flows and surveys can only go live when it is. */
class SessionCheck
{
    public function __construct(private BaileysGatewayClient $gw) {}

    /** With a number: that number's session; without (legacy rows): the company's single session. */
    public function isOpen(int $companyId, ?int $numberId = null): bool
    {
        $sid = $numberId ? BaileysNumber::where('company_id', $companyId)->whereKey($numberId)->value('session_id') : Company::whereKey($companyId)->value('baileys_session_id');
        if (!$sid) { return false; }
        try { return ($this->gw->session($sid)['state'] ?? 'none') === 'open'; }
        catch (ConnectionException) { return false; }   // gateway down: same answer as "not connected"
    }
}
