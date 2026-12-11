<?php

namespace App\Modules\Accounts\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The company's GST filing calendar. Monthly filers: GSTR-1 and GSTR-3B for every month, due on the configured day of the next month (standard: 11th and 20th).
 * Quarterly (QRMP) filers: one return per quarter, due the month after it ends (standard: GSTR-1 on the 13th, GSTR-3B on the 22nd or 24th — set the day).
 * A due date can be overridden per return and period when the government extends it, and a return can be marked filed (with its ARN).
 * Periods are listed from the first month with any sales or purchases, so a new business doesn't start out "overdue" for years it didn't exist.
 */
class GstCalendar
{
    public const STANDARD = ['monthly' => ['GSTR-1' => 11, 'GSTR-3B' => 20], 'quarterly' => ['GSTR-1' => 13, 'GSTR-3B' => 22]];

    public function __construct(private readonly AccountsService $acc) {}

    public function dueDay(object $settings, string $return): int
    {
        $freq = $settings->gst_filing === 'quarterly' ? 'quarterly' : 'monthly';
        $col = $return === 'GSTR-1' ? 'gstr1_due_day' : 'gstr3b_due_day';
        return (int) ($settings->{$col} ?: self::STANDARD[$freq][$return]);
    }

    /** Last day of the tax period a filing key (YYYY-MM) covers: that month, or for quarterly filers the quarter ending in it. */
    public static function periodEnd(string $period): Carbon
    {
        return Carbon::createFromFormat('Y-m', $period)->endOfMonth();
    }

    public static function periodLabel(string $period, bool $quarterly): string
    {
        $end = Carbon::createFromFormat('Y-m', $period);
        return $quarterly ? $end->copy()->subMonths(2)->format('M') . '–' . $end->format('M Y') : $end->format('M Y');
    }

    /** @return list<array<string,mixed>> */
    public function items(int $cid, ?Carbon $today = null): array
    {
        $today = ($today ?? Carbon::today())->copy()->startOfDay();
        $s = $this->acc->settings($cid);
        $quarterly = $s->gst_filing === 'quarterly';
        $first = AccVoucherFirst::month($cid);
        if (!$first) { return []; }

        // the tax periods that have ended (or are ending) from the first transaction month up to now — at most the last 12
        $periods = [];
        for ($m = $today->copy()->startOfMonth(); $m->gte($first) && count($periods) < ($quarterly ? 4 : 12); $m->subMonth()) {
            if ($quarterly && !in_array((int) $m->month, [3, 6, 9, 12], true)) { continue; }
            if ($m->copy()->endOfMonth()->gt($today) && $m->month !== $today->month) { continue; }
            $periods[] = $m->format('Y-m');
        }
        // the period now running is not due yet but is worth showing next to the one before it
        $filings = DB::table('acc_gst_filings')->where('company_id', $cid)->get()->keyBy(fn ($f) => $f->return . '|' . $f->period);
        $out = [];
        foreach ($periods as $p) {
            foreach (['GSTR-1', 'GSTR-3B'] as $ret) {
                $f = $filings[$ret . '|' . $p] ?? null;
                $due = self::periodEnd($p)->addMonthNoOverflow()->startOfMonth()->day(min($this->dueDay($s, $ret), self::periodEnd($p)->addMonthNoOverflow()->daysInMonth));
                $effective = $f && $f->due_date_override ? Carbon::parse($f->due_date_override) : $due;
                $filed = $f && $f->filed_on;
                $left = (int) $today->diffInDays($effective, false);
                $out[] = ['id' => $f->id ?? null, 'return' => $ret, 'period' => $p, 'label' => self::periodLabel($p, $quarterly), 'due_date' => $effective->toDateString(), 'standard_due_date' => $due->toDateString(),
                    'overridden' => $f && $f->due_date_override && Carbon::parse($f->due_date_override)->ne($due), 'days_left' => $left, 'filed_on' => $f?->filed_on, 'arn' => $f?->arn,
                    'status' => $filed ? 'filed' : ($left < 0 ? 'overdue' : ($left <= 7 ? 'due_soon' : 'upcoming'))];
            }
        }
        usort($out, fn ($a, $b) => [$a['due_date'], $a['return']] <=> [$b['due_date'], $b['return']]);
        return $out;
    }

    /** The next return still to be filed (overdue ones first). */
    public function next(array $items): ?array
    {
        foreach ($items as $i) { if ($i['status'] !== 'filed') { return $i; } }
        return null;
    }
}

/** The month of the company's first sales or purchase voucher — where the filing calendar starts. */
final class AccVoucherFirst
{
    public static function month(int $cid): ?Carbon
    {
        $d = DB::table('acc_vouchers')->where('company_id', $cid)->where('is_cancelled', false)->whereIn('type', ['sales', 'purchase', 'income', 'expense', 'credit_note', 'debit_note'])->min('date');
        return $d ? Carbon::parse($d)->startOfMonth() : null;
    }
}
