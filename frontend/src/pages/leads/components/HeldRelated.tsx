import { useEffect, useState } from 'react'
import { heldLeadApi } from '@/api'
import { fmt } from '@/utils'
import { ListSkeleton } from '@/components/ui'

type Rel = { same_number_contacts: number; leads: { id: number; stage: string; source: string | null; category: string | null; owner: string | null; created_at: string | null; deleted: boolean }[]
  held: { id: number; source: string; status: string; topic: string | null; reason: string | null; hits: number; at: string | null }[] }

/** What else we know about this customer — same number in any spelling, any source: their other leads and earlier held contacts. */
export default function HeldRelated({ id }: { id: number }) {
  const [d, setD] = useState<Rel | null>(null)
  const [err, setErr] = useState(false)
  useEffect(() => { heldLeadApi.related(id).then(r => setD(r.data.data)).catch(() => setErr(true)) }, [id])
  if (err) return <p className="text-xs text-gray-400">Could not load the customer's other records.</p>
  if (!d) return <ListSkeleton rows={4} />
  const none = d.leads.length === 0 && d.held.length === 0
  return (
    <div className="rounded-lg border border-gray-100 bg-gray-50 p-3 text-xs space-y-2" data-testid="held-related">
      {none && <p className="text-gray-500">A new customer — no other lead or held contact for this number.</p>}
      {d.same_number_contacts > 1 && <p className="text-amber-700">⚠️ This number is saved as {d.same_number_contacts} contacts — they are treated as one customer.</p>}
      {d.leads.length > 0 && <div><p className="font-semibold text-gray-600 mb-1">Leads of this customer</p>
        {d.leads.map(l => <p key={l.id} className="text-gray-600"><a className="text-brand-600 hover:underline" href={`/crm/leads/${l.id}`}>Lead #{l.id}</a> · {l.stage.replace('_', ' ')}{l.deleted ? ' (deleted)' : ''} · {l.source ?? '—'}{l.category ? ` · ${l.category}` : ''} · with {l.owner ?? 'nobody'} · {l.created_at ? fmt.date(l.created_at) : ''}</p>)}</div>}
      {d.held.length > 0 && <div><p className="font-semibold text-gray-600 mb-1">Earlier held contacts</p>
        {d.held.map(h => <p key={h.id} className="text-gray-600">{h.source} · {h.status}{h.topic ? ` · ${h.topic}` : ''}{h.reason ? ` · ${h.reason}` : ''} · {h.hits} message{h.hits === 1 ? '' : 's'} · {h.at ? fmt.date(h.at) : ''}</p>)}</div>}
    </div>
  )
}
