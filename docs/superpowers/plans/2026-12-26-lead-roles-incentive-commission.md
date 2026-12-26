# Lead Roles, Leave Cover, Contribution & Incentive/Commission Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Per-lead staff roles, leave-cover rules, an immutable contribution snapshot per admission, and a points / commission / both payout engine, all managed from company-admin Leads Rules plus one admin page.

**Architecture:** Laravel module `app/Modules/Lead` gains small services (`LeadRoleService`, `ContributionService`, `PayoutService`) over new tables; company settings live in `LeadRules` (`companies.settings.lead_rules`). Every record stores the mode and policy version it was made with, so nothing is recalculated. The React admin UI extends `AdmissionHandoverSettings.tsx` and adds one page.

**Tech Stack:** Laravel/PHPUnit (sqlite in-memory tests, base class pattern of `tests/Feature/ApprovedAdmissions/ApprovalTestCase.php`), React + TS (`frontend/src`).

**Spec:** `docs/superpowers/specs/2026-12-26-lead-roles-incentive-commission-design.md`

## Global Constraints
- Default shares owner 60 / follow-up pool 20 / closer 20 / receiver 0; total must equal 100 (validated on save and override).
- `payout_mode` ∈ `points|commission|both`, default `commission`-neutral: new key `payout_enabled=false` keeps today's `HrIncentive` behaviour until an admin turns the engine on.
- `original_owner_id` is never changed except by an explicit "change owner" action with a reason.
- Snapshot rows are immutable; override = new version + mandatory reason.
- Commission under `collected` basis never on unpaid amounts; refunds/cancellations write negative reversal lines.
- Excel export = SpreadsheetML `.xls` XML + CSV with BOM (no spreadsheet library is installed; ruling).
- Ledger rows are never deleted; corrections are reversal / adjustment rows.
- Migrations numbered after `2027_01_19_000001`; none run on a real DB (say so in the final report).
- Permissions: `leads.view` to read, `leads.manage` + `company.wide` to change.

## Review Focus
- Lead with the same staff as owner, closer and receiver → three shares to one person, total still 100.
- Admission with no follow-ups at all → follow-up pool folds into owner.
- Refund larger than a line's remaining balance → reversal capped, never negative payable.
- Mode switched mid-instalment plan → earlier instalments keep their mode; later ones use the new one.
- Override percentages summing to 99.99 / 100.01 → rejected.

---

## Step 1 — Roles

### Task 1: Role tables + service
**Files:** Create `database/migrations/2027_01_20_000001_create_lead_roles.php`, `app/Modules/Lead/Services/LeadRoleService.php`, `app/Modules/Lead/Models/LeadRole.php`; Test `tests/Feature/LeadRoles/LeadRoleServiceTest.php`
**Interfaces — Produces:** table `lead_roles(id, company_id, lead_id, user_id, role[owner|follow_up|closer|receiver], is_primary, added_by, reason, ended_at, timestamps)`. `LeadRoleService::add(Lead $lead, string $role, int $userId, ?int $by, ?string $reason): LeadRole`, `remove(LeadRole $r, int $by, string $reason): void`, `reassign(LeadRole $r, int $toUserId, int $by, string $reason): LeadRole`, `holders(Lead $lead, string $role): Collection`. Every call writes a `lead_events` row (`role_added|role_removed|role_reassigned`).
- [ ] Write failing tests: adding two follow_up holders succeeds; removing the only primary owner is refused; `original_owner_id` unchanged after `reassign` on a follow_up; event written; staff without lead access refused (`LeadHandoverException` pattern).
- [ ] Run `php artisan test --filter=LeadRoleServiceTest` → FAIL.
- [ ] Implement migration (backfill: owner row from `original_owner_id`, follow_up row from `assigned_to`) and service; owner change requires a reason and is only via `reassign` on role `owner`.
- [ ] Run tests → PASS. Commit `feat(lead-roles): per-lead roles with many holders`.

### Task 2: Closer/receiver auto-capture
**Files:** Modify `app/Modules/Lead/Services/LeadStageService.php` (on first move to a `won` stage set closer), `app/Modules/Lead/Services/InstallmentService.php` (payment recorder becomes receiver); Test `tests/Feature/LeadRoles/CloserCaptureTest.php`
- [ ] Failing tests: moving to Enrolled by user 5 adds closer 5 once (second move adds none); recording a payment by user 6 adds receiver 6 and does not touch closer.
- [ ] Implement via `LeadRoleService::add`; run tests → PASS; commit.

### Task 3: Roles API + lead list columns + dialog
**Files:** Create `app/Modules/Lead/Http/Controllers/LeadRolesController.php`; Modify `routes/api.php` (next to line 1036: `GET /leads/{lead}/roles`, `POST /leads/{lead}/roles`, `POST /leads/roles/{id}/reassign`, `DELETE /leads/roles/{id}`), `LeadResource.php` (owner/assignee/closer names), `frontend/src/pages/leads/LeadsPage.tsx` (3 columns + cover chip), Create `frontend/src/pages/leads/components/StaffRolesDialog.tsx`, add to `LeadDetailPage.tsx`
- [ ] Failing feature test: `leads.manage` user adds a role (200), `leads.view`-only user gets 403, reason required on remove (422).
- [ ] Implement controller + routes; run tests → PASS.
- [ ] Build dialog (role tabs, add/reassign/remove, mandatory reason) and list columns; `cd frontend && npx tsc --noEmit` → no errors. Commit.

## Step 2 — Leave cover rules

### Task 4: Distribution + return policy
**Files:** Modify `LeadRules.php` (add `leave_distribution` manual|even|least_loaded default manual; `leave_return` restore|keep|ask default restore; both normalised in `get()` and accepted in `rulesUpdate` of `LeadContactActionsController`), `app/Services/LeadAssignment/LeadHandoverService.php` (`handOver` picks the cover per rule among present, lead-capable staff), `app/Modules/Lead/Services/LeadHandoverService.php` (`recall`: on `keep` convert to permanent follow-up only; on `ask` mark `status='pending_return'`); Test `tests/Feature/LeadHandover/LeaveDistributionTest.php`
**Interfaces — Produces:** `LeadHandoverService::returnDecision(LeadHandover $h, string $choice /*restore|keep*/, int $by): LeadHandover`; `GET /leads/handovers/pending-return`, `POST /leads/handovers/{id}/return-decision` (manage).
- [ ] Failing tests: 6 leads, 3 present staff, `even` → 2 each; `least_loaded` favours the emptiest; `keep` leaves `original_owner_id` and owner role intact and completed follow-ups keep their `completed_by`; `ask` leaves the cover active until decided.
- [ ] Implement; tests PASS; add the two selects and a pending-return list to `AdmissionHandoverSettings.tsx` / Follow-up cover page; tsc clean; commit.

## Step 3 — Contribution snapshot

### Task 5: Share rules + validation
**Files:** Modify `LeadRules.php` (`contribution_shares` {owner,follow_up,closer,receiver}, `follow_up_rule` by_followups_done|by_days_held|equal, defaults 60/20/20/0/by_followups_done; reject totals ≠ 100.00); Test `tests/Feature/Contribution/ShareRulesTest.php`
- [ ] Failing tests: default totals 100; saving 60/20/19 → 422; unknown rule → default. Implement; PASS; commit.

### Task 6: Snapshot service
**Files:** Create migration `2027_01_21_000001_create_admission_contributions.php` (`admission_snapshots(id, company_id, lead_id, version, policy_version, shares json, follow_up_rule, override_reason nullable, created_by, created_at)` + `admission_contributions(snapshot_id, user_id, role, share_percent decimal(6,3))`; no `updated_at`), `Models/AdmissionSnapshot.php` (throw on update/delete), `Services/ContributionService.php`; Test `tests/Feature/Contribution/SnapshotTest.php`
**Interfaces — Produces:** `ContributionService::snapshot(Lead $lead, ?array $override = null, ?string $reason = null, ?int $by = null): AdmissionSnapshot`; `current(Lead $lead): ?AdmissionSnapshot`.
- [ ] Failing tests: one person as owner+closer → two rows, sum 100; two follow-up staff split 20 by follow-ups done (3 and 1 → 15 / 5); no follow-ups → 20 folds into owner; override without reason throws; override ≠100 throws; override makes version 2 and version 1 rows unchanged; updating a snapshot row throws.
- [ ] Implement (remainder cents to closer); hook `snapshot()` into `AdmissionApprovalService` approval (or enrolment when approval is off); PASS; commit.

## Step 4 — Policy, ledger, lifecycle (revised 2026-12-26 for spec sections 5–9)

### Task 7: Policy (versioned settings)
**Files:** Migration `2027_01_22_000001_create_payout_tables.php` (see Task 8 for the ledger tables), `Services/PayoutPolicy.php`; Test `tests/Feature/Payout/PayoutPolicyTest.php`
**Interfaces — Produces:** table `payout_policies(id, company_id, version, effective_from date, config json, created_by, created_at)` — append-only. `PayoutPolicy::current(int $companyId, ?string $onDate = null): ?array` (config + `id`, `version`), `PayoutPolicy::publish(int $companyId, array $config, int $by): array` (validates, version n+1). Config keys: `points_enabled`, `commission_enabled` (mode = A/B/C derived: points only / commission only / both; both off = engine off, legacy `HrIncentive` path stays), `effective_from`, `period` monthly|quarterly|yearly, `shares{owner,follow_up,closer,receiver}` (=100), `follow_up_rule`, `override_allowed` bool, `points{per_admission, per_course{listingId:points}}`, `commission{basis collected|course_fee|fixed, percent, fixed_amount, installment_wise bool, course_rules{listingId:{percent|fixed}}, staff_rules{userId:{percent|fixed}}, min_payment_amount, refund_rule reverse|none}`, `approval{commission_required, adjustment_requires_admin, payout_authorization, settlement_period weekly|monthly}`.
- [ ] Failing tests: publish creates v1 then v2, old row untouched; shares ≠ 100 rejected; both systems off = engine off; `current($cid, $date)` before `effective_from` returns null; bad basis/percent (0–100) rejected.
- [ ] Implement; PASS; commit.

### Task 7b: Extra policy settings (added 2026-12-26)
Extend `PayoutPolicy::DEFAULTS` + validation with: `ownership{owner_permanent bool=true, closer_mode manual|auto='auto', receiver_mode separate|same='separate', follow_up_multiple bool=true}`; `roles_enabled{owner,follow_up,closer,receiver}` bools (a disabled role's share folds into the owner); `contribution{override_requires_approval bool, follow_up_split equal|manual|by_followups_done|by_days_held}`; `points{per_follow_up, targets{monthly,quarterly,yearly}, bonuses[{at,points}], reverse_on_refund bool}`; `advanced{staff_sees_commission bool=true, manual_adjustment bool=true, auto_generate bool=true, monthly_settlement bool=false, exports bool=true}`. Leave-return/distribution stay in `LeadRules` (already built, Task 4) and are shown in the same tab. Failing tests first for defaults and one bad value each; commit.

### Task 8: Ledger + lifecycle + payouts
**Files:** same migration: `staff_ledger(id, company_id, user_id, lead_id, student_id /*contact id*/, role, txn_type credit|debit|reversal|adjustment, points decimal(10,2), amount decimal(12,2), payment_ref nullable, policy_id, policy_version, mode, txn_date, status pending|earned|approved|paid|reversed, payout_id nullable, reverses_id nullable, snapshot_id, created_by, timestamps)`, `ledger_status_events(id, ledger_id, from_status, to_status, by, note, created_at)`, `payouts(id, company_id, reference unique, period_from, period_to, status draft|authorized|paid, total, authorized_by, paid_by, timestamps)`. `Services/LedgerService.php`; Test `tests/Feature/Payout/LedgerTest.php`
**Interfaces — Produces:** `LedgerService::post(array $row): StaffLedger` (writes first status event), `transition(StaffLedger $e, string $to, int $by, ?string $note): StaffLedger` (only pending→earned→approved→paid, any→reversed via `reverse()`; each writes a status event), `reverse(StaffLedger $e, int $by, string $why, ?float $upTo = null): StaffLedger` (new negative row `txn_type=reversal`, `reverses_id`; original untouched; capped at remaining), `adjust(int $companyId, int $userId, float $points, float $amount, string $reason, int $by): StaffLedger` (needs admin when `adjustment_requires_admin`, starts `pending`), `createPayout(int $companyId, array $entryIds, int $by): Payout`, `authorizePayout(Payout $p, int $by)`, `markPayoutPaid(Payout $p, int $by)` (moves entries to `paid`).
- [ ] Failing tests: no delete method exists / model deletes throw; invalid transition (paid→earned) throws; each transition adds a status event; reversal row is negative and linked, original status unchanged; reversal capped; payout needs authorization when `payout_authorization`; adjustment by non-admin refused when required.
- [ ] Implement; PASS; commit.

### Task 9: PayoutService (calculation)
**Files:** Create `Services/PayoutService.php`; Test `tests/Feature/Payout/PayoutServiceTest.php`
**Interfaces — Produces:** `onAdmission(Lead $lead): void` (points, by snapshot shares), `onPayment(Lead $lead, int $paymentId, float $received): void`, `onPaymentVoided(int $paymentId): void` (reversal of its entries), `onRefund(int $paymentId, float $refunded): void`.
- [ ] Failing tests (spec): fee 20,000, 10%, `collected`, payments 10,000 / 5,000 / 5,000 → pools 1,000 / 500 / 500, each split 60/20/20 by snapshot; `course_fee` basis: whole ₹2,000 at the admission (status pending until payment if policy says), `fixed` per admission; staff rule beats course rule beats default; mode points-only → no commission rows, commission-only → no points, both → both, independent; payment below `min_payment_amount` makes nothing; failed/cancelled payment (`onPaymentVoided`) writes reversal and no payable; refund of 5,000 writes a capped negative reversal; policy changed to a different mode after the first instalment → earlier rows keep their `mode`/`policy_version`, later rows get the new ones and nothing old is recalculated; transaction before `effective_from` is ignored; outstanding balance never creates a row; points target per course overrides default.
- [ ] Implement; hook into `InstallmentService::pay` / `reverse`, `AdmissionApprovalService` approval, refund path; legacy `HrIncentive` path skipped for leads when engine on. PASS; commit.

### Task 10: Leaderboard, targets, staff performance and staff dashboard
**Files:** `Http/Controllers/PayoutPerformanceController.php`; routes `GET /leads/payout/leaderboard?period=`, `GET /leads/payout/staff/{id}` (points, commission by status, targets monthly/quarterly/yearly, ledger); Test `PayoutPerformanceTest.php`
- [ ] Failing tests: leaderboard ranks by points in the period; commission totals for earned/approved/pending/paid are separate from points; a staff member sees only their own ledger without `leads.manage` and nothing of commission when `advanced.staff_sees_commission` is off; `GET /leads/payout/me` returns the staff dashboard fields of spec §10 (assigned, active, follow-ups done, admissions as owner / follow-up / closer, points, pending/approved/paid commission, monthly performance, target %). Implement; PASS; commit.

### Task 11: Admin reports + exports
**Files:** `Services/PayoutReports.php`, `Http/Controllers/PayoutReportController.php`, `Support/TabularExport.php`; route `GET /leads/payout/reports/{key}?format=json|csv|xls&from&to&staff&course&admission_status&payment_status&commission_status&role`; Test `tests/Feature/Payout/PayoutReportsTest.php`
**Interfaces — Produces:** `PayoutReports::run(int $companyId, string $key, array $filters): array{columns:string[], rows:array[]}`; keys: `staff_incentive`, `staff_commission`, `admission_attribution`, `ownership_history`, `temporary_assignment`, `course_commission`, `installment_commission`, `monthly_performance`, `pending_commission`, `payout`, `refund_reversal`, `adjustment_audit`. `TabularExport::csv(array $cols, array $rows): string` (UTF-8 BOM), `TabularExport::xls(...)`: SpreadsheetML 2003 XML (no new dependency; opens in Excel).
- [ ] Failing tests: each key returns its columns; staff filter narrows rows; date range, course, role and commission-status filters narrow rows; csv escapes commas/quotes and starts with BOM; xls is well-formed XML with one row per record; unknown key → 404; needs `leads.manage`.
- [ ] Implement; PASS; commit.

## Step 5 — Admin page

### Task 12: "Incentive & Commission Settings" tab in Leads Settings (+ converted-leads audit history)
**Files:** Create `frontend/src/pages/leads/IncentiveContributionsPage.tsx` with tabs: **Settings** (General: enable incentive / enable commission / mode shown as A/B/C / effective date / period; Contribution: shares with live 100% total, follow-up rule, override permission; Commission: basis, percent, fixed, course-wise and staff-wise rules, instalment-wise, refund/cancellation rule, minimum payment; Approval: commission approval, adjustment approval, payout authorization, settlement period; publishing creates a new policy version, history listed), **Admissions** (snapshot + override with reason), **Leaderboard**, **Ledger** (status moves, reversals, adjustments, payouts), **Reports** (12 reports, filters, CSV/Excel buttons). Mounted as a new tab inside `LeadSettingsPage.tsx` (no new sidebar item); sections: Mode, Ownership & Assignments, Contribution (roles on/off, shares, rules), Points (visible only when points on), Commission (visible only when commission on), Approval, Advanced. A **Converted leads — audit history** list shows every enrolled lead with its status (awaiting / approved / rejected), owner, follow-up staff, closer, receiver, snapshot version, reversals — from `GET /leads/payout/audit-history` (filters: status, date, staff); API wrappers in `src/api/index.ts`; endpoints `GET/POST /leads/payout/policy`, `GET /leads/{lead}/contribution`, `POST /leads/{lead}/contribution/override`, ledger actions under `/leads/payout/ledger`.
- [ ] Failing feature test for override endpoint (reason required, total 100, `override_allowed` respected) and policy endpoint. Implement endpoints; PASS.
- [ ] Build UI; `npx tsc --noEmit` clean; `npm run build` succeeds. Commit.

### Task 13: Wrap-up
- [ ] Run `php artisan test` (whole suite) and report failures honestly; note migrations 2027_01_20–22 are unrun on a real DB and mobile is not updated.
