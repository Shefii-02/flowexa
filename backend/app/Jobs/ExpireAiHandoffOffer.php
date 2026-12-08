<?php

namespace App\Jobs;

use App\Services\LeadAssignment\AiStaffHandoffService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/** Fires when an AI hand-off offer's time is up: if that staff member never answered, the lead moves on to the next person in the queue. */
class ExpireAiHandoffOffer implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public function __construct(private readonly int $assignmentId, private readonly int $notificationId) {}

    public function handle(AiStaffHandoffService $service): void
    {
        $service->expireOffer($this->assignmentId, $this->notificationId);
    }
}
