<?php

namespace App\Modules\BaileysButtons\Services;

use App\Models\Company;
use App\Modules\BaileysButtons\Models\BaileysNumber;

/** Which button-gateway session a message goes out on: the flow's own number, or (older rows without one) the company's single session. */
class NumberSession
{
    public function idFor(Company $c, ?int $numberId): string
    {
        $sid = $numberId ? BaileysNumber::where('company_id', $c->id)->whereKey($numberId)->value('session_id') : null;
        return (string) ($sid ?: $c->baileys_session_id);
    }
}
