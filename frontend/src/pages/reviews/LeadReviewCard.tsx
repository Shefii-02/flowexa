// On an enrolled lead: make the customer's one-time review link, edit the message, and send it on WhatsApp or copy it.
import { useCallback, useEffect, useState } from 'react'
import { reviewApi, type ReviewLink } from '@/api'
import { Badge, Button } from '@/components/ui'
import { getError } from '@/utils'
import toast from 'react-hot-toast'

const CHIP: Record<string, { label: string; variant: 'blue' | 'yellow' | 'green' | 'gray' }> = {
  sent: { label: 'Link sent', variant: 'blue' }, opened: { label: 'Customer opened it', variant: 'yellow' }, submitted: { label: 'Review received', variant: 'green' }, expired: { label: 'Expired', variant: 'gray' },
}

export default function LeadReviewCard({ leadId }: { leadId: number }) {
  const [link, setLink] = useState<ReviewLink | null>(null)
  const [msg, setMsg] = useState('')
  const [ready, setReady] = useState(false)
  const [busy, setBusy] = useState(false)
  const [hidden, setHidden] = useState(false)

  const load = useCallback(async () => {
    try { const r = (await reviewApi.leadLink(leadId)).data.request; setLink(r); setMsg(r?.message ?? '') }
    catch { setHidden(true) }   // not this person's lead, or the plan has no Leads — show nothing
    setReady(true)
  }, [leadId])
  useEffect(() => { void load() }, [load])

  const make = async (renew = false) => {
    setBusy(true)
    try { const r = (await reviewApi.makeLink(leadId, renew)).data.request; setLink(r); setMsg(r.message) }
    catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const copy = async () => { try { await navigator.clipboard.writeText(msg); toast.success('Message and link copied') } catch { toast.error('Could not copy — select the text and copy it') } }
  const wa = () => {
    const digits = (link?.customer_phone ?? '').replace(/\D/g, '')
    window.open(`https://wa.me/${digits}?text=${encodeURIComponent(msg)}`, '_blank', 'noopener')
  }

  if (hidden || !ready) return null
  const live = link && (link.status === 'sent' || link.status === 'opened')
  return (
    <div className="card space-y-3 p-4">
      <div className="flex items-center justify-between gap-2">
        <h3 className="text-sm font-semibold text-gray-900">⭐ Customer review</h3>
        {link && <Badge variant={CHIP[link.status]?.variant ?? 'gray'}>{CHIP[link.status]?.label ?? link.status}</Badge>}
      </div>
      {!link || link.status === 'expired' ? (
        <>
          <p className="text-sm text-gray-500">Ask this customer for a review. They get a private link that works once, already filled with their name, the course and your name.</p>
          <Button onClick={() => make(!!link)} loading={busy}>{link ? 'Make a new link' : 'Request review'}</Button>
        </>
      ) : link.status === 'submitted' ? (
        <p className="text-sm text-gray-500">Received {link.submitted_at ? new Date(link.submitted_at).toLocaleDateString() : ''}. See it under <b>Reviews</b>.</p>
      ) : live ? (
        <>
          <textarea className="textarea" rows={5} value={msg} onChange={(e) => setMsg(e.target.value)} aria-label="Message to send" />
          <div className="flex flex-wrap gap-2">
            <Button onClick={wa} disabled={!link.customer_phone}>💬 Send on WhatsApp</Button>
            <Button variant="secondary" onClick={copy}>Copy</Button>
            <Button variant="ghost" onClick={() => make(true)} loading={busy}>New link</Button>
          </div>
          <p className="text-xs text-gray-400">Works once{link.expires_at ? `, until ${new Date(link.expires_at).toLocaleDateString()}` : ''}. “New link” cancels this one.</p>
        </>) : null}
    </div>
  )
}
