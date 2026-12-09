<?php

namespace App\Modules\Staff\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Role;
use App\Models\User;
use App\Modules\Staff\DTOs\CreateStaffDTO;
use App\Modules\Staff\Services\StaffService;
use App\Rules\PhoneNumber;
use App\Support\PlanLimits;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Bulk staff import from a CSV file. Columns: name, email, role, phone, department, max_leads, password (all but name / email / role optional).
 * "Check" (dry_run) validates every row and creates nothing; the real run creates the valid rows and reports each row's outcome.
 * A row without a password is invited by email to set its own (or, when email is not set up, gets an invitation link returned once).
 */
class StaffImportController extends Controller
{
    private const MAX_ROWS = 500;
    private const HEADERS = ['name', 'email', 'role', 'phone', 'department', 'max_leads', 'password'];
    private const ALIASES = ['full_name' => 'name', 'staff_name' => 'name', 'e-mail' => 'email', 'mail' => 'email', 'role_name' => 'role', 'mobile' => 'phone',
        'phone_number' => 'phone', 'dept' => 'department', 'lead_limit' => 'max_leads', 'max_lead' => 'max_leads', 'pass' => 'password'];

    public function __construct(private readonly StaffService $staff) {}

    /** Roles a company admin may assign (the company's own + global ones, never superadmin / owner). */
    private function assignableRoles(int $companyId)
    {
        return Role::where(fn ($q) => $q->where('company_id', $companyId)->orWhereNull('company_id'))
            ->whereNotIn('name', ['superadmin', 'owner'])->where(fn ($q) => $q->whereNull('is_active')->orWhere('is_active', true))->get();
    }

    /** GET /staff/import/sample — a ready-to-fill file (header + two example rows using this company's real role names). */
    public function sample(): StreamedResponse
    {
        $roles = $this->assignableRoles((int) auth()->user()->company_id);
        $role = fn (int $i) => $roles->values()->get($i)?->label ?? $roles->values()->get($i)?->name ?? 'Counsellor';
        $rows = [
            self::HEADERS,
            ['Asha Nair', 'asha@example.com', $role(0), '919876543210', 'Sales', '50', ''],
            ['Ravi Kumar', 'ravi@example.com', $role(1), '919812345678', 'Support', '30', 'Welcome@123'],
        ];
        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            foreach ($rows as $r) { fputcsv($out, $r); }
            fclose($out);
        }, 'staff-import-sample.csv', ['Content-Type' => 'text/csv']);
    }

    /** POST /staff/import  (file, dry_run?) */
    public function import(Request $request): JsonResponse
    {
        $request->validate(['file' => ['required', 'file', 'mimes:csv,txt', 'max:2048'], 'dry_run' => ['nullable', 'boolean']]);
        $dry = $request->boolean('dry_run');
        $companyId = (int) auth()->user()->company_id;

        $parsed = $this->parse($request->file('file')->getRealPath());
        if ($parsed['error']) { return response()->json(['message' => $parsed['error']], 422); }
        $rows = $parsed['rows'];

        $roles = $this->assignableRoles($companyId);
        $roleBy = [];
        foreach ($roles as $r) { foreach ([$r->name, $r->label] as $k) { if ($k) { $roleBy[mb_strtolower(trim($k))] = $r; } } }

        $emails = collect($rows)->pluck('email')->filter()->map(fn ($e) => mb_strtolower(trim($e)))->all();
        $taken = User::whereIn('email', $emails)->pluck('email')->map(fn ($e) => mb_strtolower($e))->flip();

        $ctx = PlanLimits::context(auth()->user());
        $room = $ctx ? PlanLimits::remaining($companyId, $ctx[1], 'users') : null;   // null = unlimited

        $seen = [];
        $out = [];
        $created = 0;
        foreach ($rows as $i => $r) {
            $errors = [];
            $v = Validator::make($r, [
                'name' => ['required', 'string', 'max:100'], 'email' => ['required', 'email', 'max:150'], 'role' => ['required', 'string'],
                'phone' => ['nullable', 'string', 'max:20', new PhoneNumber], 'department' => ['nullable', 'string', 'max:100'],
                'max_leads' => ['nullable', 'integer', 'min:0'], 'password' => ['nullable', 'string', 'min:8'],
            ]);
            if ($v->fails()) { $errors = array_merge($errors, $v->errors()->all()); }

            $email = mb_strtolower(trim((string) ($r['email'] ?? '')));
            $role = $roleBy[mb_strtolower(trim((string) ($r['role'] ?? '')))] ?? null;
            if ($email !== '' && isset($taken[$email])) { $errors[] = 'A user with this email already exists.'; }
            if ($email !== '' && isset($seen[$email])) { $errors[] = "Duplicate of row {$seen[$email]} in this file."; }
            if (($r['role'] ?? '') !== '' && !$role) { $errors[] = "Unknown role \"{$r['role']}\"."; }
            if ($email !== '') { $seen[$email] ??= $i + 2; }   // +2: header is row 1

            $line = ['row' => $i + 2, 'name' => $r['name'] ?? '', 'email' => $r['email'] ?? '', 'role' => $role?->label ?? ($r['role'] ?? ''), 'status' => 'ok', 'errors' => []];
            if (!$errors && $room !== null && $room <= 0) { $errors[] = 'Your plan\'s staff limit is reached.'; }
            if ($errors) { $line['status'] = 'error'; $line['errors'] = array_values(array_unique($errors)); $out[] = $line; continue; }

            if (!$dry) {
                $invite = config('features.staff_invite') && empty($r['password']);   // no password in the file: the person is invited to set their own
                $password = !empty($r['password']) ? $r['password'] : Str::password($invite ? 32 : 10, true, true, false);
                $user = $this->staff->create($companyId, new CreateStaffDTO(
                    name: trim($r['name']), email: trim($r['email']), password: $password, roleId: (int) $role->id,
                    phone: $r['phone'] !== '' ? preg_replace('/\s+/', '', $r['phone']) : null, department: $r['department'] !== '' ? $r['department'] : null,
                    maxLeads: $r['max_leads'] !== '' ? (int) $r['max_leads'] : 50,
                ));
                $line['status'] = 'created';
                if (empty($r['password']) && !$invite) { $line['temp_password'] = $password; }   // invitations are hidden: hand the generated password out
                if ($invite) {
                    $res = \App\Modules\Staff\Support\StaffInvite::send($user, auth()->user()->name);
                    $line['invited'] = true; $line['invite_sent'] = $res['sent'];
                    if (!$res['sent']) { $line['invite_link'] = $res['link']; }   // email is not set up: the link is shown once so it can be passed on
                }
                $created++;
            }
            if ($room !== null) { $room--; }
            $out[] = $line;
        }

        $ok = collect($out)->whereIn('status', ['ok', 'created'])->count();
        $bad = collect($out)->where('status', 'error')->count();
        return response()->json([
            'dry_run' => $dry, 'rows' => $out, 'total' => count($out), 'valid' => $ok, 'invalid' => $bad, 'created' => $created,
            'message' => $dry ? "{$ok} of " . count($out) . ' row(s) are ready to import' . ($bad ? ", {$bad} need fixing." : '.')
                : "{$created} staff member(s) created" . ($bad ? ", {$bad} row(s) skipped." : '.'),
        ]);
    }

    /** @return array{error: ?string, rows: array<int, array<string,string>>} */
    private function parse(string $path): array
    {
        $h = fopen($path, 'r');
        $head = fgetcsv($h);
        if (!$head) { fclose($h); return ['error' => 'The file is empty.', 'rows' => []]; }
        $head[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $head[0]);   // Excel's byte-order mark
        $cols = array_map(function ($c) {
            $k = str_replace([' ', '-'], '_', mb_strtolower(trim((string) $c)));
            return self::ALIASES[$k] ?? $k;
        }, $head);
        foreach (['name', 'email', 'role'] as $need) {
            if (!in_array($need, $cols, true)) { fclose($h); return ['error' => "The file needs a \"{$need}\" column. Download the sample file to see the format.", 'rows' => []]; }
        }
        $rows = [];
        while (($line = fgetcsv($h)) !== false) {
            if (count(array_filter($line, fn ($v) => trim((string) $v) !== '')) === 0) { continue; }   // blank line
            $row = array_fill_keys(self::HEADERS, '');
            foreach ($cols as $i => $c) { if (in_array($c, self::HEADERS, true)) { $row[$c] = trim((string) ($line[$i] ?? '')); } }
            $rows[] = $row;
            if (count($rows) > self::MAX_ROWS) { fclose($h); return ['error' => 'A file can hold at most ' . self::MAX_ROWS . ' staff — split it into smaller files.', 'rows' => []]; }
        }
        fclose($h);
        if (!$rows) { return ['error' => 'The file has a header but no staff rows.', 'rows' => []]; }
        return ['error' => null, 'rows' => $rows];
    }
}
