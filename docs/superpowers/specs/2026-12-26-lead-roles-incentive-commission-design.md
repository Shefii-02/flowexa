# Lead roles, leave cover & incentive/commission — design

Size: project, built in 5 steps. Every step is switched and tuned from Leads Settings → Rules (company admin, `leads.manage`), next to the existing approved-admission and cover switches. Defaults keep today's behaviour, so nothing changes until an admin turns a step on.

## Intent
Staff are credited fairly when several people work one lead (leave, cover, follow-ups, closing). Original ownership is never overwritten automatically.

## Goals / non-goals
- Goals: three separate roles on every lead (original owner, follow-up assignee, admission closer); leave cover that spreads pending work and can be restored or kept on return; a payout mode (Points / Commission / Both) with a split by role; full history.
- Non-goals: rewriting existing incentives or targets; changing already-paid rows; mobile app (later, check both backends per project memory).
- Anti-goals: temporary cover alone must never move the whole admission incentive; a mode switch must never alter past payouts.

## What exists (reused)
`leads.original_owner_id`, `leads.assigned_to`, `lead_handovers` (temporary / permanent, recall, history events), `LeadHandoverService`, `FollowUpCoverController`, auto handover on approved leave (`HrSetting.auto_handover_on_leave`), `LeadRules` (company settings), `HrIncentive` / `SalesService`, approved-admission switch.

## Steps
1. **Roles.** Each of the four roles can hold several staff (owner kept as one primary + any number of extra credited staff, many follow-up staff, several closers, several payment receivers); staff can be taken, added or reassigned per role from the dialog, by a manager or by any staff with `leads.manage`, each logged.  Add `leads.closed_by` (+ `closed_at`): set when the lead first reaches Enrolled, to whoever moved it; manager can correct with a reason; each change is a lead-history event. Lead list gets Original owner / Follow-up assignee (with "cover until" chip) / Closer columns. A "Staff & roles" dialog on the lead: reassign follow-up (temporary or permanent, via the existing service), set closer, change owner (reason required, manual only).
2. **Leave cover rules.** New `LeadRules` keys: `leave_distribution` (`manual` | `even` | `least_loaded`, default manual), `leave_return` (`restore` | `keep` | `ask`, default restore = today's auto recall), notify the replacement (existing notification). On return with `ask`, the admin sees a pending-return list to restore or keep per lead; "keep" becomes a permanent transfer of follow-up responsibility only — `original_owner_id` and owner credit are untouched. Completed follow-ups stay recorded against the person who did them (no rewrite on recall).
3. **Contribution record + snapshot.** Roles tracked per admission: original owner, follow-up staff (many), admission closer, payment receiver (separate from the closer; taken from who recorded the payment, `closed_by` untouched). A ledger row is written on every completed follow-up (staff, lead, count, days held). When an admission is approved (or enrolled, if approval is off) an immutable `admission_contributions` snapshot is written: one row per contributor with role, share %, and the rule/percentages used. Snapshot rows are never updated; an admin override writes a new snapshot version with a mandatory reason and the old one stays.
   - Shares (company-configurable, must total 100%, validated on save and on override): owner 60 / follow-up pool 20 / closer 20. The follow-up pool splits among follow-up staff by `follow_up_rule` = `by_followups_done` (default, from the ledger) | `by_days_held` | `equal`. One person with several roles gets each share. A role nobody filled (e.g. no follow-up staff) folds into the owner's share (builder may refine; noted as my call).
   - Payment receiver carries no share by default (`receiver_share` 0%, configurable); it is recorded for audit and may be given a share.
   - Temporary cover alone gives only the follow-up share to cover staff who did follow-ups, never the whole admission.
4. **Incentive & commission.** Global `payout_mode` in Rules: A `points`, B `commission`, C `both` (two independent ledgers, same snapshot shares, reported separately). Applies only to future eligible transactions; every record stores `mode` and `policy_version` and is never recalculated. A policy change creates a new `policy_version` row.
   - Points: configurable per admission or per course; split by snapshot shares; monthly / quarterly / yearly targets; per-staff performance, leaderboard, achievement report.
   - Commission: `basis` = `collected` (default, instalment-wise) | `course_fee` | `fixed_per_admission`; percentage or fixed; course-wise and staff-wise overrides (staff > course > default). Each eligible collected payment creates a commission pool (₹10,000 at 10% = ₹1,000), split by the snapshot shares into per-staff lines with status `earned` → `approved` → `paid` (or `pending`/`reversed`). Never on unpaid amounts under `collected`. Failed / cancelled payments make no line; refunds and cancellations write a negative reversal line pointing at the original; outstanding balance is shown, not paid.
   - Temporary cover alone earns no admission share.
5. **Page.** New admin page "Incentive & Contributions" (sidebar under Leads, `leads.manage`): mode and share settings, a list of admissions with their snapshot (contributors, role, %, amount), override with reason, and history of versions. The Leads Settings card links to it.

## Approaches
A (chosen): five steps, roles first, then money. B: one combined change — rejected, payouts would be hard to verify.

## Left to the builder
Column names, exact split rounding (remainder to the closer), points-per-sale rate format, migration numbering after `2027_01_19`.

## Risks
Migrations are not run on a real DB in this project; nothing here is runtime-tested until they are.
