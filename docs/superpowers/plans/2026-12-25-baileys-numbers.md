# Baileys Numbers Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans (chosen: inline). Steps use checkbox syntax.

**Goal:** Several Baileys numbers per company (phone-number pairing, card UI, CRUD), with flows, surveys, webhook log and activity log kept per number, plus one-click samples, an instruction drawer and an in-page Test flow simulator.

**Architecture:** New `baileys_numbers` table; `number_id` on flows/surveys/sessions/responses/activity logs; engines resolve the gateway session id from `number_id` (legacy fallback `companies.baileys_session_id`); router/matchers take an optional `$numberId`. Gateway gains pairing-code login.

**Tech Stack:** Laravel/PHPUnit (sqlite in tests), React+TS+Vite, Node Baileys gateway (Jest).

**Spec:** `docs/superpowers/specs/2026-12-25-baileys-numbers-design.md` (extends the Flow Chat Button spec).

## Global Constraints
- Tables/modules/prefixes as in the Flow Chat Button plan (`baileys_*`, `app/Modules/BaileysButtons/`, `v1/baileys/*`, `pages/baileys-buttons/`).
- Number limit default 3 (`companies.baileys_number_limit`); session id `c{companyId}n{numberId}`; phone digits only, 8–15, unique per company.
- Every query company-scoped; a number must belong to the caller's company wherever `number_id` is accepted.
- Existing engine/matcher signatures stay valid (new `$numberId` params are optional, last).
- Do not edit Cloud flow/survey code. Tests first, watched failing.

## Review Focus
- A reply on number A never advances a session/flow/survey of number B (same chat id, same company).
- Deleting a number with an active flow/survey is refused; deleting never touches another company's data.
- Phone already linked to another number of the company → 422; limit reached → 422.
- Existing company with one session keeps working after the migration (backfill) and its flows still trigger.
- Pairing code requested once per socket; reconnect requests again; no phone → QR only.
- Webhook with an unknown session is logged `ignored`, never 500.
- Test-flow simulator never calls the API that sends or creates leads.

---

### Task 1: Gateway pairing code
**Files:** Modify `button-gateway/src/sessions.ts`, `routes.ts`; Test `src/__tests__/sessions.test.ts`, `routes.test.ts`.
**Interfaces:** `SessionManager.start(id: string, phone?: string)`; `Sock.requestPairingCode?(phone: string): Promise<string>`; `status(id)` additionally returns `pairingCode: string | null`; `POST /sessions {id, phone?}`; `GET /sessions/:id` returns `pairingCode`.
- [ ] Tests: `first qr event with a phone requests a pairing code once and exposes it`, `no phone → never requests`, `a new socket after a close requests again`, `route passes phone and returns pairingCode`.
- [ ] Run `npx jest` — new tests FAIL. Implement: on `connection.update` with `qr` and `entry.pairPhone` and no code requested for this socket, `await sock.requestPairingCode(phone)` (catch → log); clear code on open/close. Run — PASS; `npm run build`. Commit in gateway repo.

### Task 2: Migration and models
**Files:** Create `database/migrations/2027_01_14_000001_create_baileys_numbers.php`, `Models/BaileysNumber.php`, `Models/BaileysWebhookLog.php`; Test `tests/Feature/BaileysButtons/NumbersSchemaTest.php`; modify `BaileysTestCase` to run both migrations.
**Interfaces:** `baileys_numbers`(id, company_id, label, phone, session_id unique, timestamps); `number_id` nullable indexed on `baileys_flows`, `baileys_surveys`, `baileys_flow_sessions`, `baileys_survey_responses`, `baileys_activity_logs`; `baileys_webhook_logs`(id, company_id, number_id nullable, session, type, chat_id nullable, outcome `handled|ignored|failed`, detail, payload json, created_at); `companies.baileys_number_limit`. Backfill: each company with `baileys_session_id` gets a "Main number" row (session_id = that id) and its flows/surveys/sessions/responses/activity get that `number_id`.
- [ ] Tests: tables/columns exist; backfill (run migration `down()` then insert company+flow, `up()`, assert number row and `flow.number_id`). FAIL → implement → PASS → commit.

### Task 3: Numbers CRUD API
**Files:** Create `Http/Controllers/NumberController.php`; modify `Routes/api.php`, `app/Modules/Flow/Support/BaileysGatewayClient.php` (`startSession(string $id, ?string $phone = null)`); Test `NumbersApiTest.php`.
**Interfaces:** `GET numbers` (each: id,label,phone,session_id,state,qr,pairing_code,name,flows_count,surveys_count; syncs `phone` from gateway when open), `POST numbers {label, phone}`, `GET numbers/{id}`, `PUT numbers/{id} {label}`, `POST numbers/{id}/reconnect`, `DELETE numbers/{id}`; `PUT admin/companies/{company}/number-limit {limit}` (superadmin). view/manage permissions as flows. Logs `number.created|updated|deleted|reconnected` via `ActivityLogger` (extended in Task 4).
- [ ] Tests: create returns pairing (gateway faked) and session id `c{cid}n{id}`; duplicate phone 422; limit 3 → 4th 422; other company's number 404; delete refused with active flow, allowed otherwise and removes draft flows; rename; reconnect.
- [ ] FAIL → implement → PASS → commit.

### Task 4: `number_id` on flows, surveys, activity, session check
**Files:** Modify `FlowController`, `SurveyController`, `ActivityController`, `ActivityLogger`, `SessionCheck`, `Models`; Test additions to `FlowCrudTest`, `SurveyTest`, `ActivityLogTest`.
**Interfaces:** `ActivityLogger::log(..., ?int $userId = null, ?int $numberId = null)`; `SessionCheck::isOpen(int $companyId, ?int $numberId = null)`; flows/surveys `POST` require `number_id` (must belong to company, else 422), `GET flows|surveys?number_id=` filters; activity `?number_id=`; activate checks that number's session.
- [ ] Tests: create without number_id 422; foreign number 422; list filter; activity filter + number_id stored; activation uses the flow's number session. FAIL → implement (keep legacy: null number_id still works) → PASS → commit.

### Task 5: Engines and router per number
**Files:** Modify `ButtonFlowEngine`, `SurveyRunner`, `BaileysInboundRouter`, `BaileysFlowSession`/`BaileysSurveyResponse` creation; Test additions to `FlowEngineTest`, `SurveyTest`, `InboundRouterTest`.
**Interfaces:** `matchTrigger(int $companyId, string $text, ?int $numberId = null)` (both engines); `route(Company $c, string $chatId, ?string $buttonId, string $text, string $messageId, ?int $numberId = null): bool`; sends use `BaileysNumber::find($number_id)->session_id`, falling back to `$c->baileys_session_id`; sessions/responses store `number_id`; dedupe/lock keys include the number id.
- [ ] Tests: two numbers, same chat, same keyword → each starts its own flow and uses its own session id in the gateway URL; a reply on number B does not advance number A's session; trigger of A's flow typed to B is not matched; legacy (no numbers) tests unchanged. FAIL → implement → PASS → commit.

### Task 6: Webhook by number and webhook log
**Files:** Modify `BaileysWebhookController`; create `Http/Controllers/WebhookLogController.php`; Routes; Test `WebhookLogTest.php`, existing webhook tests.
**Interfaces:** controller resolves `BaileysNumber` by `session` (legacy fallback: company by `baileys_session_id`), passes `$number?->id` to the router, writes one `baileys_webhook_logs` row per request (`handled` when the router claimed it, `ignored` with reason otherwise, `failed` if it threw — then rethrows); `GET v1/baileys/webhook-log?number_id=&outcome=&page=` (25/page, company-scoped, `flow_builder.view`).
- [ ] Tests: handled event logged with number; unknown session logged `ignored` and 200; bad signature not logged; endpoint scoped + filtered; exception logged `failed`. FAIL → implement → PASS → commit.

### Task 7: Sample flows
**Files:** Create `Services/SampleFlows.php`; add `FlowController::seedSamples`; route `POST flows/seed-samples {number_id}`; Test `SampleFlowsTest.php`.
**Interfaces:** `SampleFlows::create(int $companyId, int $numberId): array` creates three draft flows with nodes — "Sample – Support Menu" (button, 3 text options, keyword `sample support`), "Sample – Product Menu" (list, 4 rows, `sample menu`), "Sample – Ask Name" (capture `name` → thank-you text, `sample name`); skips ones whose name already exists for that number; returns created flows; logs `flow.created` each.
- [ ] Tests: creates 3 with correct node counts/types and within caps; second call creates none; number must belong to company. FAIL → implement → PASS → commit.

### Task 8: Frontend — API, number selector, Numbers page
**Files:** Modify `api/index.ts` (`baileysButtonsApi.numbers.*`, `.webhookLog`, `.flows.seedSamples`, number_id params); create `pages/baileys-buttons/useBbNumber.ts`, `NumberSelector.tsx`; rewrite `ButtonNumberPage.tsx`.
**Interfaces:** `useBbNumber(): { numbers: BbNumber[]; current: BbNumber | null; setCurrentId(id: number | null): void; reload(): void }` (selection kept in localStorage inside try/catch); `<NumberSelector allowAll?: boolean />`. Numbers page: cards (number, label, name, status badge; Rename, Reconnect, Delete), "Add number" modal (label + phone → shows pairing code / QR with 3s polling and "New code"), limit hint.
- [ ] Implement; `npx tsc --noEmit` 0 errors; `npm run build`. Commit.

### Task 9: Frontend — per-number pages, webhook log, menu
**Files:** Modify `FlowsPage`, `SurveysPage`, `ActivityLogPage`, `FlowCanvasPage` (pass/show number), `App.tsx`, `ChannelsMenu.tsx`; create `WebhookLogPage.tsx`.
- [ ] Pages use `NumberSelector` and send/filter by `number_id`; create requires a connected number; Activity log shows a number column and "All numbers"; Webhook Log page (filters: number, outcome); menu item "Webhook Log" and route `/wa-chat/flow-button/webhook-log`. tsc + build. Commit.

### Task 10: Instruction drawer and sample button
**Files:** Create `pages/baileys-buttons/InstructionsDrawer.tsx`; modify `FlowsPage`, `FlowCanvasPage`.
- [ ] "📖 How it works" opens the drawer (step types, limits 3/10/30, https media, keywords, ask-step answers, numbers and logs); Flows page "✨ Create sample flows" calls `seedSamples` for the selected number and reloads. tsc + build. Commit.

### Task 11: Test flow simulator
**Files:** Create `pages/baileys-buttons/testFlow.ts` (pure), `TestFlowModal.tsx`; modify `FlowCanvasPage`.
**Interfaces:** `startTest(nodes: BbNode[]): TestState`; `stepTest(state: TestState, nodes: BbNode[], input: { replyId?: string; text?: string }): TestState`, where `TestState = { messages: TestMessage[]; awaiting: 'choice' | 'text' | 'delay' | null; options: {id: string; title: string}[]; vars: Record<string,string>; done: boolean; cursor: number | null }`; delay is skipped by a "Skip wait" button (`input.skip`). No API calls.
- [ ] Verify the pure functions with a scripted run (`node --experimental-strip-types` if available, else compile with tsc to a temp dir): button flow reply path, typed text re-offers options, capture stores var, delay skip, end → done. Then tsc + build. Commit.

### Task 12: Whole-feature verification and review
- [ ] Backend `php artisan test --filter="BaileysButtons|BaileysWebhookTest"`, gateway `npx jest && npm run build`, frontend `npx tsc --noEmit && npm run build`, `php artisan migrate --pretend` on the new migration; dispatch one fresh whole-branch review with the Review Focus; fix Critical/Important with failing tests first; merge to `main` and push (user asked for this each time); report what was not exercised.
