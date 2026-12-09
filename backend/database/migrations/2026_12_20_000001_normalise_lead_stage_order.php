<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Custom open stages added before the "new stages go before Enrolled" rule sit after Enrolled / Lost: a lead in one of them showed Enrolled as already done. Open stages first, then won, then lost — each keeping its current relative order. */
return new class extends Migration {
    public function up(): void
    {
        foreach (DB::table('lead_stages')->distinct()->pluck('company_id') as $cid) {
            $rows = DB::table('lead_stages')->where('company_id', $cid)->orderBy('sort')->orderBy('id')->get();
            $order = $rows->sortBy(fn ($r) => [['open' => 0, 'won' => 1, 'lost' => 2][$r->type] ?? 0, (int) $r->sort, (int) $r->id])->values();
            foreach ($order as $i => $r) {
                if ((int) $r->sort !== $i + 1) { DB::table('lead_stages')->where('id', $r->id)->update(['sort' => $i + 1, 'updated_at' => now()]); }
            }
        }
    }

    public function down(): void {}
};
