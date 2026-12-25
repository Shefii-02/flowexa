import request from 'supertest'
import { createApp } from '../app'
import { SessionManager } from '../sessions'
import { fakeSock } from '../testHelpers'

const btn = (n: number) => ({ type: 'interactive', interactive: { type: 'button', body: { text: 'When?' }, action: { buttons: Array.from({ length: n }, (_, i) => ({ type: 'reply', reply: { id: `i${i}`, title: `T${i}` } })) } } })
async function open(send?: any) {
  const f = fakeSock(send); const m = new SessionManager({ dataDir: '/tmp/bg-r', makeSocket: async () => f.sock })
  await m.start('s'); f.ee.emit('connection.update', { connection: 'open' })
  return { f, app: createApp({ sessions: m, apiKey: () => 'k' }) }
}
const post = (app: any, body: any) => request(app).post('/sessions/s/send/interactive').set('X-API-Key', 'k').send(body)

test('native ok → mode native, jid built', async () => { const { f, app } = await open(); const r = await post(app, { to: '+91 98765', payload: btn(2) }); expect(r.body).toMatchObject({ ok: true, mode: 'native' }); expect(f.sent[0].jid).toBe('9198765@s.whatsapp.net') })
test('native throws → text fallback reported as text', async () => {
  const { f, app } = await open(async (_j: string, c: any) => { if (c.buttons) throw new Error('nope') })
  const r = await post(app, { to: '9198', payload: btn(2) }); expect(r.body.mode).toBe('text'); expect(f.sent[1].content.text).toContain('1. T0')
})
test('fallback disabled → 502', async () => { const { app } = await open(async (_j: string, c: any) => { if (c.buttons) throw new Error('nope') }); expect((await post(app, { to: '9', payload: btn(2), allowFallback: false })).status).toBe(502) })
test('>3 buttons → 422', async () => { const { app } = await open(); expect((await post(app, { to: '9', payload: btn(4) })).status).toBe(422) })
test('session not open → 409', async () => { const m = new SessionManager({ dataDir: '/tmp/bg-r2', makeSocket: async () => fakeSock().sock }); expect((await post(createApp({ sessions: m, apiKey: () => 'k' }), { to: '9', payload: btn(1) })).status).toBe(409) })
