import fs from 'fs'
import os from 'os'
import path from 'path'
import { SessionManager } from '../sessions'
import { fakeSock } from '../testHelpers'

const tmp = () => fs.mkdtempSync(path.join(os.tmpdir(), 'bg-'))

test('qr → open', async () => {
  const f = fakeSock(); const m = new SessionManager({ dataDir: tmp(), makeSocket: async () => f.sock })
  await m.start('a'); f.ee.emit('connection.update', { qr: 'QR' })
  expect(m.status('a')).toEqual({ state: 'qr', qr: 'QR' })
  f.ee.emit('connection.update', { connection: 'open' })
  expect(m.status('a').state).toBe('open'); expect(m.socket('a')).toBe(f.sock)
})
test('401 → logged_out, auth dir removed', async () => {
  const dir = tmp(); const f = fakeSock(); const m = new SessionManager({ dataDir: dir, makeSocket: async () => f.sock })
  fs.mkdirSync(path.join(dir, 'sessions', 'a'), { recursive: true })
  const seen: string[] = []; m.onEvent(e => { if (e.type === 'status') seen.push(e.state) })
  await m.start('a'); f.ee.emit('connection.update', { connection: 'close', lastDisconnect: { error: { output: { statusCode: 401 } } } })
  expect(seen).toContain('logged_out'); expect(fs.existsSync(path.join(dir, 'sessions', 'a'))).toBe(false); expect(m.status('a').state).toBe('none')
})
test('other close → reconnects', async () => {
  const made: number[] = []; const m = new SessionManager({ dataDir: tmp(), reconnectDelayMs: () => 0, makeSocket: async () => { made.push(1); return fakeSock().sock } })
  let first: any
  const m2 = new SessionManager({ dataDir: tmp(), reconnectDelayMs: () => 0, makeSocket: async () => { const f = fakeSock(); made.push(1); first ??= f; return f.sock } })
  await m2.start('a'); first.ee.emit('connection.update', { connection: 'close', lastDisconnect: { error: { output: { statusCode: 428 } } } })
  await new Promise(r => setTimeout(r, 20)); expect(made.length).toBe(2); void m
})
test('startAll restores sessions from disk', async () => {
  const dir = tmp(); fs.mkdirSync(path.join(dir, 'sessions', 'x'), { recursive: true }); fs.mkdirSync(path.join(dir, 'sessions', 'y'), { recursive: true })
  const ids: string[] = []; const m = new SessionManager({ dataDir: dir, makeSocket: async (id) => { ids.push(id); return fakeSock().sock } })
  await m.startAll(); expect(ids.sort()).toEqual(['x', 'y'])
})
test('invalid id rejected', async () => { await expect(new SessionManager({ dataDir: tmp(), makeSocket: async () => fakeSock().sock }).start('../x')).rejects.toThrow() })
