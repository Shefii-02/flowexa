# Baileys button gateway — design

## Intent
Clients want button/list messages sent from a normal WhatsApp number (no Cloud API). Everything else stays on the existing whatsapp-web.js OpenWA (`backend-node`). A new small Node service sends interactive messages via Baileys; Laravel's flow builder drives it.

## Goals
- Multi-company sessions (QR pairing, persisted auth) in a new `button-gateway/` service in this repo.
- HTTP API: create/list/delete session, get QR/status, send text, send buttons (<=3 reply), send list (<=10 rows).
- Webhook to Laravel for button/list replies and session status.
- Laravel: a "Baileys" channel that maps `FlowMessageBuilder` payloads to the gateway; reply webhook re-enters the flow like a Cloud button_reply.
- Teamzo MCP exposure through Laravel (existing registry), no direct MCP in the gateway.

## Non-goals
Inbox/history/media/groups (stay on OpenWA); bulk marketing; link/call/copy-code buttons.

## Anti-goals
Silent failure: a send that cannot render buttons must say so, not look delivered.

## Constraints
- Unofficial client: buttons may not render on non-Business recipients; ban risk. Fallback = numbered text ("1. Today"), reply "1" or the title maps back to the button id.
- Gateway auth: shared API key header; Laravel signs webhooks (HMAC).
- Nothing is run against real numbers by this build; real-device rendering is untested.

## Approaches
1. **New minimal NestJS/Express service, Baileys only** (chosen): small, isolated, ban/protocol breakage can't affect main OpenWA.
2. Add `sendButtons` to `backend-node` OpenWA: engine is global per instance (ENGINE_TYPE), would force Baileys for everything. Rejected.
3. Send buttons from Laravel via Cloud API only: the thing the client does not want.

## Decisions
- Stack: Node 22, TypeScript, Express + @whiskeysockets/baileys, file-based auth state per session under `data/`, SQLite-free (JSON files) for v1.
- Fallback mode per session: `buttons: native | text`, default `native` with automatic text fallback flag in send request.
- Reply events: `{session, chatId, messageId, buttonId, title, kind}` to `LARAVEL_WEBHOOK_URL`.

## Left to the builder
Exact native-flow node encoding for Baileys 7 rc14; port, folder layout, Laravel route names.
