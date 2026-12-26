// Staff ledger: every credit, reversal and adjustment, with its status history. Nothing is deleted — mistakes are corrected with a reversal or an adjustment.
import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { payoutApi, type LedgerRow } from '@/api'
import { Button, Spinner } from '@/components/ui'
import { fmt, getError } from '@/utils'
import { usePermission } from '@/store'

const STATUS_TONE: Record<string, string> = { pending: 'bg-amber-50 text-amber-700', earned: 'bg-sky-50 text-sky-700', approved: 'bg-indigo-50 text-indigo-700', paid: 'bg-emerald-50 text-emerald-700', reversed: 'bg-red-50 text-red-700' }
const inr = (v: string | number | null) => (v == null ? '—' : `₹${Number(v).toLocaleString('en-IN', { maximumFractionDigits: 2 })}`)

export default function LedgerPanel() {
  const canManage = usePermission('leads.manage')
  const [rows, setRows] = useState<LedgerRow[] | null>(null)
  const [status, setStatus] = useState('')
  const [staff, setStaff] = useState('')
  const [people, setPeople] = useState<{ id: number; name: string }[]>([])
  const [picked, setPicked] = useState<number[]>([])
  const [open, setOpen] = useState<number | null>(null)
  const [events, setEvents] = useState<any[]>([])
  const [adj, setAdj] = useState<{ user: string; points: string; amount: string; reason: string } | null>(null)
  const [payouts, setPayouts] = useState<{ id: number; reference: string; status: string; total: string }[]>([])
  const [busy, setBusy] = useState(false)

  const load = useCallback(() => {
    payoutApi.ledger({ status: status || undefined, user_id: staff || undefined }).then((r) => setRows(r.data.rows)).catch((e) => toast.error(getError(e)))
    if (canManage) payoutApi.payouts().then((r) => setPayouts(r.data.payouts)).catch(() => undefined)
  }, [status, staff, canManage])
  useEffect(load, [load])
  useEffect(() => { api.get('/staff/performance').then((r) => setPeople(r.data.performance ?? [])).catch(() => undefined) }, [])

  const run = async (fn: () => Promise<unknown>, ok: string) => { setBusy(true); try { await fn(); toast.success(ok); setPicked([]); load() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) } }
  const show = async (id: number) => { if (open === id) { setOpen(null); return } setOpen(id); setEvents([]); const r = await payoutApi.entryHistory(id).catch(() => null); setEvents(r?.data.events ?? []) }
  const reverse = (e: LedgerRow) => { const reason = window.prompt('Reason for the reversal (required)'); if (!reason?.trim()) return; const amt = window.prompt('Amount to reverse — leave empty for everything that is left', ''); void run(() => payoutApi.reverse(e.id, reason, amt ? Number(amt) : undefined), 'Reversal posted') }

  if (!rows) return <div className="card p-6"><Spinner /></div>
  return (
    <div className="space-y-4">
      <div className="flex flex-wrap gap-2 items-center">
        {canManage && <select className="select w-48" value={staff} onChange={(e) => setStaff(e.target.value)}><option value="">All staff</option>{people.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select>}
        <select className="select w-40" value={status} onChange={(e) => setStatus(e.target.value)}><option value="">Any status</option>{['pending', 'earned', 'approved', 'paid', 'reversed'].map((s) => <option key={s}>{s}</option>)}</select>
        {canManage && <>
          <Button variant="secondary" disabled={!picked.length || busy} onClick={() => void run(() => payoutApi.createPayout(picked), 'Payout created')}>Create payout from {picked.length} selected</Button>
          <Button variant="secondary" onClick={() => setAdj({ user: '', points: '', amount: '', reason: '' })}>+ Manual adjustment</Button></>}
      </div>

      {adj && (
        <div className="card p-4 flex flex-wrap gap-2 items-end">
          <select className="select" value={adj.user} onChange={(e) => setAdj({ ...adj, user: e.target.value })}><option value="">Staff…</option>{people.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select>
          <input className="input w-24" placeholder="Points ±" value={adj.points} onChange={(e) => setAdj({ ...adj, points: e.target.value })} />
          <input className="input w-28" placeholder="Amount ± ₹" value={adj.amount} onChange={(e) => setAdj({ ...adj, amount: e.target.value })} />
          <input className="input flex-1 min-w-[180px]" placeholder="Reason (required)" value={adj.reason} onChange={(e) => setAdj({ ...adj, reason: e.target.value })} />
          <Button disabled={busy || !adj.user || !adj.reason.trim()} onClick={() => void run(() => payoutApi.adjust({ user_id: Number(adj.user), points: Number(adj.points || 0), amount: Number(adj.amount || 0), reason: adj.reason }), 'Adjustment posted').then(() => setAdj(null))}>Post</Button>
          <Button variant="secondary" onClick={() => setAdj(null)}>Cancel</Button>
        </div>
      )}

      <div className="card overflow-x-auto">
        <table className="w-full text-xs"><thead><tr className="text-left text-gray-500">{canManage && <th className="p-2" />}<th className="p-2">Date</th><th className="p-2">Staff</th><th className="p-2">Lead</th><th className="p-2">Role</th><th className="p-2">Type</th><th className="p-2 text-right">Points</th><th className="p-2 text-right">Commission</th><th className="p-2">Status</th><th className="p-2">Policy</th><th className="p-2" /></tr></thead>
          <tbody>{rows.length === 0 && <tr><td colSpan={11} className="p-6 text-center text-gray-400">Nothing in the ledger yet.</td></tr>}
            {rows.map((e) => (<>
              <tr key={e.id} className="border-t border-gray-100">
                {canManage && <td className="p-2">{e.status === 'approved' && !e.payout_id && e.txn_type !== 'reversal' ? <input type="checkbox" checked={picked.includes(e.id)} onChange={(x) => setPicked(x.target.checked ? [...picked, e.id] : picked.filter((i) => i !== e.id))} /> : null}</td>}
                <td className="p-2 whitespace-nowrap">{fmt.date(e.txn_date as any)}</td><td className="p-2">{e.user_name ?? `#${e.user_id}`}</td><td className="p-2">{e.lead_id ? `#${e.lead_id}` : '—'}</td><td className="p-2">{e.role?.replace('_', ' ') ?? '—'}</td><td className="p-2">{e.txn_type}</td>
                <td className="p-2 text-right">{Number(e.points) ? Number(e.points) : '—'}</td><td className="p-2 text-right">{Number(e.amount ?? 0) ? inr(e.amount) : e.amount == null ? '—' : '—'}</td>
                <td className="p-2"><span className={`rounded px-1.5 py-0.5 ${STATUS_TONE[e.status] ?? ''}`}>{e.status}</span></td><td className="p-2">{e.policy_version ? `v${e.policy_version}` : '—'}</td>
                <td className="p-2 whitespace-nowrap space-x-2"><button type="button" className="text-brand-600 hover:underline" onClick={() => void show(e.id)}>History</button>
                  {canManage && e.status === 'pending' && <button type="button" className="text-brand-600 hover:underline" onClick={() => void run(() => payoutApi.move(e.id, 'earned'), 'Marked earned')}>Earned</button>}
                  {canManage && ['pending', 'earned'].includes(e.status) && <button type="button" className="text-brand-600 hover:underline" onClick={() => void run(() => payoutApi.move(e.id, 'approved'), 'Approved')}>Approve</button>}
                  {canManage && e.txn_type === 'credit' && e.status !== 'reversed' && <button type="button" className="text-red-600 hover:underline" onClick={() => reverse(e)}>Reverse</button>}</td>
              </tr>
              {open === e.id && <tr key={`h${e.id}`}><td colSpan={11} className="bg-gray-50 p-2 text-gray-600">{events.length === 0 ? <Spinner /> : events.map((v, i) => <div key={i}>{v.from_status ?? 'created'} → <b>{v.to_status}</b> · {fmt.date(v.created_at as any)}{v.note ? ` · ${v.note}` : ''}{e.note ? '' : ''}</div>)}{e.note && <div className="text-gray-500">Note: {e.note}</div>}</td></tr>}
            </>))}</tbody></table>
      </div>

      {canManage && payouts.length > 0 && (
        <div className="card divide-y divide-gray-100"><p className="px-4 py-3 text-sm font-semibold text-gray-800">Payouts</p>
          {payouts.map((p) => <div key={p.id} className="flex items-center gap-3 px-4 py-2 text-xs"><span className="flex-1 font-medium">{p.reference}</span><span>{inr(p.total)}</span><span className="rounded bg-gray-100 px-1.5 py-0.5">{p.status}</span>
            {p.status === 'draft' && <button type="button" className="text-brand-600 hover:underline" onClick={() => void run(() => payoutApi.authorize(p.id), 'Authorized')}>Authorize</button>}
            {p.status !== 'paid' && <button type="button" className="text-emerald-700 hover:underline" onClick={() => void run(() => payoutApi.pay(p.id), 'Marked paid')}>Mark paid</button>}</div>)}
        </div>
      )}
    </div>
  )
}
