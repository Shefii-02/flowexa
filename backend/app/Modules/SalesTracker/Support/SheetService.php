<?php

namespace App\Modules\SalesTracker\Support;

use App\Modules\SalesTracker\Models\TrackerSheet;
use App\Modules\SalesTracker\Models\TrackerTemplate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** One sheet per company per month. The sheet keeps a snapshot of its template's columns, so a later template change only reaches later months. */
class SheetService
{
    public function __construct(private readonly TemplateService $templates) {}

    public static function validMonth(string $month): bool
    {
        return (bool) preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month);
    }

    /** The month's sheet, created from the company's default template the first time anyone needs it. */
    public function forMonth(int $companyId, string $month): TrackerSheet
    {
        return TrackerSheet::where('company_id', $companyId)->where('month', $month)->first() ?? $this->createFrom($companyId, $month, $this->templates->default($companyId));
    }

    /** Admin picks which template a month uses. Allowed only while the month has no entries. */
    public function chooseTemplate(int $companyId, string $month, int $templateId): TrackerSheet
    {
        $template = TrackerTemplate::where('company_id', $companyId)->findOrFail($templateId);
        $sheet = TrackerSheet::where('company_id', $companyId)->where('month', $month)->first();
        if (!$sheet) { return $this->createFrom($companyId, $month, $template); }
        if ($sheet->entries()->exists()) {
            throw ValidationException::withMessages(['template_id' => ['This month already has entries, so its template is locked. You can still “Update to latest template” to add new columns.']]);
        }
        $sheet->update(['template_id' => $template->id, 'columns' => $template->columns]);
        return $sheet->fresh();
    }

    /** Add the columns the template has gained since this month was created. Nothing is ever removed or reordered. */
    public function updateToLatest(TrackerSheet $sheet): TrackerSheet
    {
        $template = $sheet->template_id ? TrackerTemplate::where('company_id', $sheet->company_id)->find($sheet->template_id) : null;
        $template ??= $this->templates->default((int) $sheet->company_id);
        $have = array_column($sheet->columns, 'key');
        $added = array_values(array_filter($template->columns, fn ($c) => !in_array($c['key'], $have, true)));
        if ($added) { $sheet->update(['columns' => array_merge($sheet->columns, $added)]); }
        return $sheet->fresh();
    }

    /** user_id => monthly target. A row for the month beats the common row (month NULL). */
    public function targets(int $companyId, string $month): array
    {
        $out = [];
        $rows = DB::table('hr_staff_targets')->where('company_id', $companyId)->where(fn ($q) => $q->whereNull('month')->orWhere('month', $month))
            ->orderByRaw('month IS NULL DESC')->get(['user_id', 'month', 'monthly_target']);   // common rows first, then the month's rows overwrite them
        foreach ($rows as $r) { $out[(int) $r->user_id] = (float) $r->monthly_target; }
        return $out;
    }

    /** $month null = the common target that applies to every month without its own. */
    public function setTarget(int $companyId, int $userId, ?string $month, float $amount): void
    {
        $where = ['user_id' => $userId, 'month' => $month];
        $exists = DB::table('hr_staff_targets')->where('user_id', $userId)->when($month === null, fn ($q) => $q->whereNull('month'), fn ($q) => $q->where('month', $month))->exists();
        if ($exists) {
            DB::table('hr_staff_targets')->where('user_id', $userId)->when($month === null, fn ($q) => $q->whereNull('month'), fn ($q) => $q->where('month', $month))
                ->update(['company_id' => $companyId, 'monthly_target' => max(0, $amount), 'updated_at' => now()]);
        } else {
            DB::table('hr_staff_targets')->insert($where + ['company_id' => $companyId, 'monthly_target' => max(0, $amount), 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    private function createFrom(int $companyId, string $month, TrackerTemplate $template): TrackerSheet
    {
        // two first requests for a new month can race: the unique (company, month) key lets one win and the other read its sheet
        return TrackerSheet::createOrFirst(['company_id' => $companyId, 'month' => $month], ['template_id' => $template->id, 'columns' => $template->columns]);
    }
}
