<?php

namespace App\Modules\SalesTracker\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\SalesTracker\Events\TrackerEntryChanged;
use App\Modules\SalesTracker\Models\TrackerEntry;
use App\Modules\SalesTracker\Models\TrackerSheet;
use App\Modules\SalesTracker\Support\DuplicateEntryException;
use App\Modules\SalesTracker\Support\EntryService;
use App\Modules\SalesTracker\Support\SheetService;
use App\Modules\SalesTracker\Support\TotalsService;
use App\Modules\SalesTracker\Support\TrackerAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EntryController extends Controller
{
    public function __construct(private readonly SheetService $sheets, private readonly EntryService $entries, private readonly TotalsService $totals) {}

    /** Anyone with a Sales Tracker permission may use the tracker; what they see and change is decided per action. */
    private function user(): User
    {
        $u = auth()->user();
        abort_unless(collect([TrackerAccess::VIEW, TrackerAccess::VIEW_ALL, TrackerAccess::MANAGE, TrackerAccess::TEMPLATES, TrackerAccess::VERIFY])->contains(fn ($p) => TrackerAccess::can($u, $p)), 403, 'You do not have permission for this.');
        return $u;
    }

    private function month(string $month): string
    {
        abort_unless(SheetService::validMonth($month), 422, 'Month must look like 2027-01.');
        return $month;
    }

    private function entry(User $u, int $id): TrackerEntry
    {
        return TrackerEntry::where('company_id', $u->company_id)->findOrFail($id);
    }

    /** Employees change only their own rows, and only until they are verified; managers change anyone's. */
    private function mayChange(User $u, TrackerEntry $e): void
    {
        if (TrackerAccess::can($u, TrackerAccess::MANAGE)) { return; }
        abort_unless((int) $e->user_id === (int) $u->id && $e->verification !== 'verified', 403, 'You can only change your own entries that are not verified yet.');
    }

    /** Rows this person may see → filtered → totals from exactly those rows. */
    private function view(TrackerSheet $sheet, User $u, array $f): array
    {
        $all = TrackerAccess::seesAll($u);
        $rows = $this->entries->withComputed($sheet);
        if (!$all) { $rows = $rows->where('user_id', $u->id); }
        $rows = $this->filter($rows, $f, $all)->values();

        $targets = $this->sheets->targets((int) $sheet->company_id, $sheet->month);
        if (!$all) { $targets = array_intersect_key($targets, [(int) $u->id => true]); }
        elseif (!empty($f['user_id'])) { $targets = array_intersect_key($targets, [(int) $f['user_id'] => true]); }

        return [$rows, $this->totals->for($sheet, $rows, $targets)];
    }

    private function filter(Collection $rows, array $f, bool $all): Collection
    {
        $has = fn (string $k) => isset($f[$k]) && $f[$k] !== '';
        return $rows
            ->when($all && $has('user_id'), fn ($c) => $c->where('user_id', (int) $f['user_id']))
            ->when($has('status'), fn ($c) => $c->where('status', $f['status']))
            ->when($has('verification'), fn ($c) => $c->where('verification', $f['verification']))
            ->when($has('payment_method'), fn ($c) => $c->filter(fn ($r) => ($r['data']['payment_method'] ?? null) === $f['payment_method']))
            ->when($has('payment_type'), fn ($c) => $c->filter(fn ($r) => ($r['data']['payment_type'] ?? null) === $f['payment_type']))
            ->when(!empty($f['duplicates']) && filter_var($f['duplicates'], FILTER_VALIDATE_BOOLEAN), fn ($c) => $c->filter(fn ($r) => $r['duplicate_of'] !== null))
            ->when($has('from'), fn ($c) => $c->filter(fn ($r) => isset($r['data']['date']) && $r['data']['date'] >= $f['from']))
            ->when($has('to'), fn ($c) => $c->filter(fn ($r) => isset($r['data']['date']) && $r['data']['date'] <= $f['to']))
            ->when($has('product'), fn ($c) => $c->filter(fn ($r) => str_contains(mb_strtolower((string) ($r['data']['product'] ?? '')), mb_strtolower($f['product']))))
            ->when($has('q'), fn ($c) => $c->filter(fn ($r) => str_contains(mb_strtolower(($r['data']['name'] ?? '') . ' ' . ($r['data']['mobile'] ?? '')), mb_strtolower($f['q']))));
    }

    /** GET sales-tracker/months/{month}/entries */
    public function index(Request $request, string $month): JsonResponse
    {
        $u = $this->user();
        $sheet = $this->sheets->forMonth((int) $u->company_id, $this->month($month));
        [$rows, $totals] = $this->view($sheet, $u, $request->query());
        $names = DB::table('users')->where('company_id', $u->company_id)->pluck('name', 'id');
        return response()->json(['sheet' => ['id' => $sheet->id, 'month' => $sheet->month, 'columns' => $sheet->columns, 'google_url' => $sheet->google_url],
            'entries' => $rows, 'totals' => $totals, 'staff' => $names]);
    }

    /** One changed row plus fresh totals — the page updates without a reload. */
    private function changed(TrackerSheet $sheet, User $u, int $entryId, int $status = 200): JsonResponse
    {
        [$rows, $totals] = $this->view($sheet, $u, []);
        $row = $this->entries->withComputed($sheet)->firstWhere('id', $entryId);
        return response()->json(['entry' => $row, 'totals' => $totals], $status);
    }

    private function duplicateResponse(DuplicateEntryException $e): JsonResponse
    {
        return response()->json(['message' => $e->getMessage(), 'duplicate' => ['original_id' => $e->original->id, 'staff' => $e->staffName, 'entered_by' => $e->original->user_id]], 422);
    }

    public function store(Request $request, string $month): JsonResponse
    {
        $u = $this->user();
        $d = $request->validate(['data' => ['required', 'array'], 'user_id' => ['nullable', 'integer'], 'status' => ['nullable', 'in:Lead,Converted,Lost'], 'allow_duplicate' => ['nullable', 'boolean']]);
        $manager = TrackerAccess::can($u, TrackerAccess::MANAGE);
        $owner = (int) $u->id;
        if ($manager && !empty($d['user_id'])) {
            abort_unless(DB::table('users')->where('id', $d['user_id'])->where('company_id', $u->company_id)->exists(), 422, 'That staff member is not in this company.');
            $owner = (int) $d['user_id'];
        }
        $sheet = $this->sheets->forMonth((int) $u->company_id, $this->month($month));
        try {
            $e = $this->entries->create($sheet, $owner, $d['data'], 'manual', null, $manager && !empty($d['allow_duplicate']), $d['status'] ?? null, (int) $u->id);
        } catch (DuplicateEntryException $dup) {
            return $this->duplicateResponse($dup);
        }
        return $this->changed($sheet, $u, $e->id, 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $u = $this->user(); $e = $this->entry($u, $id); $this->mayChange($u, $e);
        $d = $request->validate(['data' => ['nullable', 'array'], 'status' => ['nullable', 'in:Lead,Converted,Lost'], 'allow_duplicate' => ['nullable', 'boolean']]);
        $manager = TrackerAccess::can($u, TrackerAccess::MANAGE);
        $before = $e->data;
        try {
            $this->entries->update($e, $d['data'] ?? [], $manager && !empty($d['allow_duplicate']));
        } catch (DuplicateEntryException $dup) {
            return $this->duplicateResponse($dup);
        }
        $fresh = $e->fresh();
        $changes = [];
        // a lead's "Converted in Feb 2027" marker is decided by the lead, not by editing the row (it would count the sale twice)
        if (!empty($d['status']) && !str_starts_with((string) $fresh->status, 'Converted in')) { $changes['status'] = $d['status']; }
        // changing a verified row hands it back for checking — unless a verifier who neither owns nor added it made the change
        $independentVerifier = TrackerAccess::can($u, TrackerAccess::VERIFY) && (int) $fresh->user_id !== (int) $u->id && (int) $fresh->created_by !== (int) $u->id;
        if ($fresh->verification === 'verified' && $fresh->data !== $before && !$independentVerifier) { $changes += ['verification' => 'pending', 'verified_by' => null, 'verified_at' => null, 'verification_note' => null]; }
        if ($fresh->verification === 'rejected' && !$manager) { $changes['verification'] = 'pending'; $changes['verification_note'] = null; }   // an employee fixing a rejected row sends it back for checking
        if ($changes) { $fresh->update($changes); }
        return $this->changed(TrackerSheet::findOrFail($e->sheet_id), $u, $e->id);
    }

    public function destroy(int $id): JsonResponse
    {
        $u = $this->user(); $e = $this->entry($u, $id); $this->mayChange($u, $e);
        $sheet = TrackerSheet::findOrFail($e->sheet_id);
        $this->entries->delete($e);
        [, $totals] = $this->view($sheet, $u, []);
        return response()->json(['deleted' => true, 'totals' => $totals]);
    }

    /** POST sales-tracker/entries/{id}/verify — {decision: verified|rejected, note?}. Nobody verifies their own entry. */
    public function verify(Request $request, int $id): JsonResponse
    {
        $u = auth()->user(); TrackerAccess::require($u, TrackerAccess::VERIFY);
        $d = $request->validate(['decision' => ['required', 'in:verified,rejected'], 'note' => ['nullable', 'string', 'max:255']]);
        $e = $this->entry($u, $id);
        abort_if((int) $e->user_id === (int) $u->id || (int) $e->created_by === (int) $u->id, 403, 'You can not verify an entry that is yours or that you added — ask someone else in HR or admin.');
        $e->update(['verification' => $d['decision'], 'verified_by' => $u->id, 'verified_at' => now(), 'verification_note' => $d['note'] ?? null]);
        event(new TrackerEntryChanged($e, 'verified'));
        return $this->changed(TrackerSheet::findOrFail($e->sheet_id), $u, $e->id);
    }

    /** POST sales-tracker/entries/{id}/not-duplicate — HR/admin decides a flagged row is a genuine separate sale. */
    public function notDuplicate(int $id): JsonResponse
    {
        $u = auth()->user();
        abort_unless(TrackerAccess::can($u, TrackerAccess::MANAGE) || TrackerAccess::can($u, TrackerAccess::VERIFY), 403, 'You do not have permission for this.');
        $e = $this->entry($u, $id);
        $e->update(['duplicate_of' => null]);
        event(new TrackerEntryChanged($e, 'updated'));
        return $this->changed(TrackerSheet::findOrFail($e->sheet_id), $u, $e->id);
    }
}
