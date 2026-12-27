# Customer Review Collection Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** After a lead is enrolled, staff send the customer a unique one-time review link; admins customise the questions/stars/message; staff see their own reviews, admins see all.

**Architecture:** New standalone Laravel module `App\Modules\Review` (tables `review_forms`, `review_requests`, `review_answers`), a public token controller outside auth, and React pages (form builder, reviews list, public review page, request button on the lead). Each request stores a snapshot of the form's questions so later edits never change old answers.

**Tech Stack:** Laravel (PHPUnit, sqlite in-memory tests built from migrations, `withoutMiddleware()` style as in `tests/Feature/Pricing/SalesPricingApiTest.php`), React + TypeScript (`@/api`, `@/components/ui`).

**Spec:** `docs/superpowers/specs/2026-12-27-customer-review-collection-design.md`

## Global Constraints

- "Closed" for a review means lead `stage === 'enrolled'` (lost leads get no review request).
- Primary staff = active `lead_roles` row with `role = 'closer'` (`ended_at` null); other active role holders go in `staff_ids`.
- Token: 40 random alphanumeric chars, unique, never derived from ids.
- Question types exactly: `rating`, `text`, `long_text`, `choice`, `yes_no`. Rating scale 5 (default) or 10.
- Message placeholders exactly: `{customer}`, `{staff}`, `{course}`.
- Company-scoped on every query (`company_id`). Staff may only read reviews where they are `primary_staff_id` or in `staff_ids`; owner/admin roles read all.
- Web + API only (no Flutter).
- Migration file names start `2027_01_27_`.

## Review Focus

- Submit twice (or two simultaneous submits) on one link: second gets "already submitted", exactly one `review_answers` row.
- Expired link, unknown token, and token of another company's request: show a neutral "link not valid", never leak customer data.
- Admin edits the form after a link was sent: that link still shows and stores against the OLD questions.
- Required question left blank, rating outside the scale, choice not in the options: rejected with a per-field message.
- Lead has no closer (closed by an automation / role missing): request falls back to the lead owner; if none, request creation is refused with a clear message.
- Staff A requests `/reviews` and tries `?staff_id=B`: still sees only their own.

---

### Task 1: Tables, models, question rules

**Files:**
- Create: `backend/database/migrations/2027_01_27_000001_create_review_tables.php`
- Create: `backend/app/Modules/Review/Models/{ReviewForm,ReviewRequest,ReviewAnswer}.php`
- Create: `backend/app/Modules/Review/Services/ReviewFormRules.php`
- Test: `backend/tests/Unit/ReviewFormRulesTest.php`

**Interfaces:**
- Produces: `ReviewFormRules::defaults(): array{questions: array, message_template: string, expiry_days: int}`; `ReviewFormRules::validateQuestions(array $q): array` (returns cleaned list or throws `ValidationException`); `ReviewFormRules::validateAnswers(array $questions, array $answers): array` (returns cleaned answers or throws); `ReviewFormRules::overall(array $questions, array $answers): ?float` (average of rating answers normalised to 5, null if none).
- Question shape: `{key: string, type, label: string, required: bool, scale?: 5|10, low_label?: string, high_label?: string, options?: string[]}`.

- [ ] **Step 1: Write failing tests** — `test_defaults_have_an_overall_rating_question_first_and_a_message_with_all_placeholders`; `test_validateQuestions_rejects_choice_without_options_duplicate_keys_and_scale_7`; `test_validateAnswers_rejects_missing_required_rating_above_scale_and_choice_not_in_options`; `test_overall_normalises_a_10_scale_answer_to_5_and_averages` (answers 10/10 scale + 4/5 scale ⇒ 4.5).
- [ ] **Step 2: Run** `cd backend && php artisan test tests/Unit/ReviewFormRulesTest.php` — expect FAIL (class missing).
- [ ] **Step 3: Implement** the migration (`review_forms`: company_id, version, questions json, message_template text, expiry_days, is_active; `review_requests`: company_id, lead_id, token unique(40), review_form_id, questions json snapshot, customer_name, customer_phone, course, primary_staff_id, staff_ids json, status string default `sent`, opened_at, submitted_at, expires_at, created_by, timestamps; `review_answers`: review_request_id unique, answers json, overall_rating decimal(3,2) nullable, comment text nullable, timestamps), the three models (`$guarded = []`, json casts) and `ReviewFormRules`. Default questions: overall rating (5), staff behaviour rating (5), counselling clarity rating (5), would-recommend yes_no, comment long_text (optional).
- [ ] **Step 4: Run** the test file — expect PASS.
- [ ] **Step 5: Commit** `feat(review): tables, models and question rules`.

### Task 2: Admin form settings API

**Files:**
- Create: `backend/app/Modules/Review/Http/Controllers/ReviewFormController.php`
- Modify: `backend/routes/api.php` (company group, `jwt.auth` + `company.active`)
- Test: `backend/tests/Feature/Review/ReviewFormApiTest.php`

**Interfaces:**
- Consumes: `ReviewFormRules::{defaults,validateQuestions}`.
- Produces: `GET /api/v1/reviews/form` → `{form: {version, questions, message_template, expiry_days}}` (defaults if none saved); `PUT /api/v1/reviews/form` body `{questions, message_template, expiry_days}` creates version+1, deactivates previous; owner/admin only (403 otherwise).

- [ ] **Step 1: Write failing tests** — `test_no_saved_form_returns_defaults`; `test_put_creates_version_2_and_old_version_is_inactive`; `test_staff_role_gets_403_on_put`; `test_message_template_must_contain_customer_placeholder` (422 otherwise).
- [ ] **Step 2: Run** the test file — FAIL.
- [ ] **Step 3: Implement** controller + routes (`Route::get/put('reviews/form')`).
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(review): admin review form settings`.

### Task 3: Create a review request (link + message)

**Files:**
- Create: `backend/app/Modules/Review/Services/ReviewRequestService.php`, `backend/app/Modules/Review/Http/Controllers/ReviewRequestController.php`
- Modify: `backend/routes/api.php`
- Test: `backend/tests/Feature/Review/ReviewRequestApiTest.php`

**Interfaces:**
- Consumes: Task 1 models/rules; `LeadRole` (`App\Modules\Lead\Models\LeadRole`).
- Produces: `ReviewRequestService::create(Lead $lead, User $by): ReviewRequest` (throws `DomainException` with the user-facing reason); `ReviewRequestService::message(ReviewRequest $r, string $template): string`. Endpoints: `POST /api/v1/leads/{lead}/review-request` → `{request: {id,status,url,message}}` (url = `config('app.frontend_url') . '/review/' . token`); `GET /api/v1/leads/{lead}/review-request` → latest request or null. If an open (`sent|opened`) request exists, `POST` returns it instead of a new one; `?renew=1` expires the old and makes a fresh token.

- [ ] **Step 1: Write failing tests** — `test_only_enrolled_leads_can_request_a_review` (422 for `new`/`lost`); `test_primary_staff_is_the_closer_and_other_roles_are_in_staff_ids`; `test_falls_back_to_lead_owner_when_no_closer_and_refuses_when_neither`; `test_second_post_returns_the_same_open_request`; `test_renew_expires_the_old_token_and_issues_a_new_one`; `test_message_fills_customer_staff_and_course`; `test_other_companys_lead_is_404`.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement.** Snapshot the active form's questions into the request; `expires_at = now()->addDays(form.expiry_days)`; token via `Str::random(40)` retried until unique.
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(review): create unique review links for closed leads`.

### Task 4: Public one-time review endpoints

**Files:**
- Create: `backend/app/Modules/Review/Http/Controllers/PublicReviewController.php`
- Modify: `backend/routes/api.php` (public, no auth, `throttle:30,1`)
- Test: `backend/tests/Feature/Review/PublicReviewApiTest.php`

**Interfaces:**
- Consumes: Task 1 rules, Task 3 requests.
- Produces: `GET /api/v1/public/review/{token}` → `{customer_name, course, staff_name, questions}` and marks `opened` (only moves `sent→opened`); `POST /api/v1/public/review/{token}` body `{answers: {key: value}}` → 201; invalid/expired/used → 410 `{message: "This link is no longer valid."}` (same body for unknown token, expired, submitted, other states).

- [ ] **Step 1: Write failing tests** — `test_get_returns_prefilled_names_and_questions_and_marks_opened`; `test_submit_stores_answers_and_overall_and_closes_the_link`; `test_second_submit_is_410_and_only_one_answer_row_exists`; `test_expired_unknown_and_used_tokens_return_identical_410_bodies`; `test_old_questions_are_used_after_the_admin_edits_the_form`; `test_validation_errors_are_per_field_422`.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement.** Submit inside `DB::transaction`: `UPDATE review_requests SET status='submitted', submitted_at=now() WHERE id=? AND status IN ('sent','opened') AND (expires_at IS NULL OR expires_at > now())`; if 0 rows affected return 410; then insert the answer. Never return phone, lead id or other staff.
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(review): public one-time review page API`.

### Task 5: Reviews list, staff summary, not-reviewed, notifications

**Files:**
- Create: `backend/app/Modules/Review/Http/Controllers/ReviewListController.php`
- Modify: `backend/app/Modules/Review/Http/Controllers/PublicReviewController.php` (notify after commit), `backend/routes/api.php`
- Test: `backend/tests/Feature/Review/ReviewListApiTest.php`

**Interfaces:**
- Consumes: `UserNotifier::record(array $userIds, ?int $companyId, string $type, string $title, string $body, array $data)`.
- Produces: `GET /api/v1/reviews` (paginated; admin all, others own; filters `staff_id` (admin only), `rating_max`, `from`, `to`) rows `{id, customer_name, course, staff, overall_rating, answers_with_questions, comment, submitted_at}`; `GET /api/v1/reviews/summary` (admin) → per staff `{staff_id, name, sent, submitted, response_rate, avg_rating, low_count}`; `GET /api/v1/reviews/not-reviewed` (admin) → enrolled leads with no request or only `sent|opened|expired` ones. Notification type `review_received` to primary staff; `review_low` (rating ≤ 2) to owner/admin users.

- [ ] **Step 1: Write failing tests** — `test_staff_sees_only_reviews_they_are_on_and_staff_id_filter_is_ignored`; `test_admin_sees_all_and_can_filter_by_staff`; `test_summary_response_rate_and_average`; `test_not_reviewed_lists_enrolled_leads_without_a_submitted_review`; `test_low_rating_notifies_admins_and_any_review_notifies_primary_staff`.
- [ ] **Step 2: Run** — FAIL.
- [ ] **Step 3: Implement.** Staff scope: `primary_staff_id = me OR JSON_CONTAINS(staff_ids, me)` (use `whereJsonContains`).
- [ ] **Step 4: Run** — PASS.
- [ ] **Step 5: Commit** `feat(review): reviews list, per-staff summary and notifications`.

### Task 6: Web UI

**Files:**
- Modify: `frontend/src/api/index.ts` (add `reviewApi`), `frontend/src/App.tsx` (routes), `frontend/src/pages/leads/LeadDetailPage.tsx` (Request review), sidebar link(s) next to existing Leads/Settings entries
- Create: `frontend/src/pages/reviews/ReviewFormSettingsPage.tsx`, `frontend/src/pages/reviews/ReviewsPage.tsx`, `frontend/src/pages/reviews/PublicReviewPage.tsx`, `frontend/src/components/reviews/StarRating.tsx`

**Interfaces:**
- Consumes: all endpoints from Tasks 2–5.
- Produces: `/settings/review-form` (admin: reorder/add/delete questions, per-question type/required/scale/labels/options, message template with placeholder chips, expiry days, live preview); `/reviews` (staff: "My reviews" + average; admin: tabs All · By staff · Not reviewed); `/review/:token` (public route outside the auth layout, mobile-first, stars, thank-you and "link no longer valid" states); lead detail (enrolled only): "Request review" opens a dialog with the pre-filled editable message, **Copy link**, **Open WhatsApp** (`https://wa.me/<digits>?text=<encoded message>`), status chip sent/opened/submitted, **New link**.

- [ ] **Step 1: Implement** `StarRating` (keyboard accessible, scale 5/10) and `PublicReviewPage`.
- [ ] **Step 2: Implement** `ReviewFormSettingsPage` and `ReviewsPage`; add routes + sidebar entries (settings link admin-only; Reviews link for everyone with the Leads module).
- [ ] **Step 3: Implement** the Request-review dialog on `LeadDetailPage`.
- [ ] **Step 4: Verify** `cd frontend && npx tsc --noEmit -p .` — expect exit 0, no errors.
- [ ] **Step 5: Commit** `feat(review): review form builder, reviews pages, public review page`.

### Task 7: Whole-feature check

- [ ] **Step 1:** `cd backend && php artisan test tests/Unit/ReviewFormRulesTest.php tests/Feature/Review` — all PASS.
- [ ] **Step 2:** `cd backend && php artisan route:list --path=review` shows the company routes and the public ones; `php -l` on new PHP files.
- [ ] **Step 3:** Record in memory that the migration `2027_01_27_000001` is not run on a real DB and mobile is not done.
