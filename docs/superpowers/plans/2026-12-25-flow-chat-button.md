# Flow Chat Button Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A separate Baileys-based flow builder, survey forms and activity log under WA Chat → Flow Chat Button, on their own `baileys_*` tables and their own backend module.

**Architecture:** New Laravel module `app/Modules/BaileysButtons/` (own provider, routes, models, services) plus a new frontend folder `pages/baileys-buttons/`. Flows/surveys are stored and run entirely in the new tables; the only edits to existing code are the gateway (forward typed text, send media), one routing hook in `BaileysWebhookController`, and sidebar/route wiring. Messages are sent with the existing `BaileysGatewayClient`.

**Tech Stack:** Laravel (PHPUnit, Horizon queues), React + TypeScript + Vite, Node/TypeScript Baileys gateway (Jest).

**Spec:** `docs/superpowers/specs/2026-12-25-flow-chat-button-design.md`

## Global Constraints
- All new tables prefixed `baileys_`; module `app/Modules/BaileysButtons/`; API prefix `api/v1/baileys/*`; frontend folder `src/pages/baileys-buttons/`.
- Node types allowed: `text`, `button`, `list`, `media`, `delay`, `capture` — nothing else.
- Default node cap 30 per flow, override `companies.baileys_node_limit` (nullable).
- Button node: max 3 children (reply buttons). List node: max 10 children (rows).
- Do **not** edit Cloud flow/survey tables, controllers or pages. Permissions reuse `flow_builder.view` / `flow_builder.manage` (no new keys).
- Every query is scoped by `company_id`; ignore group chats (`@g.us`).
- Deliberate departure from the spec: spec says the module reuses `FlowMessageBuilder`; it is typed to the Cloud `FlowNode` model, so this plan adds a small `BaileysMessageBuilder` instead (only `BaileysGatewayClient` is reused).

## Review Focus
- Duplicate webhook delivery of the same `messageId` must not advance a flow/survey twice.
- A typed message while a button/list is awaited re-sends the options instead of breaking the session.
- A reply for chat X must only ever touch company X's sessions (cross-company isolation).
- Invalid survey answer (letters for a number, out-of-range choice) is re-asked, not stored.
- Activating a flow or survey with no open Baileys session fails with a clear 422.
- Exactly 30 nodes is allowed, the 31st is rejected; a Cloud-only type (`template`) is rejected.
- A `delay` node survives a queue worker restart (delayed job, state in DB).
- Gateway restart mid-survey resumes at the stored question.

## File Structure
Backend (`backend/`):
- `database/migrations/2027_01_13_000001_create_baileys_buttons_tables.php` — all tables + `companies.baileys_node_limit`
- `app/Modules/BaileysButtons/BaileysButtonsServiceProvider.php` — loads routes; registered in `bootstrap/app.php` provider list (next to `FlowServiceProvider`)
- `Models/` `BaileysFlow, BaileysNode, BaileysFlowSession, BaileysSurvey, BaileysSurveyQuestion, BaileysSurveyResponse, BaileysSurveyAnswer, BaileysActivityLog`
- `Services/ActivityLogger.php`, `Services/BaileysMessageBuilder.php`, `Services/ButtonFlowEngine.php`, `Services/SurveyRunner.php`, `Services/BaileysInboundRouter.php`
- `Http/Controllers/` `FlowController, NodeController, SurveyController, ActivityController`
- `Jobs/ContinueAfterDelay.php`
- `Routes/api.php`
- Modify: `app/Modules/Webhook/Http/Controllers/BaileysWebhookController.php`
- Tests: `tests/Feature/BaileysButtons/*`

Gateway (`button-gateway/`): modify `src/inbound.ts`, `src/main.ts`, `src/app.ts`/routes, tests in `src/__tests__/`.

Frontend (`frontend/src/`): `pages/baileys-buttons/{ButtonNumberPage→moved, FlowsPage, FlowCanvasPage, SurveysPage, SurveyResponsesModal, ActivityLogPage}.tsx`, `api/index.ts` (`baileysButtonsApi`), `App.tsx`, `components/layout/sidebar/ChannelsMenu.tsx`.

---

### Task 1: Gateway forwards typed text and sends media

**Files:**
- Modify: `button-gateway/src/inbound.ts`, `button-gateway/src/main.ts`, the router file that defines `/sessions/:id/send/text` (find with `grep -rn "send/text" src`)
- Test: `button-gateway/src/__tests__/inbound.test.ts`, `routes.test.ts`

**Interfaces:**
- Produces: `extractText(session: string, msg: any): { chatId: string; messageId: string; text: string } | null` (null for own messages, group chats `@g.us`, empty text, or text already matched by `extractReply`); webhook event `{ type: 'text', session, chatId, messageId, text }`; route `POST /sessions/:id/send/media` body `{ to: string, type: 'image'|'video'|'document', url: string, caption?: string }` → `{ ok: true, messageId }`.

- [ ] **Step 1: Write failing tests** — in `inbound.test.ts`: `extractText returns text for a plain conversation`, `extractText returns null for fromMe`, `extractText returns null for @g.us`, `extractText returns null when the text matches a pending numbered option` (use `remember` from `./pending` then assert `extractReply` hit and `extractText` null). In `routes.test.ts`: `POST send/media with a valid key calls sock.sendMessage with {image:{url},caption}`; `without key → 401`.
- [ ] **Step 2:** Run `cd button-gateway && npx jest` — expect the new tests FAIL.
- [ ] **Step 3: Implement** `extractText` in `inbound.ts`; in `main.ts` the `onEvent` handler: if `extractReply` is null, call `extractText` and `hook({ type:'text', session, ...t })`. Add the `send/media` route mapping `type` to the Baileys content key (`image`/`video`/`document` with `mimetype` `application/octet-stream` + `fileName` for documents).
- [ ] **Step 4:** `npx jest && npm run build` — all pass, build clean.
- [ ] **Step 5: Commit** in the `button-gateway` repo: `feat: forward typed text, send media`.

### Task 2: Migration and models

**Files:**
- Create: `backend/database/migrations/2027_01_13_000001_create_baileys_buttons_tables.php`, the eight models under `app/Modules/BaileysButtons/Models/`
- Test: `backend/tests/Feature/BaileysButtons/SchemaTest.php`, base class `tests/Feature/BaileysButtons/BaileysTestCase.php`

**Interfaces:**
- Produces tables/columns:
  - `baileys_flows`(id, company_id, name, trigger_keywords json, status `draft|active`, timestamps)
  - `baileys_nodes`(id, flow_id, parent_id nullable, type, title, message text, reply_id, media_type nullable, media_url nullable, delay_seconds nullable, capture_key nullable, sort_order)
  - `baileys_flow_sessions`(id, company_id, flow_id, chat_id, node_id nullable, vars json, state `waiting|done`, last_message_id nullable, timestamps; unique company_id+chat_id for `waiting`)
  - `baileys_surveys`(id, company_id, name, trigger_keywords json, thank_you, status, timestamps), `baileys_survey_questions`(id, survey_id, key, text, type `text|number|choice`, options json, required bool, sort_order), `baileys_survey_responses`(id, company_id, survey_id, chat_id, phone, state `waiting|done`, current_question_id nullable, last_message_id nullable, timestamps), `baileys_survey_answers`(id, response_id, question_id, value)
  - `baileys_activity_logs`(id, company_id, user_id nullable, type, summary, subject_type nullable, subject_id nullable, meta json, created_at)
  - `companies.baileys_node_limit` (unsigned int nullable)
- `BaileysTestCase` (extends `Tests\TestCase`) creates minimal `companies` and `users` tables as `BaileysWebhookTest` does, then runs the new migration with `(require $path)->up()`; helper `makeCompany(array $attrs = []): Company`.
- Models use `$guarded = []`, JSON casts, `BaileysFlow::nodes()`, `BaileysNode::children()` (ordered by `sort_order`), relations needed by later tasks.

- [ ] **Step 1:** Write `SchemaTest::test_all_baileys_tables_and_company_limit_column_exist` asserting `Schema::hasTable` for each table and `Schema::hasColumn('companies','baileys_node_limit')`, plus `test_children_are_ordered_by_sort_order`.
- [ ] **Step 2:** Run `php artisan test --filter=SchemaTest` — FAIL.
- [ ] **Step 3:** Implement migration (with a working `down()`), models, base test class.
- [ ] **Step 4:** Same command — PASS.
- [ ] **Step 5:** Commit `feat(baileys-buttons): tables and models`.

### Task 3: Module provider, ActivityLogger and activity endpoint

**Files:**
- Create: `BaileysButtonsServiceProvider.php`, `Services/ActivityLogger.php`, `Http/Controllers/ActivityController.php`, `Routes/api.php`
- Modify: `bootstrap/app.php` (register provider)
- Test: `tests/Feature/BaileysButtons/ActivityLogTest.php`

**Interfaces:**
- Produces: `ActivityLogger::log(int $companyId, string $type, string $summary, ?\Illuminate\Database\Eloquent\Model $subject = null, array $meta = [], ?int $userId = null): void` (types used across the plan: `flow.created|updated|deleted|activated|deactivated`, `node.created|updated|deleted`, `survey.created|updated|deleted|activated`, `survey.completed`, `session.connected|disconnected`, `channel.switched`, `reply.received`, `send.failed`); route `GET /api/v1/baileys/activity?type=&from=&to=&page=` (paginated 25, newest first, company-scoped, middleware `jwt.auth`, `company.active`, `permission:flow_builder.view`). All routes of this module live in `Routes/api.php` under prefix `v1/baileys`.

- [ ] **Step 1:** Tests: `test_log_writes_a_row`, `test_endpoint_returns_only_own_company_rows_newest_first`, `test_type_and_date_filters`.
- [ ] **Step 2:** Run `--filter=ActivityLogTest` — FAIL.
- [ ] **Step 3:** Implement. Existing `v1/baileys` session routes in `routes/api.php` stay where they are.
- [ ] **Step 4:** PASS.
- [ ] **Step 5:** Commit `feat(baileys-buttons): activity log`.

### Task 4: Flow and node CRUD with whitelist and cap

**Files:**
- Create: `Http/Controllers/FlowController.php`, `Http/Controllers/NodeController.php`
- Modify: `Routes/api.php`
- Test: `tests/Feature/BaileysButtons/FlowCrudTest.php`

**Interfaces:**
- Consumes: `ActivityLogger::log`.
- Produces routes (all `permission:flow_builder.view` for GET, `flow_builder.manage` otherwise): `GET|POST flows`, `GET|PUT|DELETE flows/{id}`, `POST flows/{id}/activate|deactivate`, `GET|POST flows/{id}/nodes`, `PUT|DELETE flows/{id}/nodes/{nodeId}`. `NodeController::store` returns 422 `{message}` for: type outside the whitelist, parent already at its child max (3 button / 10 list), flow already at `companies.baileys_node_limit ?? 30` nodes. Activate returns 422 "Connect a Baileys number first." unless the company's session state is `open` (ask `BaileysGatewayClient::session($company->baileys_session_id)['state']`). Every write calls `ActivityLogger`.
- Superadmin cap: add `PUT v1/baileys/admin/companies/{company}/node-limit` body `{limit:int|null}` inside the same superadmin middleware group the existing superadmin company routes use (`grep -n superadmin routes/api.php`), logged.

- [ ] **Step 1:** Tests: `test_creates_and_lists_only_own_flows`, `test_node_type_template_is_rejected`, `test_31st_node_rejected_30th_allowed`, `test_company_override_limit_applies`, `test_fourth_button_child_rejected`, `test_activate_requires_open_session` (fake the gateway with `Http::fake`), `test_writes_are_logged`.
- [ ] **Step 2:** Run `--filter=FlowCrudTest` — FAIL.
- [ ] **Step 3:** Implement. Authenticate in tests exactly as an existing controller test does (see `tests/Feature/FlowBuilderTriggerKeywordsTest.php`).
- [ ] **Step 4:** PASS.
- [ ] **Step 5:** Commit `feat(baileys-buttons): flow and node api`.

### Task 5: BaileysMessageBuilder

**Files:**
- Create: `Services/BaileysMessageBuilder.php`
- Test: `tests/Feature/BaileysButtons/MessageBuilderTest.php` (plain `PHPUnit` unit style, no DB)

**Interfaces:**
- Produces: `build(BaileysNode $node, \Illuminate\Support\Collection $children, string $to): array` returning a list of Cloud-style payloads, as the gateway's `interactive` endpoint expects (copy the payload shape from `FlowMessageBuilder::replyButtons`/`listMessage` output): `text`/`capture`/`delay`-less → `['messaging_product'=>'whatsapp','to'=>$to,'type'=>'text','text'=>['body'=>…]]`; `button` → `type=interactive`, `interactive.type=button`, one reply per child (`id=child.reply_id`, `title` truncated to 20); `list` → `interactive.type=list`, rows (`title` truncated to 24); `media` → `['kind'=>'media', 'to','type','url','caption']` (sent via the media route, not interactive).

- [ ] **Step 1:** Tests: `test_button_node_makes_reply_buttons_with_child_reply_ids`, `test_button_titles_truncated_to_20`, `test_list_node_makes_rows_up_to_10`, `test_text_node_is_plain_text`, `test_media_node_returns_media_descriptor`, `test_empty_message_falls_back_to_please_choose_an_option`.
- [ ] **Step 2:** Run — FAIL. **Step 3:** Implement. **Step 4:** PASS. **Step 5:** Commit `feat(baileys-buttons): message builder`.

### Task 6: ButtonFlowEngine

**Files:**
- Create: `Services/ButtonFlowEngine.php`, `Jobs/ContinueAfterDelay.php`
- Modify: `app/Modules/Flow/Support/BaileysGatewayClient.php` (add `sendMedia(string $sessionId, string $to, string $type, string $url, ?string $caption): array` posting to `/sessions/{id}/send/media`, same result shape as `sendText`)
- Test: `tests/Feature/BaileysButtons/FlowEngineTest.php`

**Interfaces:**
- Consumes: `BaileysMessageBuilder::build`, `BaileysGatewayClient`, `ActivityLogger::log`.
- Produces:
  - `matchTrigger(int $companyId, string $text): ?BaileysFlow` (active flows only; case-insensitive exact match against `trigger_keywords`)
  - `start(Company $c, BaileysFlow $flow, string $chatId): void` — creates a `waiting` session at the first root node (lowest `sort_order`, `parent_id` null) and runs it
  - `continue(Company $c, BaileysFlowSession $s, ?string $replyId, string $text, string $messageId): void`
  - Run rules per node: `text`/`media` send then advance to first child if any else finish; `button`/`list` send options then wait; `delay` dispatches `ContinueAfterDelay` with `->delay(seconds)` then advance; `capture` sends the prompt, the next typed text is stored in `session.vars[capture_key]` then advance to first child. On `continue`: if `$messageId === last_message_id` do nothing; for button/list nodes the child whose `reply_id` matches is next; no match → resend the options. A failed gateway send logs `send.failed` and ends the session.

- [ ] **Step 1:** Tests (gateway faked with `Http::fake`): `test_trigger_matches_active_flow_only`, `test_start_sends_root_buttons_and_waits`, `test_reply_advances_to_the_chosen_child`, `test_typed_text_resends_options`, `test_duplicate_message_id_is_ignored`, `test_capture_stores_variable_and_advances`, `test_delay_node_dispatches_delayed_job` (`Queue::fake`), `test_end_of_branch_marks_session_done`, `test_failed_send_logs_and_ends`.
- [ ] **Step 2:** Run `--filter=FlowEngineTest` — FAIL. **Step 3:** Implement. **Step 4:** PASS. **Step 5:** Commit `feat(baileys-buttons): flow engine`.

### Task 7: Survey CRUD, runner and responses

**Files:**
- Create: `Http/Controllers/SurveyController.php`, `Services/SurveyRunner.php`
- Modify: `Routes/api.php`
- Test: `tests/Feature/BaileysButtons/SurveyTest.php`

**Interfaces:**
- Produces routes (view/manage permissions as in Task 4): `GET|POST surveys`, `GET|PUT|DELETE surveys/{id}` (questions saved with the survey as an ordered array `[{key,text,type,options?,required}]`, `key` unique within the survey), `POST surveys/{id}/activate|deactivate` (same open-session rule), `GET surveys/{id}/responses` (answers keyed by question key, paginated).
- `SurveyRunner::matchTrigger(int $companyId, string $text): ?BaileysSurvey`; `start(Company $c, BaileysSurvey $s, string $chatId): void` (sends question 1); `answer(Company $c, BaileysSurveyResponse $r, ?string $replyId, string $text, string $messageId): void`. Rules: `choice` questions go out as buttons (≤3 options) or list (≤10) via `BaileysMessageBuilder`-shaped payloads, answer = reply id/title; `number` must parse as numeric else re-ask with "Please send a number."; `text` accepts any non-empty text; required questions can't be empty; duplicate `messageId` ignored; after the last question send `thank_you`, mark `done`, log `survey.completed`.

- [ ] **Step 1:** Tests: `test_duplicate_question_keys_rejected`, `test_start_sends_first_question`, `test_choice_answer_by_button_stored`, `test_invalid_number_is_reasked_not_stored`, `test_completion_sends_thank_you_and_logs`, `test_responses_endpoint_company_scoped`, `test_resume_after_restart_uses_stored_current_question` (build the runner fresh, continue from DB state).
- [ ] **Step 2:** FAIL. **Step 3:** Implement. **Step 4:** PASS. **Step 5:** Commit `feat(baileys-buttons): surveys`.

### Task 8: Inbound routing hook

**Files:**
- Create: `Services/BaileysInboundRouter.php`
- Modify: `app/Modules/Webhook/Http/Controllers/BaileysWebhookController.php`
- Test: `tests/Feature/BaileysButtons/InboundRouterTest.php`; extend `tests/Feature/BaileysWebhookTest.php` only to assert nothing changed for non-matching input

**Interfaces:**
- Produces: `BaileysInboundRouter::route(Company $c, string $chatId, ?string $buttonId, string $text, string $messageId): bool` — true when consumed. Order: (1) waiting survey response for this chat → `SurveyRunner::answer`; (2) waiting flow session → `ButtonFlowEngine::continue`; (3) `ButtonFlowEngine::matchTrigger`; (4) `SurveyRunner::matchTrigger`; else false. Ignores `@g.us`. Logs `reply.received` when consumed.
- Controller change: the company lookup no longer requires `wa_channel = 'baileys'` only for the button-reply path as before; for `type=text` events it looks up the company by `baileys_session_id` and calls the router, returning ok if consumed, ok/ignored otherwise (typed text never reaches the Cloud `handleInbound`). For `type=reply` events it calls the router first and falls through to the existing `handleInbound` when it returns false.

- [ ] **Step 1:** Tests: `test_waiting_survey_takes_priority_over_flow_session`, `test_trigger_text_starts_flow`, `test_unmatched_text_returns_false`, `test_group_chat_ignored`, `test_other_company_session_not_touched`, `test_webhook_reply_not_consumed_still_reaches_cloud_flow` (existing behaviour).
- [ ] **Step 2:** Run `--filter="InboundRouterTest|BaileysWebhookTest"` — FAIL. **Step 3:** Implement. **Step 4:** PASS (existing 4 webhook tests still pass). **Step 5:** Commit `feat(baileys-buttons): route inbound to flows and surveys`.

### Task 9: Session actions logged

**Files:**
- Modify: `app/Modules/Flow/Http/Controllers/BaileysSessionController.php` (add `ActivityLogger::log` for `session.connected`, `session.disconnected`, `channel.switched`)
- Test: `tests/Feature/BaileysButtons/SessionActivityTest.php`

- [ ] **Step 1:** Test: `test_connect_disconnect_and_channel_switch_write_activity_rows` (gateway faked). **Step 2:** FAIL. **Step 3:** Implement (one line per action, no behavior change). **Step 4:** PASS. **Step 5:** Commit `feat(baileys-buttons): log session actions`.

### Task 10: Frontend API, sidebar and routes

**Files:**
- Modify: `frontend/src/api/index.ts` (add `baileysButtonsApi`), `frontend/src/App.tsx`, `frontend/src/components/layout/sidebar/ChannelsMenu.tsx`
- Move: `pages/wa-cloud/BaileysButtonsPage.tsx` → `pages/baileys-buttons/ButtonNumberPage.tsx` (update the import in `App.tsx`)

**Interfaces:**
- Produces: `baileysButtonsApi` with `flows.{list,create,get,update,remove,activate,deactivate}`, `nodes.{list,create,update,remove}(flowId,…)`, `surveys.{list,create,get,update,remove,activate,deactivate,responses}`, `activity(params)`, `setNodeLimit(companyId, limit)`; routes `/wa-chat/flow-button/{number,flows,flows/:id,surveys,activity}`; `<Navigate>` from `/wa-cloud/baileys-buttons` to `/wa-chat/flow-button/number`; in `ChannelsMenu.tsx` under the WA Chat `Accordion` a nested group "Flow Chat Button" (use the same `NestedAccordion` pattern as `MarketingNav.tsx`, `basePaths={['/wa-chat/flow-button']}`) with links Button Number, Flow Builder, Survey Forms, Activity Log; remove the "Button Number" link from the WA Cloud accordion.

- [ ] **Step 1:** Make the changes. **Step 2:** `cd frontend && npx tsc --noEmit` — expect no new errors. **Step 3:** `npm run build` — success. **Step 4:** Commit `feat(baileys-buttons): menu, routes, api client`.

### Task 11: Flows list and canvas pages

**Files:**
- Create: `pages/baileys-buttons/FlowsPage.tsx` (list, create, rename, trigger keywords, activate toggle), `pages/baileys-buttons/FlowCanvasPage.tsx` (node tree editor)
- Modify: `App.tsx` (routes from Task 10 point here)

**Interfaces:**
- Consumes: `baileysButtonsApi.flows.*`, `.nodes.*`. The canvas shows the node tree (parent → children), an "Add node" menu limited to the six allowed types, a counter "n / limit nodes" (limit from the list response), inline editor with the fields per type (`message`, `title`/`reply_id` for children, `media_url`+`media_type`, `delay_seconds`, `capture_key`), and shows the server's 422 message in a toast. Follow the visual style of `pages/flow/FlowCanvasPage.tsx` (read it first; copy patterns, not code).

- [ ] **Step 1:** Implement. **Step 2:** `npx tsc --noEmit` clean. **Step 3:** Manual check with `npm run dev`: create flow, add button node with 3 children, 4th child shows the server error, counter updates. Say so plainly if you could not run it. **Step 4:** Commit `feat(baileys-buttons): flows pages`.

### Task 12: Surveys and activity log pages

**Files:**
- Create: `pages/baileys-buttons/SurveysPage.tsx` (list + question editor modal + activate), `pages/baileys-buttons/SurveyResponsesModal.tsx`, `pages/baileys-buttons/ActivityLogPage.tsx` (table, type filter, date range, pagination; model on `pages/wa-cloud/WaCloudAuditLogPage.tsx`)

- [ ] **Step 1:** Implement. **Step 2:** `npx tsc --noEmit` clean, `npm run build` success. **Step 3:** Manual check as in Task 11 for a 3-question survey and the log filter. **Step 4:** Commit `feat(baileys-buttons): surveys and activity pages`.

### Task 13: Whole-feature verification

- [ ] **Step 1:** `cd backend && php artisan test --filter="BaileysButtons|BaileysWebhookTest"` — all pass.
- [ ] **Step 2:** `cd button-gateway && npx jest && npm run build`; `cd frontend && npx tsc --noEmit && npm run build`.
- [ ] **Step 3:** `php artisan migrate --pretend` shows only the new migration's statements. Do **not** run it on the production DB; record in the final report that the migration and the gateway/Laravel deploy (pull, `npm run build`, `pm2 restart baileys-gateway`, `php artisan migrate`, restart `teamzo-horizon`) are still to be run.
- [ ] **Step 4:** Report honestly what was and was not exercised (no real phone, no real DB).
