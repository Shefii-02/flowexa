import crypto from 'crypto'

export const signBody = (raw: string, secret: string) => 'sha256=' + crypto.createHmac('sha256', secret).update(raw).digest('hex')

export async function postWebhook(event: object, o: { url: string; secret: string; fetchImpl?: typeof fetch; retries?: number; delayMs?: number }): Promise<boolean> {
  if (!o.url) return false
  const raw = JSON.stringify(event)
  const f = o.fetchImpl ?? fetch
  for (let i = 0; i < (o.retries ?? 3); i++) {
    try {
      const res = await f(o.url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Signature': signBody(raw, o.secret) }, body: raw })
      if (res.ok) return true
    } catch { /* retry */ }
    await new Promise(r => setTimeout(r, o.delayMs ?? 500 * (i + 1)))
  }
  return false
}
