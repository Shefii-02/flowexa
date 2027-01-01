<?php

namespace App\Modules\SalesTracker\Support;

use App\Models\Company;
use App\Models\GoogleIntegration;
use App\Modules\Google\GoogleClient;
use App\Modules\SalesTracker\Jobs\SyncEntryToSheet;
use App\Modules\SalesTracker\Models\TrackerEntry;
use App\Modules\SalesTracker\Models\TrackerSheet;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * One-way mirror of the Sales Tracker into Google Sheets: one spreadsheet per month, one row per entry, found again by the row number kept on the
 * entry (rows are never removed — a deleted entry is marked "Deleted" — so numbers never shift). Edits made in Google are not read back; the next
 * sync overwrites them, and "Resync month" rewrites the whole spreadsheet from the app. Everything here is queued and best-effort.
 */
class TrackerSheetSync
{
    private array $names = [];

    public function __construct(private readonly GoogleClient $google, private readonly EntryService $entries) {}

    /** The plan must include Google Sheets AND a Google account must be connected (same rule as the lead sheet). */
    public function options(?Company $company): array
    {
        $inPlan = !$company?->plan || (bool) $company->plan->google_sheets_enabled;
        $integration = $company ? GoogleIntegration::where('company_id', $company->id)->where('is_active', true)->first() : null;
        $reason = !$inPlan ? 'Google Sheets is not included in your plan.' : (!$integration ? 'Connect a Google account first (Settings → Integrations → Google).' : null);
        return ['available' => $reason === null, 'in_plan' => $inPlan, 'connected' => (bool) $integration, 'email' => $integration?->google_email, 'reason' => $reason];
    }

    public function enabled(int $companyId): bool
    {
        return (bool) DB::table('sales_tracker_settings')->where('company_id', $companyId)->value('google_sync');
    }

    public function setEnabled(int $companyId, bool $on): void
    {
        if ($on && ($o = $this->options(Company::find($companyId)))['available'] === false) {
            throw ValidationException::withMessages(['enabled' => [$o['reason']]]);
        }
        DB::table('sales_tracker_settings')->updateOrInsert(['company_id' => $companyId], ['google_sync' => $on, 'updated_at' => now(), 'created_at' => now()]);
    }

    /** Called after any entry change; a no-op unless the company switched the sync on. */
    public function queue(TrackerEntry $e): void
    {
        if ($this->enabled((int) $e->company_id)) { SyncEntryToSheet::dispatch((int) $e->id, (int) $e->sheet_id); }
    }

    public function sync(int $entryId): void
    {
        $e = TrackerEntry::withTrashed()->find($entryId);
        $sheet = $e ? TrackerSheet::find($e->sheet_id) : null;
        if (!$e || !$sheet || !$this->enabled((int) $e->company_id)) { return; }
        if (!($i = $this->integration((int) $e->company_id))) { $this->switchOff((int) $e->company_id); return; }

        $id = $sheet->google_spreadsheet_id ?: $this->createSpreadsheet($i, $sheet);
        $computed = $e->trashed() ? null : $this->entries->withComputed($sheet, [$e->id])->first();
        $row = $this->row($sheet, $e, $computed);
        try {
            if ($e->google_row) { $this->google->updateRow($i, $id, (int) $e->google_row, $row); }
            else { $n = $this->google->appendRow($i, $id, $row); $e->forceFill(['google_row' => $n ?: null])->saveQuietly(); }
        } catch (\Throwable $t) {
            if (!str_contains(strtolower($t->getMessage()), 'not found')) { throw $t; }
            Log::info("Sales tracker: the Google sheet for {$sheet->month} (company {$sheet->company_id}) no longer exists — recreating it");
            $this->resync($sheet->fresh(), true);   // a spreadsheet deleted on Google's side is replaced once, with everything in it
        }
    }

    /** Rewrite the whole month's spreadsheet from the app. Safe to run any number of times. */
    public function resync(TrackerSheet $sheet, bool $recreate = false): TrackerSheet
    {
        $i = $this->integration((int) $sheet->company_id);
        if (!$i) { throw ValidationException::withMessages(['google' => ['Connect a Google account first (Settings → Integrations → Google).']]); }
        $id = (!$recreate && $sheet->google_spreadsheet_id) ? $sheet->google_spreadsheet_id : $this->createSpreadsheet($i, $sheet);
        $computed = $this->entries->withComputed($sheet)->keyBy('id');
        $rows = [$this->header($sheet)];
        foreach (TrackerEntry::withTrashed()->where('sheet_id', $sheet->id)->orderBy('id')->get() as $n => $e) {
            $rows[] = $this->row($sheet, $e, $computed->get($e->id));
            $e->forceFill(['google_row' => $n + 2])->saveQuietly();
        }
        $this->google->writeAll($i, $id, $rows);
        $sheet->update(['sync_state' => 'ok']);
        return $sheet->fresh();
    }

    public function header(TrackerSheet $sheet): array
    {
        return array_merge(array_column($sheet->columns, 'label'), ['Status', 'Employee', 'Verification', 'Duplicate', 'Entry ID']);
    }

    private function row(TrackerSheet $sheet, TrackerEntry $e, ?array $computed): array
    {
        $d = $computed['data'] ?? $e->data;
        $cells = array_map(fn ($c) => $d[$c['key']] ?? '', $sheet->columns);
        return array_merge($cells, [$e->trashed() ? 'Deleted' : $e->status, $this->staff($e->user_id), $e->verification, $e->duplicate_of ? '#' . $e->duplicate_of : '', $e->id]);
    }

    private function staff(?int $userId): string
    {
        return $userId ? ($this->names[$userId] ??= (string) DB::table('users')->where('id', $userId)->value('name')) : '';
    }

    private function createSpreadsheet(GoogleIntegration $i, TrackerSheet $sheet): string
    {
        $company = Company::where('id', $sheet->company_id)->value('name') ?: config('app.name');
        $title = "{$company} — Sales Tracker — " . Carbon::createFromFormat('!Y-m', $sheet->month)->format('M Y');
        $made = $this->google->createSpreadsheet($i, $title, null, $this->header($sheet));
        $sheet->update(['google_spreadsheet_id' => $made['id'], 'google_url' => $made['url'], 'sync_state' => 'ok']);
        return $made['id'];
    }

    private function integration(int $companyId): ?GoogleIntegration
    {
        return GoogleIntegration::where('company_id', $companyId)->where('is_active', true)->first();
    }

    /** Google is not connected: the sync cannot work, so it switches itself off (the admin turns it on again after reconnecting). */
    private function switchOff(int $companyId): void
    {
        DB::table('sales_tracker_settings')->where('company_id', $companyId)->update(['google_sync' => false, 'updated_at' => now()]);
        Log::info("Sales tracker: company {$companyId} has no active Google connection — sync switched off");
    }
}
