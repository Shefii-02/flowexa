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

## Step 4 — Payout engine

### Task 7: Policy + ledgers
**Files:** Migration `2027_01_22_000001_create_payout_tables.php`: `payout_policies(id, company_id, version, mode, config json, created_by, created_at)` (append-only), `points_ledger(id, company_id, user_id, lead_id, snapshot_id, policy_id, mode, points decimal, period_month, created_at)`, `commission_lines(id, company_id, user_id, lead_id, snapshot_id, policy_id, payment_id, mode, base_amount, amount, status[pending|earned|approved|paid|reversed], reverses_id nullable, timestamps)`; `Services/PayoutPolicy.php` with `current(int $companyId): ?PayoutPolicy` and `publish(int $companyId, array $config, int $by): PayoutPolicy`; Test `PayoutPolicyTest.php`
- [ ] Failing tests: publishing creates version n+1 and never edits old; invalid mode rejected; config validation (basis collected|course_fee|fixed, percent 0–100). Implement; PASS; commit.

### Task 8: PayoutService
**Files:** Create `Services/PayoutService.php`; Test `tests/Feature/Payout/PayoutServiceTest.php`
**Interfaces — Produces:** `onAdmission(Lead $lead): void` (points), `onPayment(Lead $lead, int $paymentId, float $received): void`, `onRefund(int $paymentId, float $refunded): void`, `approve(array $lineIds, int $by)`, `markPaid(array $lineIds, int $by)`.
- [ ] Failing tests (spec example): fee 20,000, 10%, `collected`: payments 10,000/5,000/5,000 → pools 1,000/500/500, each split by snapshot (owner 60% = 600 first); mode `both` → points and commission both created; mode `points` → no commission lines; switching to `commission` after first payment leaves the first payment's lines unchanged and tags new ones with the new policy id; failed payment creates nothing; refund of 5,000 writes negative line, capped; staff-specific rate beats course beats default; points target per course overrides default.
- [ ] Implement; wire `onPayment` into `InstallmentService`/`SalesService` payment recording and `onAdmission` into approval; the legacy `HrIncentive` path is skipped when `payout_enabled`. PASS; commit.

### Task 9: Targets + leaderboard API
**Files:** Create `Http/Controllers/PayoutReportController.php`; routes `GET /leads/payout/leaderboard?period=month|quarter|year`, `GET /leads/payout/staff/{id}`, `GET /leads/payout/commission?status=`; Test `PayoutReportTest.php`
- [ ] Failing tests: leaderboard ranks by points for the period; commission summary shows earned/approved/pending/paid separately from points. Implement; PASS; commit.

## Step 5 — Admin page

### Task 10: Rules card + page
**Files:** Modify `AdmissionHandoverSettings.tsx` (payout mode, share percentages with live total, follow-up rule, link); Create `frontend/src/pages/leads/IncentiveContributionsPage.tsx` (tabs: Settings & policy history, Admissions snapshots with override-with-reason, Points leaderboard, Commission lines with approve/mark-paid); register route `crm/leads/incentives` in `App.tsx` and sidebar entry (permission `leads.manage`); endpoints `GET /leads/{lead}/contribution`, `POST /leads/{lead}/contribution/override`, `GET/PUT /leads/payout/policy` in `ContributionController`.
- [ ] Failing feature test for override endpoint (reason required, total 100). Implement endpoints; PASS.
- [ ] Build UI; `npx tsc --noEmit` clean; `npm run build` succeeds. Commit.

### Task 11: Wrap-up
- [ ] Run `php artisan test` (whole suite) and report failures honestly; note migrations 2027_01_20–22 are unrun on a real DB and mobile is not updated.
