# Baileys Chats (Flow Chat Button → Chats) — design + plan (2026-12-26)

Project 1b, after Baileys Numbers. Lead capture/categories stay Project 2.

## Intent
Messages on a Button Number never reached any inbox (Flow Chat Button bypasses the shared Inbox; unmatched typed text was only a webhook-log line). The user wants a **Chats** section under WA Chat → Flow Chat Button, per Baileys number.

## Goals
- Every customer message (typed text and button/list replies) on a Button Number is stored as a conversation + message, whether or not a flow matches. Every message a flow/survey sends is stored as a bot message (ok or failed).
- Chats page: number selector (All numbers), conversation list (name/phone, preview, time, unread badge, number label, search), thread view with message bubbles, mark-as-read on open, auto-refresh.
- Separate tables (`baileys_conversations`, `baileys_messages`), separate module code. The shared Inbox, `wa_conversations`, the `/inbox` hub and WA Chat → Chats are not touched.

## Non-goals
- Replying from Chats (next step), realtime sockets (polling 10 s), media download/preview (media shown as a label), assigning agents, pruning, a hub `/inbox` row, creating Contacts or leads.

## Design
- `baileys_conversations`(id, company_id, number_id, chat_id, phone, contact_name, last_message_at, last_message_preview, unread_count, timestamps; unique number_id+chat_id)
- `baileys_messages`(id, conversation_id, company_id, number_id, direction `in|out`, sender `customer|bot`, type, content, wa_message_id, status `received|sent|failed`, failure, created_at; index conversation_id,id; unique number_id+wa_message_id+direction for inbound dedupe).
- `ChatLog::inbound(Company, BaileysNumber, chatId, text, type, messageId, ?name)` / `ChatLog::outbound(Company, ?numberId, chatId, payload, ok, ?error)` never throw (logging must not break messaging). Groups (`@g.us`) ignored.
- Webhook controller records inbound before routing (dedupes by wa_message_id). Engine and survey runner record outbound after each gateway send.
- Gateway forwards WhatsApp's push name (`name`) with text/reply events.
- API (`flow_builder.view`, company-scoped): `GET chats?number_id=&search=&page=`, `GET chats/{id}/messages?before=`, `POST chats/{id}/read`.
- Frontend `pages/baileys-buttons/ChatsPage.tsx`, route `/wa-chat/flow-button/chats`, menu item "Chats".

## My calls
Mirror into new tables rather than `wa_conversations` (keeps Cloud counts/inbox clean, matches "separate tables"); view-only first; auto-refresh by polling; unread = inbound messages since the page last marked the chat read.

## Plan (tasks, TDD each)
1 Gateway push name · 2 Migration+models · 3 ChatLog service · 4 Record inbound (webhook) + outbound (engine, runner) · 5 Chats API · 6 Frontend page/menu · 7 Verify, one fresh review, fixes, merge+push.
