<?php

namespace App\Modules\Settings\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\DataSections;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Settings → Data cleanup — for the company owner / company admin only:
 *   GET  sections          what can be cleared, with how many rows each holds
 *   POST export            download a backup (JSON) of the chosen sections
 *   POST clear             delete the chosen sections' data — needs the admin's password and the word DELETE
 *   POST import/validate   check a backup file without changing anything
 *   POST import            restore a backup (all-or-nothing, checked first)
 * Everything is limited to the signed-in user's own company.
 */
class DataManagementController extends Controller
{
    private const FORMAT = 'teamzo-data-export';
    private const VERSION = 1;
    private const MAX_FILE_KB = 51200;      // 50 MB
    private const MAX_ROWS = 300000;

    private function cid(): int { return (int) auth()->user()->company_id; }

    private function guard(): void
    {
        $u = auth()->user()->loadMissing('role');
        abort_unless($u->company_id && ($u->isOwner() || in_array('company_admin', $u->accessSectionKeys(), true)), 403, 'Only the company owner or a company admin can manage data.');
    }

    /** Re-checks the signed-in person's password (5 wrong tries lock it for 15 minutes). */
    private function passwordOk(Request $request): void
    {
        $key = 'data-mgmt-pw:' . auth()->id();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            abort(429, 'Too many wrong passwords. Try again in ' . ceil(RateLimiter::availableIn($key) / 60) . ' minute(s).');
        }
        if (! Hash::check((string) $request->input('password', ''), (string) auth()->user()->password)) {
            RateLimiter::hit($key, 900);
            abort(422, 'That password is not correct.');
        }
        RateLimiter::clear($key);
    }

    /** @return string[] valid, de-duplicated section keys in clearing order */
    private function sections(Request $request): array
    {
        $given = (array) $request->input('sections', []);
        $keys = array_values(array_filter(DataSections::keys(), fn ($k) => in_array($k, $given, true)));
        abort_if(! $keys, 422, 'Choose at least one section.');

        return $keys;
    }

    private function log(string $action, array $sections, array $counts, Request $request): void
    {
        DB::table('company_data_actions')->insert(['company_id' => $this->cid(), 'user_id' => auth()->id(), 'action' => $action, 'sections' => json_encode($sections),
            'counts' => json_encode($counts), 'ip' => $request->ip(), 'created_at' => now(), 'updated_at' => now()]);
    }

    public function index(): JsonResponse
    {
        $this->guard();
        $cid = $this->cid();
        $sections = [];
        foreach (DataSections::REGISTRY as $key => $def) {
            $c = DataSections::counts([$key], $cid);
            $sections[] = ['key' => $key, 'label' => $def['label'], 'icon' => $def['icon'], 'desc' => $def['desc'], 'rows' => array_sum($c), 'tables' => $c];
        }
        $history = DB::table('company_data_actions as a')->leftJoin('users as u', 'u.id', '=', 'a.user_id')->where('a.company_id', $cid)->orderByDesc('a.id')->limit(15)
            ->get(['a.id', 'a.action', 'a.sections', 'a.counts', 'a.created_at', 'u.name as by'])
            ->map(fn ($h) => ['id' => $h->id, 'action' => $h->action, 'sections' => json_decode((string) $h->sections, true) ?: [], 'rows' => array_sum(json_decode((string) $h->counts, true) ?: []), 'by' => $h->by, 'at' => $h->created_at]);

        return response()->json(['sections' => $sections, 'history' => $history]);
    }

    /** POST export { sections: [], password } → a JSON file download */
    public function export(Request $request): StreamedResponse
    {
        $this->guard();
        $this->passwordOk($request);
        $sections = $this->sections($request);
        $cid = $this->cid();
        $this->log('export', $sections, DataSections::counts($sections, $cid), $request);
        $name = 'teamzo-backup-' . now()->format('Ymd-His') . '.json';

        return response()->streamDownload(function () use ($sections, $cid) {
            echo '{"format":"' . self::FORMAT . '","version":' . self::VERSION . ',"company_id":' . $cid . ',"exported_at":' . json_encode(now()->toIso8601String()) . ',"sections":' . json_encode($sections) . ',"tables":{';
            $firstTable = true;
            foreach ($sections as $s) {
                foreach (array_reverse(DataSections::tables($s)) as $t) {   // parents first, the order an import wants
                    echo ($firstTable ? '' : ',') . json_encode(DataSections::name($t)) . ':[';
                    $firstTable = false; $first = true;
                    DataSections::query($t, $cid)->orderBy('id')->chunkById(1000, function ($rows) use (&$first) {
                        foreach ($rows as $row) { echo ($first ? '' : ',') . json_encode($row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); $first = false; }
                    });
                    echo ']';
                }
            }
            echo '}}';
        }, $name, ['Content-Type' => 'application/json']);
    }

    /** POST clear { sections: [], password, confirm: "DELETE" } */
    public function clear(Request $request): JsonResponse
    {
        $this->guard();
        $request->validate(['confirm' => ['required', 'in:DELETE']], ['confirm.in' => 'Type DELETE to confirm.']);
        $this->passwordOk($request);
        $sections = $this->sections($request);
        $cid = $this->cid();

        $counts = [];
        try {
            DB::transaction(function () use ($sections, $cid, &$counts) {
                foreach ($sections as $s) {
                    foreach (DataSections::tables($s) as $t) {   // children first
                        $counts[DataSections::name($t)] = DataSections::query($t, $cid)->delete();
                    }
                }
            });
        } catch (\Illuminate\Database\QueryException $e) {
            // something outside the chosen sections still points at this data — nothing was deleted
            if (str_contains($e->getMessage(), '1451') || stripos($e->getMessage(), 'foreign key') !== false) {
                preg_match('/`(\w+)`\.`(\w+)`, CONSTRAINT/', $e->getMessage(), $m);
                abort(422, 'Nothing was deleted: other data still depends on this' . (isset($m[2]) ? " (“{$m[2]}”)" : '') . '. Clear the related sections too (for Contacts: Leads, Chats, Campaigns, Deals and Tasks) and try again.');
            }
            throw $e;
        }
        $this->log('clear', $sections, $counts, $request);

        return response()->json(['message' => number_format(array_sum($counts)) . ' row(s) cleared from ' . count($sections) . ' section(s).', 'counts' => $counts]);
    }

    /** Reads and checks an uploaded backup. @return array{data:array, report:array} */
    private function readBackup(Request $request): array
    {
        $request->validate(['file' => ['required', 'file', 'max:' . self::MAX_FILE_KB]]);
        $cid = $this->cid();
        $errors = []; $warnings = []; $report = [];
        $data = json_decode((string) file_get_contents($request->file('file')->getRealPath()), true);

        if (! is_array($data) || ($data['format'] ?? null) !== self::FORMAT) { return ['data' => [], 'report' => ['valid' => false, 'errors' => ['This is not a Teamzo backup file.'], 'warnings' => [], 'tables' => []]]; }
        if ((int) ($data['version'] ?? 0) !== self::VERSION) { $errors[] = 'This backup is from an unsupported version.'; }
        if ((int) ($data['company_id'] ?? 0) !== $cid) { $errors[] = 'This backup belongs to a different company and cannot be imported here.'; }
        $sections = array_values(array_filter((array) ($data['sections'] ?? []), fn ($s) => isset(DataSections::REGISTRY[$s])));
        $tables = (array) ($data['tables'] ?? []);

        $allowed = [];
        foreach ($sections as $s) { foreach (DataSections::tables($s) as $t) { $allowed[DataSections::name($t)] = $t; } }
        $total = 0;
        foreach ($tables as $name => $rows) {
            if (! isset($allowed[$name])) { $errors[] = "Table “{$name}” is not part of the backed-up sections."; continue; }
            if (! is_array($rows)) { $errors[] = "Table “{$name}” is malformed."; continue; }
            $total += count($rows);
        }
        if ($total > self::MAX_ROWS) { $errors[] = 'The file holds too many rows (' . number_format($total) . ', maximum ' . number_format(self::MAX_ROWS) . ').'; }

        // ids that will exist after the import, per table — rows may point at them (contact_id, lead_id, campaign_id)
        $ids = [];
        foreach (['contacts', 'leads', 'campaigns'] as $p) {
            $ids[$p] = array_flip(array_map('intval', array_column((array) ($tables[$p] ?? []), 'id')));
        }
        $inDb = fn (string $p, array $want) => $want ? DB::table($p)->where('company_id', $cid)->whereIn('id', $want)->pluck('id')->flip()->all() : [];
        $refs = ['contact_id' => 'contacts', 'lead_id' => 'leads', 'campaign_id' => 'campaigns'];

        foreach (DataSections::importOrder($sections) as $t) {
            $name = DataSections::name($t);
            if (! array_key_exists($name, $tables) || ! is_array($tables[$name])) { continue; }
            $rows = $tables[$name]; $cols = array_flip(Schema::getColumnListing($name));
            $bad = 0; $existing = 0; $sample = [];
            $pkIds = array_filter(array_map(fn ($r) => is_array($r) ? (int) ($r['id'] ?? 0) : 0, $rows));
            $have = $pkIds ? DB::table($name)->whereIn('id', $pkIds)->pluck('id')->flip()->all() : [];
            // references to rows that are not in the file: they must already exist in this company
            $need = [];
            foreach ($refs as $col => $parent) {
                if (! isset($cols[$col]) || $name === $parent) { continue; }
                $want = array_values(array_unique(array_filter(array_map(fn ($r) => is_array($r) && ($r[$col] ?? null) ? (int) $r[$col] : 0, $rows))));
                $missingFromFile = array_values(array_filter($want, fn ($i) => ! isset($ids[$parent][$i])));
                $need[$col] = $inDb($parent, $missingFromFile);
            }
            foreach ($rows as $i => $r) {
                $problem = null;
                if (! is_array($r) || ! isset($r['id'])) { $problem = 'row without an id'; }
                elseif (array_diff_key($r, $cols)) { $problem = 'unknown column “' . array_key_first(array_diff_key($r, $cols)) . '”'; }
                elseif (isset($cols['company_id']) && (int) ($r['company_id'] ?? 0) !== $cid) { $problem = 'belongs to another company'; }
                else {
                    foreach ($r as $v) { if (! is_scalar($v) && $v !== null && ! is_array($v)) { $problem = 'invalid value'; break; } }
                    foreach ($refs as $col => $parent) {
                        if ($problem || ! isset($r[$col]) || ! $r[$col] || ! isset($need[$col])) { continue; }
                        $rid = (int) $r[$col];
                        if (! isset($ids[$parent][$rid]) && ! isset($need[$col][$rid])) { $problem = "{$col} {$rid} does not exist"; }
                    }
                    if (isset($have[(int) $r['id']])) { $existing++; }
                }
                if ($problem) { $bad++; if (count($sample) < 5) { $sample[] = 'row ' . ($i + 1) . ': ' . $problem; } }
            }
            $report[] = ['table' => $name, 'section' => DataSections::sectionOf($name), 'rows' => count($rows), 'new' => count($rows) - $existing - $bad, 'existing' => $existing, 'invalid' => $bad];
            foreach ($sample as $s) { $errors[] = "{$name} — {$s}"; }
            if ($bad > count($sample)) { $errors[] = "{$name} — and " . ($bad - count($sample)) . ' more invalid row(s).'; }
            if ($existing) { $warnings[] = "{$name}: {$existing} row(s) already exist and will be left as they are."; }
        }

        return ['data' => ['sections' => $sections, 'tables' => $tables], 'report' => ['valid' => ! $errors, 'errors' => $errors, 'warnings' => $warnings, 'tables' => $report, 'sections' => $sections, 'exported_at' => $data['exported_at'] ?? null]];
    }

    /** POST import/validate (file) — checks only, nothing is written */
    public function validateImport(Request $request): JsonResponse
    {
        $this->guard();

        return response()->json($this->readBackup($request)['report']);
    }

    /** POST import (file, password) — restores the backup; if anything is wrong nothing is written */
    public function import(Request $request): JsonResponse
    {
        $this->guard();
        $this->passwordOk($request);
        ['data' => $data, 'report' => $report] = $this->readBackup($request);
        abort_if(! $report['valid'], 422, 'The file did not pass the checks: ' . ($report['errors'][0] ?? 'invalid') . ' Nothing was imported.');

        $counts = [];
        try {
            DB::transaction(function () use ($data, &$counts) {
                foreach (DataSections::importOrder($data['sections']) as $t) {
                    $name = DataSections::name($t); $n = 0;
                    foreach (array_chunk((array) ($data['tables'][$name] ?? []), 500) as $chunk) {
                        $chunk = array_map(fn ($r) => array_map(fn ($v) => is_array($v) ? json_encode($v) : $v, $r), $chunk);
                        // identical column set per insert: fill any column a row leaves out with null
                        $cols = array_unique(array_merge(...array_map('array_keys', $chunk)));
                        $chunk = array_map(fn ($r) => array_merge(array_fill_keys($cols, null), $r), $chunk);
                        $n += DB::table($name)->insertOrIgnore($chunk);
                    }
                    $counts[$name] = $n;
                }
            });
        } catch (\Illuminate\Database\QueryException $e) {
            abort(422, 'The import was stopped and nothing was changed: ' . \Illuminate\Support\Str::limit($e->getMessage(), 200));
        }
        $this->log('import', $data['sections'], $counts, $request);

        return response()->json(['message' => number_format(array_sum($counts)) . ' row(s) restored.', 'counts' => $counts]);
    }
}
