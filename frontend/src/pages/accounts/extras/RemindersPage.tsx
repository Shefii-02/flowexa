import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import AccountsPageFrame from '../components/AccountsPageFrame'
import { useCanManage } from '../shared'
import { day, Empty } from './shared'

type R = { id: number; party: string; phone: string | null; message: string; status: 'pending' | 'approved' | 'sent' | 'skipped'; suggested_on: string; whatsapp_url: string | null }

/** Payment reminders: drafted for customers with overdue invoices — and sent only after a person reads, edits and approves each one. */
function RemindersView() {
  const canManage = useCanManage()
  const [rows, setRows] = useState<R[] | null>(null); const [edit, setEdit] = useState<Record<number, string>>({}); const [busy, setBusy] = useState(false)
  const load = useCallback(() => { api.get('/accounts/reminders').then(r => setRows(r.data.data)).catch(() => setRows([])) }, [])
  useEffect(() => { load() }, [load])
  const suggest = async () => { setBusy(true); try { const r = await api.post('/accounts/reminders/suggest'); toast.success(r.data.message); load() } catch { toast.error('Could not draft reminders.') } finally { setBusy(false) } }
  const act = async (r: R, a: 'approve' | 'sent' | 'skip') => {
    try {
      if (a === 'approve' && edit[r.id] !== undefined && edit[r.id] !== r.message) await api.patch(`/accounts/reminders/${r.id}`, { message: edit[r.id] })
      const x = await api.post(`/accounts/reminders/${r.id}/${a}`); toast.success(x.data.message); if (x.data.whatsapp_url) window.open(x.data.whatsapp_url, '_blank'); load()
    } catch (e: any) { toast.error(e?.response?.data?.message ?? 'Could not do that.') }
  }
  return (
    <div className="space-y-4">
      <div className="flex items-center gap-3"><p className="text-sm text-gray-500 flex-1">Nothing is sent automatically. Review each message, edit it if you like, then approve — WhatsApp opens with it ready to send from your own number.</p>
        {canManage && <button onClick={suggest} disabled={busy} className="px-3 py-1.5 rounded-lg bg-indigo-600 text-white text-sm disabled:opacity-50">Draft reminders for overdue customers</button>}</div>
      {rows === null && <div className="flex justify-center py-10"><Spinner /></div>}
      {rows?.length === 0 && <Empty>No reminders waiting.</Empty>}
      <div className="grid lg:grid-cols-2 gap-3">
        {rows?.map(r => (
          <div key={r.id} className="bg-white border border-gray-200 rounded-xl p-4 space-y-2">
            <div className="flex justify-between"><p className="text-sm font-semibold text-gray-900">{r.party}{r.phone && <span className="text-xs font-normal text-gray-400"> · {r.phone}</span>}</p><span className={`text-xs px-2 py-0.5 rounded-full ${r.status === 'pending' ? 'bg-amber-50 text-amber-700' : 'bg-blue-50 text-blue-700'}`}>{r.status === 'pending' ? 'Waiting for approval' : 'Approved — not sent yet'}</span></div>
            <textarea rows={7} readOnly={r.status !== 'pending' || !canManage} value={edit[r.id] ?? r.message} onChange={e => setEdit({ ...edit, [r.id]: e.target.value })} className="w-full text-sm border border-gray-200 rounded-lg p-2 font-sans" />
            <div className="flex items-center gap-3 text-xs"><span className="text-gray-400">Drafted {day(r.suggested_on)}</span><span className="flex-1" />
              {canManage && r.status === 'pending' && <><button onClick={() => act(r, 'skip')} className="text-gray-500 hover:underline">Skip</button><button onClick={() => act(r, 'approve')} className="px-3 py-1.5 rounded-lg bg-green-600 text-white text-sm">Approve & open WhatsApp</button></>}
              {canManage && r.status === 'approved' && <>{r.whatsapp_url && <a href={r.whatsapp_url} target="_blank" rel="noreferrer" className="text-indigo-600 hover:underline">Open WhatsApp</a>}<button onClick={() => act(r, 'sent')} className="px-3 py-1.5 rounded-lg bg-indigo-600 text-white text-sm">Mark as sent</button></>}</div>
          </div>))}
      </div>
    </div>
  )
}
export default function RemindersPage() { return <AccountsPageFrame path="reminders"><RemindersView /></AccountsPageFrame> }
