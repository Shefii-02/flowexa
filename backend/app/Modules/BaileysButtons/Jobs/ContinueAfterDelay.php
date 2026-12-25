<?php

namespace App\Modules\BaileysButtons\Jobs;

use App\Modules\BaileysButtons\Models\BaileysFlowSession;
use App\Modules\BaileysButtons\Services\ButtonFlowEngine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Fires when a flow's delay node has waited long enough: carries on with that node's next step. */
class ContinueAfterDelay implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(public int $sessionId, public int $nodeId) {}

    public function handle(ButtonFlowEngine $engine): void
    {
        $s = BaileysFlowSession::find($this->sessionId);
        if ($s) { $engine->resumeAfterDelay($s, $this->nodeId); }
    }
}
