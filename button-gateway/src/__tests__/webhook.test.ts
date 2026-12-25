import crypto from 'crypto'
import { postWebhook, signBody } from '../webhook'

test('signature is hmac sha256 of raw body', () => { expect(signBody('x', 's')).toBe('sha256=' + crypto.createHmac('sha256', 's').update('x').digest('hex')) })
test('retries non-2xx then succeeds, signed', async () => {
  const calls: any[] = []; const f: any = async (_u: string, i: any) => { calls.push(i); return { ok: calls.length === 3 } }
  expect(await postWebhook({ a: 1 }, { url: 'http://x', secret: 's', fetchImpl: f, delayMs: 0 })).toBe(true)
  expect(calls).toHaveLength(3); expect(calls[0].headers['X-Signature']).toBe(signBody('{"a":1}', 's'))
})
test('gives up after 3', async () => { const f: any = async () => ({ ok: false }); expect(await postWebhook({}, { url: 'http://x', secret: 's', fetchImpl: f, delayMs: 0 })).toBe(false) })
