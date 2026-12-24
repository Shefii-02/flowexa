// To Review — the contacts that came in on WhatsApp / Instagram / the website and were handed to ME to check before they become leads.
// Confirm a real enquiry ("Make lead": it is created and assigned to me), or say why it is not one (a doubt, a support question, a wrong message,
// something unrelated to admission) so the junk never enters Leads and the reasons can be counted.
import HeldRelated from './components/HeldRelated'
import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { heldLeadApi } from '@/api'
import { Badge, Button, EmptyState, Spinner } from '@/components/ui'
import { fmt, getError, phoneLabel } from '@/utils'
import ContactInfoDrawer from '../inbox/ContactInfoDrawer'
import '../inbox/inbox.css'

type Row = {
  id: number; source: string; status: 'held' | 'moved' | 'discarded'; hits: number; origin_label: string | null
  contact: { id: number; name: string | null; phone: string; phone_is_real: boolean }
  topic: string | null; topic_confidence: number | null; sample_text: string | null
  first_captured_at: string | null; last_captured_at: string | null; lead_id: number | null; result_note: string | null; discard_reason: string | null; handled_at: string | null
}
const TOPIC: Record<string, string> = { lead_enquiry: 'Looks like an enquiry', technical: 'Technical / support', billing: 'Billing', complaint: 'Complaint', existing_customer: 'Existing customer', other: 'Other conversation' }
const SOURCE: Record<string, string> = { wa_chat: 'WA Chat', whatsapp_cloud: 'WA Cloud', instagram: 'Instagram', messenger: 'Messenger', website: 'Website', meta_ads: 'Meta Ads', flow: 'Flow', api: 'API' }
const TABS: { id: 'held' | 'moved' | 'discarded'; label: string }[] = [{ id: 'held', label: 'Waiting' }, { id: 'moved', label: 'Made leads' }, { id: 'discarded', label: 'Not leads' }]

export default function MyHeldLeadsPage() {
  const [tab, setTab] = useState<'held' | 'moved' | 'discarded'>('held')
  const [rows, setRows] = useState<Row[] | null>(null)
  const [summary, setSummary] = useState({ held: 0, moved: 0, discarded: 0 })
  const [reasons, setReasons] = useState<Record<string, string>>({})
  const [picked, setPicked] = useState<Set<number>>(new Set())
  const [reason, setReason] = useState('')
  const [busy, setBusy] = useState(false)
  const [view, setView] = useState<Row['contact'] | null>(null)
  const [open, setOpen] = useState<Set<number>>(new Set())   // rows whose "same customer" details are showing

  const load = useCallback(() => {
    heldLeadApi.mine(tab).then(r => { setRows(r.data.data); setSummary(r.data.summary); setReasons(r.data.reasons ?? {}) }).catch(e => { toast.error(getError(e)); setRows([]) })
  }, [tab])
  useEffect(() => { setRows(null); setPicked(new Set()); load() }, [load])

  const toggle = (id: number) => setPicked(p => { const n = new Set(p); n.has(id) ? n.delete(id) : n.add(id); return n })
  const run = async (fn: () => Promise<any>) => { setBusy(true); try { const r = await fn(); toast.success(r.data.message); setPicked(new Set()); setReason(''); load() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) } }
  const ids = [...picked]

  return (
    <div className="space-y-4">
      <div>
        <h1 className="text-xl font-semibold">To review</h1>
        <p className="text-sm text-gray-500">These contacts messaged you but are not leads yet. Open the chat if needed, then make it a lead or say why it isn't one.</p>
      </div>

      <div className="flex flex-wrap gap-2">
        {TABS.map(t => (
          <button key={t.id} onClick={() => setTab(t.id)} className={`rounded-full border px-3 py-1 text-sm ${tab === t.id ? 'border-brand-500 bg-brand-50 text-brand-700 font-medium' : 'border-gray-200 text-gray-600 hover:bg-gray-50'}`}>
            {t.label} ({summary[t.id]})
          </button>
        ))}
      </div>

      {tab === 'held' && picked.size > 0 && (
        <div className="flex flex-wrap items-center gap-2 rounded-xl border border-gray-200 bg-white p-3">
          <span className="text-sm text-gray-600">{picked.size} selected</span>
          <Button size="sm" loading={busy} onClick={() => run(() => heldLeadApi.mineMove(ids))}>✓ Make lead</Button>
          <select className="select !w-auto !py-1 text-sm" value={reason} onChange={e => setReason(e.target.value)}>
            <option value="">Not a lead — why?</option>
            {Object.entries(reasons).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
          </select>
          <Button size="sm" variant="secondary" disabled={!reason || busy} onClick={() => run(() => heldLeadApi.mineDiscard(ids, reason))}>✕ Not a lead</Button>
        </div>
      )}

      {rows === null ? <Spinner /> : rows.length === 0 ? (
        <EmptyState icon="🎉" title={tab === 'held' ? 'Nothing waiting for your check' : 'Nothing here yet'} desc={tab === 'held' ? 'New contacts that need a decision will appear here.' : ''} />
      ) : (
        <div className="space-y-2">
          {rows.map(r => (
            <div key={r.id} className="rounded-xl border border-gray-200 bg-white p-3">
              <div className="flex flex-wrap items-start gap-3">
                {tab === 'held' && <input type="checkbox" className="mt-1" checked={picked.has(r.id)} onChange={() => toggle(r.id)} />}
                <div className="min-w-0 flex-1">
                  <div className="flex flex-wrap items-center gap-2">
                    <span className="font-medium">{r.contact.name || phoneLabel(r.contact)}</span>
                    <span className="font-mono text-xs text-gray-500">{phoneLabel(r.contact)}</span>
                    <Badge variant="gray">{SOURCE[r.source] ?? r.source}</Badge>
                    {r.topic && <Badge variant={r.topic === 'lead_enquiry' ? 'green' : 'yellow'}>{TOPIC[r.topic] ?? r.topic}</Badge>}
                    {r.hits > 1 && <span className="text-xs text-gray-400">{r.hits} messages</span>}
                  </div>
                  {r.sample_text && <p className="mt-1 whitespace-pre-wrap break-words rounded-lg bg-gray-50 px-3 py-2 text-sm text-gray-700">{r.sample_text}</p>}
                  <p className="mt-1 text-xs text-gray-400">
                    {r.origin_label ? `${r.origin_label} · ` : ''}{r.last_captured_at ? fmt.date(r.last_captured_at) : ''}
                    {r.status === 'discarded' && r.discard_reason ? ` · ${reasons[r.discard_reason] ?? r.discard_reason}` : ''}
                    {r.status !== 'held' && r.result_note ? ` · ${r.result_note}` : ''}
                  </p>
                </div>
                <div className="flex shrink-0 flex-wrap gap-2">
                  <Button size="sm" variant="secondary" onClick={() => setView(r.contact)}>💬 Chat</Button>
                  <Button size="sm" variant="secondary" onClick={() => setOpen(o => { const n = new Set(o); n.has(r.id) ? n.delete(r.id) : n.add(r.id); return n })}>{open.has(r.id) ? 'Hide details' : '🔎 Same customer'}</Button>
                  {r.status === 'moved' && r.lead_id && <a className="text-sm text-brand-600 hover:underline self-center" href={`/crm/leads/${r.lead_id}`}>Open lead →</a>}
                  {tab === 'held' && <>
                    <Button size="sm" loading={busy} onClick={() => run(() => heldLeadApi.mineMove([r.id]))}>✓ Move to lead</Button>
                    <Button size="sm" variant="secondary" loading={busy} title="The issue is dealt with — close it without making a lead (no lead is counted, none is lost)" onClick={() => run(() => heldLeadApi.mineDiscard([r.id], 'solved'))}>✔ Solved</Button>
                    <select className="select !w-auto !py-1 text-sm" value="" disabled={busy}
                      onChange={e => e.target.value && run(() => heldLeadApi.mineDiscard([r.id], e.target.value))}>
                      <option value="">✕ Not a lead…</option>
                      {Object.entries(reasons).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                    </select>
                  </>}
                </div>
              </div>
              {open.has(r.id) && <div className="mt-2"><HeldRelated id={r.id} /></div>}
            </div>
          ))}
        </div>
      )}

      {view && <ContactInfoDrawer open contactId={view.id} fallbackName={view.name || ''} fallbackPhone={view.phone || ''} showChat onClose={() => setView(null)} />}
    </div>
  )
}
