import request from 'supertest'
import { createApp } from '../app'
import { SessionManager } from '../sessions'

const app = () => createApp({ sessions: new SessionManager({ dataDir: '/tmp/bg-test', makeSocket: async () => { throw new Error('unused') } }), apiKey: () => 'k' })

test('health is open', async () => { expect((await request(app()).get('/health')).body).toEqual({ ok: true }) })
test('sessions without key → 401', async () => { expect((await request(app()).get('/sessions')).status).toBe(401) })
test('sessions wrong key → 401', async () => { expect((await request(app()).get('/sessions').set('X-API-Key', 'x')).status).toBe(401) })
test('sessions right key → 200', async () => { expect((await request(app()).get('/sessions').set('X-API-Key', 'k')).status).toBe(200) })
