# Flow Chat Button — design (2026-12-25)

## Intent
Teamzo companies that run a normal WhatsApp number through the Baileys button gateway should have their own home for it. Today the Baileys number only borrows the WA Cloud flows (`companies.wa_channel` switch) and the Button Number page hides under WA Cloud. They want a separate, limited builder, surveys that work on Baileys, and an activity trail.

## What it is
A sidebar group **WA Chat → Flow Chat Button** with four items:

| Item | Route | What |
|---|---|---|
| Button Number | `/wa-chat/flow-button/number` | the existing connect/QR/channel-switch page, moved out of WA Cloud |
| Flow Builder | `/wa-chat/flow-button/flows` | flows where `channel = baileys`, limited node palette, node cap |
| Survey Forms | `/wa-chat/flow-button/surveys` | surveys where `channel = baileys`, asked one question per message in chat |
| Activity Log | `/wa-chat/flow-button/activity` | this section's own audit trail |

## Goals
- Baileys flows and surveys are separate from Cloud ones in every list, count and limit.
- Only node types the gateway can really send are offered (text, buttons, list, media, delay, capture). Cloud-only nodes are hidden.
- Default node cap of 30 per flow, overridable per company by the superadmin.
- A Baileys survey works without Meta's native WhatsApp Flow, which is Cloud-only.

## Non-goals
- No changes to Cloud flows, Cloud surveys or the Cloud send path. Nothing in the existing flow/survey tables, controllers or pages is edited.
- Mobile app not touched. No new billing or price; the node cap is a company setting.

## Approach (picked by the user: B, fully separate)
Own tables, own backend module and own frontend pages. Cloud code is never touched, so it cannot break.
- Rejected A (tag existing tables with `channel`): less code, but mixes the two products and adds `if channel` branches to Cloud code.
- Rejected C (channel switch inside the one builder): not "separate".
- Cost accepted: the canvas/editor and the survey response viewer are new copies (simplified: Baileys needs far fewer node types), and fixes to Cloud's versions will not carry over.

## Design
**Backend module** `app/Modules/BaileysButtons/` (own provider, routes `api/v1/baileys/*`, models, controllers, services). Reuses only `BaileysGatewayClient` and `FlowMessageBuilder` (read-only use).

**Tables** (one migration):
- `baileys_flows` (company_id, name, status, trigger, settings json, timestamps)
- `baileys_nodes` (flow_id, parent/next ids, type, content json, position)
- `baileys_flow_sessions` (flow_id, contact chat id, current node, vars json, state) – per-conversation progress, DB-backed
- `baileys_surveys`, `baileys_survey_questions`, `baileys_survey_responses`, `baileys_survey_answers`
- `baileys_activity_logs` (company_id, user_id nullable, type, subject_type/id, summary, meta json, created_at)
- `companies.baileys_node_limit` (nullable, default 30 in code)

**Flows:** node types limited to text, buttons, list, media, delay, capture. Create-node rejects other types and anything past the cap with a clear 422. Activating needs an open Baileys session. Executor `ButtonFlowEngine` sends via the gateway and advances on the reply webhook.

**Surveys:** sent one question per message (buttons/list/typed), answers validated by question type, stored in `baileys_survey_*`, thank-you at the end. No Meta publish.

**Reply routing:** `BaileysWebhookController` hands a reply to BaileysButtons first when a `baileys_flow_sessions`/survey session is waiting for that chat; otherwise the existing path runs unchanged (one small hook, the only edit to existing code).

**Activity log:** written by the BaileysButtons controllers/engine and the session actions (connect, disconnect, channel switch). `GET /api/v1/baileys/activity`, paged, filter by type/date, company-scoped.

**Frontend:** new folder `pages/baileys-buttons/` (flows list, simplified canvas, survey builder, responses viewer, activity log); `BaileysButtonsPage` moves to the new path; nested group in `ChannelsMenu.tsx`; old `/wa-cloud/baileys-buttons` redirects.

## Left to the builder / my calls (change if wrong)
- Cap 30 and the type whitelist are my defaults.
- Activity log is read-only, retained indefinitely (no pruning job).
- Permissions reuse `flow_builder.view/manage`; surveys and the log use the same keys (no new permission keys).
- Typed answers that don't match a survey question's buttons are accepted for text fields, and re-asked with the options for choice fields.
- Pending flow/survey progress is stored in the DB (not memory), so it survives a gateway restart.

## Open risk
Not yet tested on a real phone or real DB. Native buttons may not render for non-Business recipients, and the gateway falls back to numbered text. Surveys must work in that fallback mode.
