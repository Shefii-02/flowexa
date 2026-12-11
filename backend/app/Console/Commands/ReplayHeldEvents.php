<?php

namespace App\Console\Commands;

use App\Support\HeldEvents;
use Illuminate\Console\Command;

/** Processes the inbound events that were held while a company's plan had ended, for every company that is running again. */
class ReplayHeldEvents extends Command
{
    protected $signature = 'events:replay-held {--company=}';
    protected $description = 'Replay inbound WhatsApp / Instagram / Meta-lead events held during an expired plan';

    public function handle(): int
    {
        $ids = $this->option('company') ? [(int) $this->option('company')] : HeldEvents::companiesReady();
        foreach ($ids as $id) {
            $r = HeldEvents::replay($id);
            $this->info("company {$id}: replayed {$r['replayed']}, expired {$r['expired']}, failed {$r['failed']}");
        }
        return self::SUCCESS;
    }
}
