# Baileys Numbers (multi-number, per-number setup) — design (2026-12-25)

Extends `2026-12-25-flow-chat-button-design.md`. Project 1 of 2; Project 2 (lead creation + lead categories from flow steps and surveys) is built afterwards on top of this.

## Intent
A company can connect several normal WhatsApp numbers to Flow Chat Button; connecting asks for the number and uses WhatsApp's "link with phone number" pairing code (QR stays as fallback). Flows, surveys, webhook events and activity are kept per number.

## Goals
- Numbers CRUD: add (label + phone), list as cards, rename, reconnect, delete. Default limit 3 per company (`companies.baileys_number_limit`, superadmin override). Delete is refused while the number has an active flow/survey; otherwise its draft flows/surveys go with it.
- Each flow and survey belongs to one number (`number_id`). Triggers, waiting conversations (`baileys_flow_sessions`, `baileys_survey_responses`) and replies are matched per number. A number selector sits on every Flow Chat Button page.
- Number-based logs: `baileys_activity_logs.number_id` + filter/column; new `baileys_webhook_logs` (every gateway event: handled / ignored / failed, short payload) + Webhook Log page.
- One-click "Create sample flows" for the selected number; instruction drawer on Flows page and canvas.
- Canvas "▶ Test flow": an in-page chat simulator (tap buttons/lists, type answers for ask steps, skip delays). Nothing is sent to WhatsApp; no leads.

## Non-goals
- Lead creation / categories (Project 2). Moving a flow between numbers. Pruning of webhook logs. Sending a real test message. Frontend unit-test framework (none exists; simulator is verified by type-check, build and a scripted run).

## Approach
Keep the existing engines' signatures; resolve the gateway session id from the flow/survey/response `number_id` (fallback: `companies.baileys_session_id` for legacy rows). Router/matchers take an optional `$numberId`. Existing company-level session routes stay for the legacy Cloud-channel path; the new UI uses `v1/baileys/numbers`. A migration creates `baileys_numbers`, adds `number_id` columns, and backfills one "Main number" per company that already has a session (so existing flows keep working).

## Pairing
Gateway `POST /sessions {id, phone?}`: when `phone` is given and the session is not yet registered, the first `qr` event triggers `sock.requestPairingCode(phone)`; `GET /sessions/:id` returns `pairingCode` next to `qr`, `phone`, `name`.

## My calls
- Session id for new numbers: `c{companyId}n{numberId}`. Phone is digits only, 8–15 long, unique per company.
- `number_id` is required on create of flows/surveys and immutable afterwards.
- Webhook log keeps every event (status events included), no retention yet.
- Samples: Support menu, Product list, Ask-name; keywords `sample support`, `sample menu`, `sample name`; created as drafts.

## Risks
Pairing codes expire after a few minutes (the UI offers "New code"). Unofficial client: ban risk; not run on a real phone or real DB.
