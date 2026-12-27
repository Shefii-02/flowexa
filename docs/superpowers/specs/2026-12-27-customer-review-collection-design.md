# Customer review collection after a lead is closed — design

## Intent and why
When a lead is closed (admission done), the company wants the customer's honest review, tied to the staff who handled them, so staff performance is easy to see. Staff send the customer a unique one-time link; the admin controls the questions, the star ratings and the message wording.

## Goals
- A "Request review" action on closed leads: makes a unique link + a pre-filled, editable message (customer name, admission/course, staff name) the staff member sends by WhatsApp or copies.
- Public, login-free review page `/review/{token}`: pre-filled with the customer, admission and staff name; accepts ONE submission, then the link is dead. Optional expiry.
- Admin-customisable form: questions (star rating, short text, long text, single choice, yes/no), required flag, order, rating scale (5 stars default; 10 optional) with optional low/high labels; message template with `{customer}`, `{staff}`, `{course}`.
- Staff see their own reviews (list + average); admin sees everyone's with per-staff average, response rate, low-rating highlights, and which closed leads never got a review.

## Non-goals
- No public reviews page / marketing widget; no auto-sending (staff send it); no editing a submitted review.

## Anti-goals
- A link usable twice, guessable, or exposing other customer data. A staff member reading another staff member's reviews.
- Changing the form later must not rewrite old answers.

## Constraints (from the code)
- Laravel modules + React web; company-scoped (`company_id`). Existing Survey module is WhatsApp-Flow/phone based — not reused.
- Admission roles already exist (follow-up staff, closer, payment receiver) in lead roles / admission snapshot — the link records the closer as primary staff plus the other role-holders.
- Mobile app: not in this phase (web + API only), matching earlier features.

## Approaches considered
1. **New standalone module (chosen):** `review_forms` (versioned), `review_requests` (unique token, status), `review_answers`. Public controller outside auth. Cleanest, one-time-use and versioning are simple.
2. Extend Survey module: reuses form builder but it is phone/flow-bound and has no public tokens; bending it costs more than building fresh.
3. Third-party form tool: link/branding/data leave the product; no staff attribution.

## Design (decided)
- **Tables:** `review_forms` (company, version, `questions` json, `message_template`, `expiry_days`, is_active); `review_requests` (company, lead_id, token unique 40-char random, form_id + question snapshot, customer name/phone, primary_staff_id, staff_ids json, status sent|opened|submitted|expired, opened_at, submitted_at, created_by); `review_answers` (request_id, answers json, overall_rating decimal, comment). Overall rating = average of star questions.
- **One-time:** submit runs in a DB transaction that flips status `submitted` only if still `sent|opened`; second use shows "already submitted".
- **Endpoints:** company: forms get/save (admin, new version), requests create/list/mine, reviews list + per-staff summary (admin all; staff scoped to self). Public: `GET /review/{token}`, `POST /review/{token}` throttled.
- **UI:** Leads closed lead → Request review (copy / WhatsApp). Settings → Review form builder. Reviews page: staff "My reviews", admin "All reviews" + staff leaderboard + not-reviewed list.
- **Notifications:** bell to the primary staff on a new review; admin on a rating ≤ 2.

## Left to the builder
Exact visuals, star component, pagination, throttle numbers, copy of default questions.
