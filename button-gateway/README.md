# button-gateway

Baileys-only service that sends **button / list** WhatsApp messages from a normal number (no Cloud API) for Teamzo's flow builder. Inbox, history and media stay on the whatsapp-web.js OpenWA (`backend-node`).

## Run
```
cp .env.example .env   # set GATEWAY_API_KEY, GATEWAY_WEBHOOK_URL, GATEWAY_WEBHOOK_SECRET
npm i && npm run build && npm start      # :3100
npm test
```
Laravel `.env`: `BAILEYS_GATEWAY_URL`, `BAILEYS_GATEWAY_KEY` (= GATEWAY_API_KEY), `BAILEYS_GATEWAY_WEBHOOK_SECRET` (= GATEWAY_WEBHOOK_SECRET). Run the `companies` migration `2027_01_12_000001`.

## API (header `X-API-Key`)
`POST /sessions {id}` · `GET /sessions` · `GET /sessions/:id` (state + QR data-URL) · `DELETE /sessions/:id`
`POST /sessions/:id/send/text {to,text}` · `POST /sessions/:id/send/interactive {to, payload, allowFallback?}` — `payload` is the Cloud-style message `FlowMessageBuilder` produces.
Response `mode`: `native` = real buttons were *requested* (WhatsApp may still not draw them for a non-Business recipient); `text` = numbered fallback sent ("1. Today" — reply "1" or the title).

## Webhook → Laravel (`X-Signature: sha256=<hmac>`)
`{type:'reply', session, chatId, messageId, buttonId, title, via:'native'|'text'}` and `{type:'status', session, state}`.

## Known limits
Not tested on a real phone. Unofficial client: ban risk; buttons may not render. Pending-option memory for typed replies is in-memory (lost on restart). `@lid` chat ids may not match the pending map.
