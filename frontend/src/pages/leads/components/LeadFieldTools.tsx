// Two buttons for the lead page: "📍 Check in" (a GPS stamp at the customer's place, logged as a visit) and "💬 Quick message" (price list, brochure,
// payment link … picked from a list, opened in WhatsApp and logged on the lead). Managers keep the quick-message list.
import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { accountsApi } from '@/api'
import { Button, Modal } from '@/components/ui'
import { confirmDialog } from '@/lib/confirmDialog'
import { getError } from '@/utils'

const cls = 'flex items-center justify-center gap-1.5 rounded-lg border px-2 py-2 text-xs font-medium'

export function CheckInButton({ leadId, onDone }: { leadId: number; onDone?: () => void }) {
  const [busy, setBusy] = useState(false)
  const go = () => {
    if (!navigator.geolocation) { toast.error('This browser cannot share a location.'); return }
    setBusy(true)
    navigator.geolocation.getCurrentPosition(async (pos) => {
      try {
        const note = window.prompt('Visit note (optional)') ?? ''
        await api.post(`/leads/${leadId}/visits`, { lat: pos.coords.latitude, lng: pos.coords.longitude, accuracy: pos.coords.accuracy, note: note.trim() || undefined })
        toast.success('📍 Visit checked in.'); onDone?.()
      } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
    }, (err) => { setBusy(false); toast.error(err.code === 1 ? 'Allow location access to check in.' : 'Could not get your location.') }, { enableHighAccuracy: true, timeout: 15000 })
  }
  return <button type="button" onClick={go} disabled={busy} className={`${cls} border-orange-200 bg-orange-50 text-orange-800 hover:bg-orange-100 disabled:opacity-50`}>{busy ? 'Locating…' : '📍 Check in (visit)'}</button>
}

/** "🧾 Quotation" — the lead's customer in Accounts (made if new), then the new-quotation form with them chosen. Shown to people who can use Accounts. */
export function QuotationButton({ leadId }: { leadId: number }) {
  const [busy, setBusy] = useState(false)
  const go = async () => {
    setBusy(true)
    try { const { data } = await accountsApi.customerFromLead(leadId); if (data.created) toast.success(`${data.name} added as an Accounts customer.`); try { if (data.item) sessionStorage.setItem('quote_prefill', JSON.stringify(data.item)) } catch { /* private mode */ }; window.location.assign(`/accounts/sales/quotations?customer=${data.ledger_id}`) }
    catch (e) { toast.error(getError(e)); setBusy(false) }
  }
  return <button type="button" onClick={go} disabled={busy} className={`${cls} border-violet-200 bg-violet-50 text-violet-800 hover:bg-violet-100 disabled:opacity-50`}>{busy ? 'Opening…' : '🧾 Quotation'}</button>
}

type Msg = { id: number; title: string; body: string }
export function QuickMessageButton({ leadId, phone, name, staff, company, onDone }: { leadId: number; phone: string; name: string; staff?: string; company?: string; onDone?: () => void }) {
  const [open, setOpen] = useState(false)
  const [rows, setRows] = useState<Msg[]>([])
  const [manage, setManage] = useState(false)
  const [edit, setEdit] = useState<{ id?: number; title: string; body: string } | null>(null)
  const load = () => api.get('/leads/quick-messages').then(r => { setRows(r.data.data ?? []); setManage(!!r.data.can_manage) }).catch(() => {})
  useEffect(() => { if (open) load() }, [open])
  const fill = (t: string) => t.replace(/\{name\}/gi, name.split(' ')[0] || 'there').replace(/\{staff\}/gi, staff ?? '').replace(/\{company\}/gi, company ?? '')
  const send = async (m: Msg) => {
    const digits = phone.replace(/\D/g, '')
    window.open(`https://wa.me/${digits}?text=${encodeURIComponent(fill(m.body))}`, '_blank')
    try { await api.post(`/leads/${leadId}/activities`, { kind: 'whatsapp', outcome: 'connected', notes: `Sent quick message “${m.title}”` }); onDone?.() } catch { /* the message was opened; the log is a bonus */ }
    setOpen(false)
  }
  const save = async () => {
    if (!edit) return
    try { edit.id ? await api.put(`/leads/quick-messages/${edit.id}`, edit) : await api.post('/leads/quick-messages', edit); setEdit(null); load() } catch (e) { toast.error(getError(e)) }
  }
  return (
    <>
      <button type="button" onClick={() => setOpen(true)} className={`${cls} border-green-200 bg-green-50 text-green-800 hover:bg-green-100`}>💬 Quick message</button>
      <Modal open={open} onClose={() => setOpen(false)} title="Send a quick message" size="md">
        <div className="space-y-2">
          {rows.length === 0 && <p className="text-sm text-gray-400 py-4 text-center">{manage ? 'No quick messages yet — add your price list, brochure or payment link below.' : 'No quick messages have been set up yet — ask your manager.'}</p>}
          {rows.map(m => (
            <div key={m.id} className="border border-gray-200 rounded-xl p-3">
              <div className="flex items-center justify-between gap-2"><b className="text-sm text-gray-900">{m.title}</b>
                <div className="flex gap-2">{manage && <><button className="text-xs text-gray-500 hover:underline" onClick={() => setEdit(m)}>Edit</button>
                  <button className="text-xs text-red-500 hover:underline" onClick={async () => { if (await confirmDialog(`Delete “${m.title}”?`)) { await api.delete(`/leads/quick-messages/${m.id}`); load() } }}>Delete</button></>}
                  <Button size="sm" onClick={() => send(m)}>Send on WhatsApp</Button></div></div>
              <p className="text-xs text-gray-500 mt-1 whitespace-pre-wrap line-clamp-3">{fill(m.body)}</p>
            </div>))}
          {manage && !edit && <button className="text-sm text-indigo-600 hover:underline" onClick={() => setEdit({ title: '', body: '' })}>+ Add a quick message</button>}
          {edit && (
            <div className="border border-indigo-200 bg-indigo-50/40 rounded-xl p-3 space-y-2">
              <input className="input w-full" placeholder="Title (e.g. Price list)" maxLength={80} value={edit.title} onChange={e => setEdit({ ...edit, title: e.target.value })} />
              <textarea className="textarea w-full" rows={4} maxLength={2000} placeholder="Hi {name}, here is our price list: https://…  — {staff}, {company}" value={edit.body} onChange={e => setEdit({ ...edit, body: e.target.value })} />
              <p className="text-[11px] text-gray-400">{'{name}'} = the customer's first name · {'{staff}'} = you · {'{company}'} = your business</p>
              <div className="flex gap-2 justify-end"><Button variant="secondary" size="sm" onClick={() => setEdit(null)}>Cancel</Button><Button size="sm" disabled={!edit.title.trim() || !edit.body.trim()} onClick={save}>Save</Button></div>
            </div>)}
        </div>
      </Modal>
    </>
  )
}
