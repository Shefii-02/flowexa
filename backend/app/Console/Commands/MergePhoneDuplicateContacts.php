<?php

namespace App\Console\Commands;

use App\Models\Contact;
use App\Models\Lead;
use App\Modules\Contact\Services\ContactMergeService;
use App\Support\Phone;
use Illuminate\Console\Command;

/**
 * One customer saved under several spellings of the same number (9876543210 / 09876543210 / +919876543210 / 919876543210) becomes one
 * contact. The survivor is the row already stored in the canonical form (91…), else the one holding the most leads, else the oldest.
 * Leads, chats, deals … move across through ContactMergeService; the other spellings stay as aliases so old identifiers still resolve.
 * Afterwards every remaining contact is renamed to the canonical form. Run with --dry-run first.
 */
class MergePhoneDuplicateContacts extends Command
{
    protected $signature = 'contacts:merge-phone-duplicates {--company= : only this company id} {--dry-run : show what would happen, change nothing} {--no-rename : merge only, keep each remaining number as stored}';
    protected $description = 'Merge contacts saved under different spellings of the same phone number (91 / +91 / 10-digit) and store numbers as 91XXXXXXXXXX';

    public function handle(ContactMergeService $merger): int
    {
        $dry = (bool) $this->option('dry-run');
        $merged = $renamed = $skipped = 0;

        Contact::query()->when($this->option('company'), fn ($q, $c) => $q->where('company_id', (int) $c))
            ->select('id', 'company_id', 'phone', 'wa_id')->orderBy('id')
            ->chunkById(2000, function ($rows) use (&$groups) {
                foreach ($rows as $c) {
                    if (!$this->isDialable($c->phone)) { continue; }
                    $groups[$c->company_id][Phone::normalize($c->phone)][] = $c->id;
                }
            });

        foreach (($groups ?? []) as $companyId => $byPhone) {
            foreach ($byPhone as $canon => $ids) {
                $canon = (string) $canon;   // a numeric array key comes back as an int
                $contacts = Contact::where('company_id', $companyId)->whereIn('id', $ids)->get();
                if ($contacts->count() > 1) {
                    $leadCount = Lead::whereIn('contact_id', $ids)->selectRaw('contact_id, count(*) n')->groupBy('contact_id')->pluck('n', 'contact_id');
                    $keep = $contacts->sortBy(fn (Contact $c) => sprintf('%d-%09d-%09d', $c->phone === $canon ? 0 : 1, 999999999 - (int) ($leadCount[$c->id] ?? 0), $c->id))->first();
                    foreach ($contacts->where('id', '!=', $keep->id) as $dup) {
                        $this->line(($dry ? '[dry-run] ' : '') . "company {$companyId}: {$dup->phone} (#{$dup->id}, " . ($leadCount[$dup->id] ?? 0) . " leads) → {$keep->phone} (#{$keep->id}, " . ($leadCount[$keep->id] ?? 0) . ' leads)');
                        if (!$dry) {
                            try { $merger->merge($dup, $keep, (int) $companyId); } catch (\Throwable $e) { $this->warn("  skipped #{$dup->id}: " . $e->getMessage()); $skipped++; continue; }
                        }
                        $merged++;
                    }
                    $contacts = collect([$keep]);
                }
                if ($this->option('no-rename')) { continue; }
                $c = $contacts->first();
                if ($c && $c->phone !== $canon) {
                    // a deleted row still holds the unique (company, phone) slot — then keep the old spelling (it resolves anyway)
                    if (Contact::withTrashed()->where('company_id', $companyId)->where('phone', $canon)->where('id', '!=', $c->id)->exists()) { $skipped++; continue; }
                    if (!$dry) {
                        $c->forceFill(['phone' => $canon])->saveQuietly();
                    }
                    $renamed++;
                }
            }
        }

        $this->info(($dry ? 'Would merge ' : 'Merged ') . "{$merged} duplicate contact(s), " . ($dry ? 'rename ' : 'renamed ') . "{$renamed} number(s) to 91…, {$skipped} skipped.");
        if (!$dry && $merged) { $this->comment('Now run: php artisan leads:merge-duplicates   (joins the repeated open leads these merges brought together)'); }
        return self::SUCCESS;
    }

    /** A real phone number (not a WhatsApp privacy id / group / junk). */
    private function isDialable(?string $phone): bool
    {
        if ($phone === null || str_contains($phone, '@')) { return false; }
        $d = preg_replace('/\D+/', '', $phone);
        return strlen($d) >= 10 && strlen($d) <= 13;
    }
}
