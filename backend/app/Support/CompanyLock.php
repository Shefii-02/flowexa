<?php

namespace App\Support;

use App\Models\Company;
use Illuminate\Support\Facades\Cache;

/**
 * One answer to "is this company switched off?" for everything that runs WITHOUT a logged-in person — lead capture (APIs, widgets, forms, webhooks), AI replies, automations,
 * flows, campaigns and the scheduled jobs. Logged-in screens are already stopped by the company.active middleware; this covers the rest, so an expired plan really means
 * nothing runs for that company, not just that its people can't open the app. Data is never touched — it all resumes the moment the company is renewed.
 *
 * Locked = suspended, cancelled, expired, or a paid plan / trial that ended more than billing.grace_days ago (the same rule the middleware uses).
 */
final class CompanyLock
{
    /** @var array<int, array{0: ?string, 1: int}> company id → [reason, checked-at] — short memo so a webhook burst or a scheduler loop does not hit the DB per call */
    private static array $memo = [];

    public static function forget(?int $companyId = null): void
    {
        Cache::forget('company_lock:ids');
        if ($companyId === null) { self::$memo = []; return; }
        unset(self::$memo[$companyId]);
    }

    /** The reason a company is locked — suspended | cancelled | expired — or null when it may run. A missing company counts as locked. */
    public static function reason(Company|int|null $company): ?string
    {
        if ($company === null) { return 'missing'; }
        $id = $company instanceof Company ? (int) $company->id : (int) $company;
        $hit = self::$memo[$id] ?? null;
        if ($hit && time() - $hit[1] < 30) { return $hit[0]; }
        $c = $company instanceof Company ? $company : Company::find($id);
        $reason = $c ? $c->lockReason() : 'missing';
        self::$memo[$id] = [$reason, time()];
        return $reason;
    }

    public static function blocked(Company|int|null $company): bool { return self::reason($company) !== null; }

    /** Ids of every locked company — for jobs that read across companies in one query (`whereNotIn('company_id', CompanyLock::lockedIds())`). Cached briefly. */
    public static function lockedIds(): array
    {
        return Cache::remember('company_lock:ids', 60, function () {
            return Company::query()->get(['id', 'status', 'plan_expires_at', 'trial_ends_at'])->filter(fn (Company $c) => $c->lockReason() !== null)->pluck('id')->map(fn ($i) => (int) $i)->all();
        });
    }

    /** A line for the log when something was skipped because of the lock (one per company per minute at most). */
    public static function skipped(int $companyId, string $what): void
    {
        if (Cache::add("company_lock:log:{$companyId}:{$what}", 1, 60)) {
            \Illuminate\Support\Facades\Log::info("Skipped {$what} for company {$companyId}: plan ended or account locked.");
        }
    }
}
