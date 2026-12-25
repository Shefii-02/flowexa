<?php

namespace App\Modules\BaileysButtons\Services;

use App\Models\Company;
use App\Modules\Flow\Support\BaileysGatewayClient;

/** Is this company's Baileys number connected right now? Flows and surveys can only go live when it is. */
class SessionCheck
{
    public function __construct(private BaileysGatewayClient $gw) {}

    public function isOpen(int $companyId): bool
    {
        $sid = Company::whereKey($companyId)->value('baileys_session_id');
        return $sid && ($this->gw->session($sid)['state'] ?? 'none') === 'open';
    }
}
