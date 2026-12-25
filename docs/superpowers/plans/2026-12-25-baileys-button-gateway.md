# Baileys Button Gateway Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A new multi-company Baileys service (`button-gateway/`) that sends button/list messages from a normal WhatsApp number, driven by Teamzo's existing flow builder over HTTP + webhook.

**Architecture:** Express+TypeScript service holds one Baileys socket per session (file auth state). It accepts the same Cloud-style interactive payloads `FlowMessageBuilder` already produces, sends them natively or as numbered text, and posts replies to Laravel (HMAC-signed). Laravel gets a thin client + a channel switch in `WebhookService::dispatch` + an inbound controller.

**Tech Stack:** Node 22, TypeScript, Express, @whiskeysockets/baileys 7.0.0-rc14 (same pin as `backend-node`), Jest; Laravel (PHPUnit).

**Spec:** `docs/superpowers/specs/2026-12-25-baileys-button-gateway-design.md`

## Global Constraints
- Gateway API auth: header `X-API-Key` == env `GATEWAY_API_KEY`; webhook signed `X-Signature: sha256=<hmac of raw body, key GATEWAY_WEBHOOK_SECRET>`.
- Reply buttons <= 3 (title <= 20 chars); list rows <= 10 (title <= 24 chars).
- Fallback text format: `1. Title` per line; reply "1" or the title maps to that option's id.
- Baileys pinned `7.0.0-rc14`. Auth state under `data/sessions/<sessionId>/`.
- Nothing here is verified against real phones; report that in the final summary.

## Review Focus
- Button/list send fails or recipient can't render → response says `mode: "text"` (never reports native when fallback used).
- Numbered reply with whitespace/case/emoji ("1 ", "TODAY") still maps; unrelated text does not.
- Webhook with bad/missing signature rejected by Laravel; replayed duplicate messageId ignored.
- Session restart restores from disk without new QR; logged-out (401) clears auth and reports `logged_out`.
- More than 3 reply buttons given to buttons endpoint → rejected 422, not truncated silently.

---

### Task 1: Scaffold, config, auth, health
**Files:** Create `button-gateway/{package.json,tsconfig.json,jest.config.js,.env.example,src/config.ts,src/app.ts,src/main.ts,src/auth.ts,src/__tests__/auth.test.ts}`
**Interfaces:** Produces `createApp(deps: {sessions: SessionManager}): Express`, `config` (`port, apiKey, webhookUrl, webhookSecret, dataDir`), `requireApiKey` middleware.
- [ ] Write `auth.test.ts`: no key → 401; wrong key → 401; right key on `GET /health` → 200 `{ok:true}` (`/health` itself is open; `/sessions` needs key).
- [ ] Run `npx jest` → FAIL.
- [ ] Implement scaffold; `npm i express @whiskeysockets/baileys@7.0.0-rc14 pino qrcode` + dev deps.
- [ ] `npx jest` → PASS. Commit `feat(button-gateway): scaffold + api key auth`.

### Task 2: Payload mapper (pure)
**Files:** Create `src/mapper.ts`, `src/__tests__/mapper.test.ts`
**Interfaces:** Produces
`type Option = {id:string; title:string; description?:string}`;
`parseCloudInteractive(payload): {kind:'buttons'|'list'|'text'; body:string; footer?:string; listButton?:string; options:Option[]}`;
`toNumberedText(p): string`; `matchReply(text:string, options:Option[]): Option|null`.
- [ ] Tests (use real shapes from `FlowMessageBuilder`: `interactive.type=button` w/ `action.buttons[].reply{id,title}`; `type=list` w/ `action.sections[].rows[]`): parse both; >3 buttons throws `TooManyButtons`; `toNumberedText` gives body + `\n1. Today\n2. Tomorrow`; `matchReply("2 ")`→Tomorrow, `matchReply("TODAY")`→Today, `matchReply("hello")`→null.
- [ ] Run → FAIL; implement; run → PASS. Commit.

### Task 3: Session manager
**Files:** Create `src/sessions.ts`, `src/__tests__/sessions.test.ts`
**Interfaces:** Produces `class SessionManager { start(id): Promise<void>; status(id): {state:'qr'|'connecting'|'open'|'logged_out'|'none'; qr?:string}; stop(id); remove(id); list(); socket(id): WASocket|undefined; onEvent(cb) }`, with `makeSocket` injectable for tests.
- [ ] Tests with a fake socket factory: start→emits qr→status `qr`; connection open→`open`; close code 401→`logged_out` and auth dir removed; other close→reconnects once with backoff; `startAll()` restarts every dir in `dataDir/sessions`.
- [ ] Run → FAIL; implement using `useMultiFileAuthState`; run → PASS. Commit.

### Task 4: Session + send routes
**Files:** Create `src/routes.ts`, `src/sender.ts`, tests `src/__tests__/{routes,sender}.test.ts`
**Interfaces:** Consumes Tasks 2–3. Produces routes: `POST /sessions {id}`, `GET /sessions`, `GET /sessions/:id` (status+qr data-URL), `DELETE /sessions/:id`, `POST /sessions/:id/send/text {to,text}`, `POST /sessions/:id/send/interactive {to, payload}` → `{ok, messageId, mode:'native'|'text'}`; `sendInteractive(sock, to, parsed, opts:{allowFallback:boolean}): Promise<{messageId:string; mode:'native'|'text'}>`.
- [ ] Tests (fake socket): native send throwing → falls back to numbered text and returns `mode:'text'`; native ok → `mode:'native'`; session not `open` → 409; bad payload (>3 buttons) → 422; `to` digits get `@s.whatsapp.net`.
- [ ] Run → FAIL. Implement native via `sock.sendMessage(jid,{text, footer, buttons:[{buttonId,buttonText:{displayText},type:1}], headerType:1})` for buttons and `{text, footer, buttonText, sections}` for lists; builder decides if rc14 needs native-flow relay instead (document choice in code comment). Pending-option map stored per `(session, chat)` for reply matching (in-memory, last 50).
- [ ] Run → PASS. Commit.

### Task 5: Inbound replies → Laravel webhook
**Files:** Create `src/inbound.ts`, `src/webhook.ts`, `src/__tests__/{inbound,webhook}.test.ts`
**Interfaces:** Produces `signBody(raw:string, secret:string): string`; `postWebhook(event): Promise<void>` (3 retries); event `{type:'reply', session, chatId, messageId, buttonId, title, via:'native'|'text'}` and `{type:'status', session, state}`.
- [ ] Tests: native `buttonsResponseMessage`/`listResponseMessage`/`templateButtonReplyMessage`→reply event (`via:'native'`); plain text "2" with pending options→reply (`via:'text'`); unrelated text with no match→ no event; own (`fromMe`) messages ignored; signature header correct; non-2xx retried 3x.
- [ ] Run → FAIL; implement, wire into `SessionManager.onEvent`; run → PASS. Commit.

### Task 6: Laravel client + channel switch
**Files:** Create `backend/app/Modules/Flow/Support/BaileysGatewayClient.php`, `backend/tests/Unit/BaileysGatewayClientTest.php`; Modify `backend/config/services.php` (add `baileys_gateway: url, key, webhook_secret`), `backend/app/Modules/Webhook/Services/WebhookService.php` `dispatch()` (line ~2315), a migration adding `companies.wa_channel` (`'cloud'|'baileys'`, default `'cloud'`) and `companies.baileys_session_id` nullable.
**Interfaces:** Produces `BaileysGatewayClient::sendInteractive(string $sessionId, string $to, array $cloudPayload): array` (`['ok'=>bool,'messageId'=>?string,'mode'=>?string]`), `sendText(...)`.
- [ ] Test with `Http::fake`: posts to `{url}/sessions/{id}/send/interactive` with `X-API-Key`; `dispatch` with `wa_channel=baileys` calls the client and never calls graph.facebook.com; `wa_channel=cloud` unchanged.
- [ ] Run → FAIL; implement; early branch in `dispatch()` before the credential check. Run → PASS. Commit. (Migration NOT run on real DB.)

### Task 7: Laravel inbound reply controller
**Files:** Create `backend/app/Modules/Webhook/Http/Controllers/BaileysWebhookController.php`, test `backend/tests/Feature/BaileysWebhookTest.php`; Modify `backend/app/Modules/Webhook/Routes/api.php`.
**Interfaces:** Consumes the Task 5 event. `POST /webhooks/baileys` verifies `X-Signature`, finds company by `baileys_session_id`, builds an `InboundMessageDTO` of interactive `button_reply` (mirror how the Cloud path builds it, `WebhookService.php:1187`) and calls `handleInbound`.
- [ ] Tests: bad signature → 401; valid reply → `handleInbound` called once with `buttonId`; duplicate `messageId` → ignored; status event updates nothing but returns 200.
- [ ] Run → FAIL; implement; run → PASS. Commit.

### Task 8: MCP/admin exposure + docs
**Files:** Modify `backend/app/Mcp/Registry/Resources.php` (add "baileys sessions": list/create/status/qr via the client); Create `button-gateway/README.md`.
- [ ] Test: registry lists the resource and `get_item` returns session status (client faked).
- [ ] Run → PASS. Commit.
