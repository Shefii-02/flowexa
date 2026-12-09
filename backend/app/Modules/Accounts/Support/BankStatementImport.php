<?php

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Models\AccBankLine;
use App\Modules\Accounts\Models\AccEntry;
use App\Modules\Accounts\Models\AccLedger;
use Carbon\Carbon;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Reads a bank statement CSV into acc_bank_lines and suggests which book entry each line belongs to (same amount, nearby date, preferring a
 * matching reference). Nothing is reconciled until the user accepts a suggestion or matches a line by hand.
 */
class BankStatementImport
{
    private const ALIASES = [
        'date'        => ['date', 'txn date', 'transaction date', 'value date', 'posting date', 'tran date', 'trans date'],
        'description' => ['description', 'narration', 'particulars', 'details', 'transaction remarks', 'remarks', 'transaction details'],
        'reference'   => ['reference', 'ref no', 'ref', 'chq no', 'cheque no', 'cheque number', 'chq./ref.no.', 'utr', 'reference no', 'transaction id', 'ref no./cheque no.'],
        'debit'       => ['debit', 'withdrawal', 'withdrawals', 'withdrawal amt', 'withdrawal amount', 'dr', 'debit amount', 'paid out'],
        'credit'      => ['credit', 'deposit', 'deposits', 'deposit amt', 'deposit amount', 'cr', 'credit amount', 'paid in'],
        'amount'      => ['amount', 'transaction amount', 'txn amount'],
        'type'        => ['dr/cr', 'cr/dr', 'type', 'txn type', 'transaction type'],
        'balance'     => ['balance', 'closing balance', 'running balance', 'available balance'],
    ];

    /** @return array{batch:string, imported:int, duplicates:int, suggested:int, unmatched:int} */
    public function import(int $cid, AccLedger $ledger, string $path, ?array $map = null): array
    {
        $rows = $this->readCsv($path);
        [$hi, $cols] = $this->detectColumns($rows, $map);
        $batch = (string) Str::uuid();
        $imported = 0; $dupes = 0;
        foreach (array_slice($rows, $hi + 1) as $r) {
            $date = $this->date($r[$cols['date']] ?? null);
            if (! $date) { continue; }   // blank / total / footer rows
            [$debit, $credit] = $this->amounts($r, $cols);
            if ($debit <= 0 && $credit <= 0) { continue; }
            $ref = isset($cols['reference']) ? trim((string) ($r[$cols['reference']] ?? '')) : '';
            $desc = isset($cols['description']) ? trim((string) ($r[$cols['description']] ?? '')) : '';
            $same = AccBankLine::where('company_id', $cid)->where('ledger_id', $ledger->id)->where('line_date', $date)->where('debit', $debit)->where('credit', $credit)
                ->where('reference', $ref ?: null)->where('description', mb_substr($desc, 0, 500) ?: null)->exists();
            if ($same) { $dupes++; continue; }   // importing the same statement twice does not double the lines
            AccBankLine::create(['company_id' => $cid, 'ledger_id' => $ledger->id, 'batch' => $batch, 'line_date' => $date, 'description' => mb_substr($desc, 0, 500) ?: null,
                'reference' => mb_substr($ref, 0, 120) ?: null, 'debit' => $debit, 'credit' => $credit,
                'balance' => isset($cols['balance']) ? $this->number($r[$cols['balance']] ?? null, true) : null]);
            $imported++;
        }
        if ($imported === 0 && $dupes === 0) {
            throw ValidationException::withMessages(['file' => 'No statement lines were found. The file needs a header row with date and debit/credit (or amount) columns.']);
        }
        $s = $this->suggest($cid, $ledger->id, $batch);
        return ['batch' => $batch, 'imported' => $imported, 'duplicates' => $dupes, 'suggested' => $s, 'unmatched' => $imported - $s];
    }

    /** Suggest matches for the unmatched lines of a batch (or of the whole ledger when $batch is null). Returns how many got a suggestion. */
    public function suggest(int $cid, int $ledgerId, ?string $batch = null): int
    {
        $taken = AccBankLine::where('company_id', $cid)->where('ledger_id', $ledgerId)->whereIn('status', ['suggested', 'matched'])->whereNotNull('entry_id')->pluck('entry_id')->all();
        $entries = AccEntry::where('acc_entries.company_id', $cid)->where('ledger_id', $ledgerId)->whereNull('reconciled_on')
            ->whereNotIn('acc_entries.id', $taken)
            ->whereHas('voucher', fn ($q) => $q->where('is_cancelled', false))->with('voucher:id,number,reference_no')->get();
        $used = [];
        $n = 0;
        $lines = AccBankLine::where('company_id', $cid)->where('ledger_id', $ledgerId)->where('status', 'unmatched')->when($batch, fn ($q) => $q->where('batch', $batch))->orderBy('line_date')->orderBy('id')->get();
        foreach ($lines as $line) {
            $out = $line->debit > 0;   // money out of the bank = a credit in the books
            $amt = $out ? $line->debit : $line->credit;
            $best = null; $bestScore = null;
            foreach ($entries as $e) {
                if (isset($used[$e->id])) { continue; }
                if (abs(($out ? $e->credit : $e->debit) - $amt) > 0.005) { continue; }
                $days = abs($e->date->diffInDays($line->line_date));
                if ($days > 7) { continue; }
                $hay = mb_strtolower($line->reference . ' ' . $line->description);
                $refHit = collect([$e->voucher?->reference_no, $e->voucher?->number])->filter()->contains(fn ($x) => str_contains($hay, mb_strtolower((string) $x)));
                $score = $days - ($refHit ? 100 : 0);   // a reference match beats any date proximity
                if ($bestScore === null || $score < $bestScore) { $best = $e; $bestScore = $score; }
            }
            if ($best) { $used[$best->id] = true; $line->update(['status' => 'suggested', 'entry_id' => $best->id]); $n++; }
        }
        return $n;
    }

    // ── CSV reading ───────────────────────────────────────────────────────────
    /** @return array<int, array<int, string>> */
    private function readCsv(string $path): array
    {
        $raw = (string) file_get_contents($path);
        if (str_starts_with($raw, "\xEF\xBB\xBF")) { $raw = substr($raw, 3); }
        if (! mb_check_encoding($raw, 'UTF-8')) { $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252'); }
        $first = strtok($raw, "\n") ?: '';
        $delim = collect([',', ';', "\t", '|'])->sortByDesc(fn ($d) => substr_count($first, $d))->first();
        $fh = fopen('php://temp', 'r+'); fwrite($fh, $raw); rewind($fh);
        $rows = [];
        while (($r = fgetcsv($fh, 0, $delim)) !== false) {
            if ($r === [null] || count(array_filter($r, fn ($c) => trim((string) $c) !== '')) === 0) { continue; }
            $rows[] = array_map(fn ($c) => trim((string) $c), $r);
            if (count($rows) > 20000) { throw ValidationException::withMessages(['file' => 'That statement is too long (over 20,000 lines) — import it in parts.']); }
        }
        fclose($fh);
        return $rows;
    }

    /** @return array{0:int, 1:array<string,int>} header row index and column positions */
    private function detectColumns(array $rows, ?array $map): array
    {
        foreach (array_slice($rows, 0, 30, true) as $i => $r) {   // statements often start with account details — find the header row
            $found = [];
            foreach ($r as $ci => $cell) {
                $c = mb_strtolower(trim($cell));
                foreach (self::ALIASES as $field => $names) {
                    if (! isset($found[$field]) && in_array($c, $names, true)) { $found[$field] = $ci; }
                }
            }
            $hasMoney = isset($found['amount']) || isset($found['debit']) || isset($found['credit']);
            if (isset($found['date']) && $hasMoney) {
                foreach ((array) $map as $field => $idx) { if (is_numeric($idx) && isset(self::ALIASES[$field])) { $found[$field] = (int) $idx; } }
                return [$i, $found];
            }
        }
        throw ValidationException::withMessages(['file' => 'Could not find the header row. The file needs columns named like Date, Narration, Debit / Withdrawal, Credit / Deposit (or Amount).']);
    }

    private function date(?string $v): ?string
    {
        $v = trim((string) $v);
        if ($v === '') { return null; }
        foreach (['d/m/Y', 'd-m-Y', 'd/m/y', 'd-m-y', 'Y-m-d', 'd-M-Y', 'd M Y', 'd-M-y', 'd.m.Y', 'm/d/Y'] as $f) {
            try {
                $d = Carbon::createFromFormat('!' . $f, $v);
                if ($d && $d->format($f) === $v && $d->year >= 2000 && $d->year <= 2100) { return $d->toDateString(); }
            } catch (\Throwable) {}
        }
        return null;
    }

    private function number(?string $v, bool $signed = false): float
    {
        $v = trim((string) $v);
        if ($v === '') { return 0.0; }
        $neg = str_starts_with($v, '(') || str_starts_with($v, '-') || preg_match('/\bdr\b/i', $v);
        $n = (float) str_replace(',', '', preg_replace('/[^0-9.,]/', '', $v));
        return $signed && $neg ? -$n : $n;
    }

    /** @return array{0: float, 1: float} [money out, money in] */
    private function amounts(array $r, array $cols): array
    {
        if (isset($cols['debit']) || isset($cols['credit'])) {
            return [abs($this->number($r[$cols['debit'] ?? -1] ?? null)), abs($this->number($r[$cols['credit'] ?? -1] ?? null))];
        }
        $raw = (string) ($r[$cols['amount']] ?? '');
        $n = $this->number($raw, true);
        $type = mb_strtolower((string) ($r[$cols['type'] ?? -1] ?? ''));
        $isDebit = $n < 0 || str_starts_with($type, 'd') || preg_match('/\bdr\b/i', $raw);
        return $isDebit ? [abs($n), 0.0] : [0.0, abs($n)];
    }
}
