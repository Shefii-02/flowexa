// Delivery ticks on a message we sent: ⏱ waiting · ✓ sent · ✓✓ delivered · ✓✓ blue = read (▶ blue for a played voice note) · ⚠ not delivered.
import { AlertTriangle, Check, CheckCheck, Clock } from 'lucide-react'

/** Anything a gateway may call a status → one of: queued · sent · delivered · read · failed (null when unknown). */
export function tickStatus(raw: unknown): 'queued' | 'sent' | 'delivered' | 'read' | 'failed' | null {
  if (typeof raw === 'number') return raw < 0 ? 'failed' : raw === 0 ? 'queued' : raw === 1 ? 'sent' : raw === 2 ? 'delivered' : 'read'   // whatsapp-web.js ack levels
  const s = String(raw ?? '').toLowerCase()
  if (['failed', 'error', 'undelivered'].includes(s)) return 'failed'
  if (['queued', 'pending', 'sending'].includes(s)) return 'queued'
  if (['sent', 'server'].includes(s)) return 'sent'
  if (['delivered', 'device'].includes(s)) return 'delivered'
  if (['read', 'played', 'seen'].includes(s)) return 'read'
  return null
}

const TITLE = { queued: 'Sending…', sent: 'Sent', delivered: 'Delivered', read: 'Read', failed: 'Not delivered' } as const

export default function Ticks({ status, reason }: { status?: unknown; reason?: string | null }) {
  const s = tickStatus(status)
  if (!s) return null
  const title = s === 'failed' && reason ? `Not delivered — ${reason}` : TITLE[s]
  const base = 'inline-flex shrink-0 align-middle'
  if (s === 'failed') return <span title={title} aria-label={title} className={`${base} wa-tick failed`}><AlertTriangle size={12} color="#d1434b" /></span>
  if (s === 'queued') return <span title={title} aria-label={title} className={`${base} wa-tick`}><Clock size={11} color="#8696a0" /></span>
  if (s === 'sent') return <span title={title} aria-label={title} className={`${base} wa-tick`}><Check size={13} color="#8696a0" /></span>
  if (s === 'delivered') return <span title={title} aria-label={title} className={`${base} wa-tick`}><CheckCheck size={13} color="#8696a0" /></span>
  return <span title={title} aria-label={title} className={`${base} wa-tick read`}><CheckCheck size={13} color="#53bdeb" /></span>
}
