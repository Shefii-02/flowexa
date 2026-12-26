# Lead handover (reassign + temporary assign + recall) — design (2026-12-26)

Scope: the **reassign and temporary-assign parts** of the user's long incentive/commission spec. Contribution tracking, split approval, targets, incentives and commission are NOT in this project.

## What exists
`FollowUpCoverController` (leads/follow-up-cover): for one day it lists absent staff (no clock-in / approved leave) with their follow-ups and switches them to a present colleague, optionally moving the lead. It is one-shot: no end date, no recall, only a `follow_up_switched` lead event.

## Added
- `lead_handovers` (history per hand-off) + `leads.original_owner_id` (set once, never overwritten by a handover; backfilled from `assigned_to`).
- `LeadHandoverService`: `temporary`, `permanent`, `recall`, `extend`, `recallDue`, `history`.
- Temporary assign moves the lead's open follow-ups (and, by default, `leads.assigned_to`) to the cover, keeping the original owner. A lead under cover handed on again (A→B→C) closes B's handover as `handed_on` and opens C's, original owner unchanged.
- Recall is task-level: open follow-ups with the cover return to the original owner; done work stays with who did it. A lead that is closed (won/lost) is left (`completed`); one moved by someone else meanwhile is left (`superseded`). Idempotent.
- Auto recall (company setting `lead_rules.handover_recall` = `auto` default | `manual`) via scheduled command `leads:recall-handovers` hourly, due when `ends_at` has passed; notifies both people. Extend is allowed while active.
- API: `GET leads/{lead}/handovers`, `POST leads/{lead}/handovers`, `POST leads/handovers/{id}/recall|extend`, `GET leads/handovers/active`; Follow-up cover `switch` accepts `until` (uses the service).
- UI: Lead Details "Handover" card + actions; Follow-up cover "Cover until" + active-handover list with Recall/Extend; "Cover leads" link on approved leave requests.

## My calls
Temporary cover ignores the cover's lead limit (it's temporary); permanent transfer keeps the limit check out of this service (controller keeps using the existing assign for limits). Handover `ends_at` is stored as end of the chosen day. Recall returns to the original owner even after a chain. Needs `leads.manage` like the existing assign routes.

## Non-goals
Contribution tracking, admission split approval, target/incentive/commission, per-task partial selection UI beyond the existing cover page.
