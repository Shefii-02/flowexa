<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Installments & Incentives" became its own service. So nobody loses what they have today, every plan that lists its services explicitly and
 * already includes Leads gets the new one too; the superadmin can untick it on any plan that should not have it. A plan with no list
 * (all services) already includes it.
 */
return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('plans') || !Schema::hasColumn('plans', 'modules')) { return; }
        foreach (DB::table('plans')->whereNotNull('modules')->get(['id', 'modules']) as $p) {
            $m = json_decode((string) $p->modules, true);
            if (!is_array($m) || in_array('installments', $m, true) || !in_array('leads', $m, true)) { continue; }
            $m[] = 'installments';
            DB::table('plans')->where('id', $p->id)->update(['modules' => json_encode(array_values($m))]);
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('plans') || !Schema::hasColumn('plans', 'modules')) { return; }
        foreach (DB::table('plans')->whereNotNull('modules')->get(['id', 'modules']) as $p) {
            $m = json_decode((string) $p->modules, true);
            if (is_array($m)) { DB::table('plans')->where('id', $p->id)->update(['modules' => json_encode(array_values(array_diff($m, ['installments'])))]); }
        }
    }
};
