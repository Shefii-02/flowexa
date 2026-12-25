import { Router } from 'express'
import QRCode from 'qrcode'
import { BadPayload, parseCloudInteractive, TooManyButtons } from './mapper'
import { remember } from './pending'
import { sendInteractive, toJid } from './sender'
import { SessionManager } from './sessions'

export function sessionRoutes(sessions: SessionManager): Router {
  const r = Router()
  r.get('/', (_q, res) => res.json({ ok: true, sessions: sessions.list() }))
  r.post('/', async (q, res) => {
    try { await sessions.start(String(q.body?.id ?? '')); res.status(201).json({ ok: true }) }
    catch (e: any) { res.status(422).json({ ok: false, error: e.message }) }
  })
  r.get('/:id', async (q, res) => {
    const s = sessions.status(q.params.id)
    res.json({ ok: true, state: s.state, qr: s.qr ? await QRCode.toDataURL(s.qr) : null })
  })
  r.delete('/:id', (q, res) => { sessions.remove(q.params.id); res.json({ ok: true }) })

  r.post('/:id/send/text', async (q, res) => {
    const sock = sessions.socket(q.params.id)
    if (!sock) return res.status(409).json({ ok: false, error: 'session not open' })
    const { to, text } = q.body ?? {}
    if (!to || !text) return res.status(422).json({ ok: false, error: 'to and text required' })
    try { const m = await sock.sendMessage(toJid(String(to)), { text: String(text) }); res.json({ ok: true, messageId: m?.key?.id ?? '' }) }
    catch (e: any) { res.status(502).json({ ok: false, error: e.message }) }
  })

  r.post('/:id/send/interactive', async (q, res) => {
    const sock = sessions.socket(q.params.id)
    if (!sock) return res.status(409).json({ ok: false, error: 'session not open' })
    const { to, payload, allowFallback = true } = q.body ?? {}
    if (!to) return res.status(422).json({ ok: false, error: 'to required' })
    let parsed
    try { parsed = parseCloudInteractive(payload) }
    catch (e: any) { return res.status(e instanceof TooManyButtons || e instanceof BadPayload ? 422 : 500).json({ ok: false, error: e.message }) }
    try {
      const out = await sendInteractive(sock, String(to), parsed, { allowFallback: allowFallback !== false })
      if (parsed.options.length) remember(q.params.id, toJid(String(to)), parsed.options)
      res.json({ ok: true, ...out })
    } catch (e: any) { res.status(502).json({ ok: false, error: e.message }) }
  })
  return r
}
