import { createApp } from './app'
import { makeBaileysSocket } from './baileysFactory'
import { config } from './config'
import { extractReply } from './inbound'
import { SessionManager } from './sessions'
import { postWebhook } from './webhook'

const sessions = new SessionManager({ dataDir: config.dataDir, makeSocket: makeBaileysSocket })
const hook = (e: object) => postWebhook(e, { url: config.webhookUrl, secret: config.webhookSecret })
sessions.onEvent(e => {
  if (e.type === 'status') void hook(e)
  else { const r = extractReply(e.session, e.message); if (r) void hook({ type: 'reply', session: e.session, ...r }) }
})
createApp({ sessions }).listen(config.port, () => console.log(`button-gateway on :${config.port}`))
void sessions.startAll()
