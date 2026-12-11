<?php

namespace App\Console\Commands;

use App\Modules\Accounts\Http\Controllers\RecurringController;
use App\Modules\Accounts\Support\PaymentService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Creates every recurring invoice / bill that is due (next date today or earlier), once per missed date. A template that cannot post (closed period, missing ledger) is skipped and reported, not retried forever. */
class RunRecurringVouchers extends Command
{
    protected $signature = 'accounts:run-recurring {--company=}';
    protected $description = 'Create the recurring invoices and bills that are due';

    public function handle(PaymentService $payments): int
    {
        $ctl = new RecurringController($payments); $made = 0; $failed = 0;
        $due = DB::table('acc_recurring')->where('is_active', true)->whereNotIn('company_id', \App\Support\CompanyLock::lockedIds())->whereDate('next_date', '<=', today())->when($this->option('company'), fn ($q, $c) => $q->where('company_id', $c))->orderBy('next_date')->get();
        foreach ($due as $t) {
            for ($guard = 0; $guard < 12; $guard++) {   // catch up missed dates, but never loop forever
                $t = DB::table('acc_recurring')->find($t->id);
                if (!$t->is_active || $t->next_date > today()->toDateString()) { break; }
                try { $ctl->createFrom($t); $made++; }
                catch (\Throwable $e) { $failed++; report($e); $this->warn("#{$t->id} {$t->title}: " . $e->getMessage()); DB::table('acc_recurring')->where('id', $t->id)->update(['is_active' => false]); break; }
            }
        }
        $this->info("Created {$made} voucher(s)" . ($failed ? ", {$failed} template(s) paused because they could not post" : '') . '.');
        return self::SUCCESS;
    }
}
