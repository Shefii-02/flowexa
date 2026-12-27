// src/pages/leads/InstallmentsPage.tsx
// Installment follow-ups: who has to pay what, overdue / due today / upcoming / paid. (HR's rules for how installments count toward targets are under HR → Administration → Installment Rules.)
import { usePermission } from '@/store'
import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { installmentApi, staffApi } from '@/api'
import { Badge, Button, EmptyState, Spinner } from '@/components/ui'
import { getError } from '@/utils'
import { pid } from '@/lib/publicId'

const money = (n: any) => (n === null || n === undefined || n === '' ? '—' : `₹${Number(n).toLocaleString('en-IN', { maximumFractionDigits: 2 })}`)
const day = (d?: string | null) => (d ? new Date(d).toLocaleDateString('en-IN', { day: 'numeric', month: 'short', year: 'numeric' }) : '—')
const VIEWS = [['overdue', 'Overdue'], ['today', 'Due today'], ['upcoming', 'Upcoming'], ['paid', 'Paid / waived'], ['all', 'All'], ['nobody', 'No one following']] as const

export default function InstallmentsPage() {
  const [view, setView] = useState<string>('overdue')
  const [mine, setMine] = useState(false)
  const [rows, setRows] = useState<any[] | null>(null)
  const [isHr, setIsHr] = useState(false)
  const [canSwitch, setCanSwitch] = useState(false)
  const [partyTerm, setPartyTerm] = useState('Customer')
  const [picked, setPicked] = useState<number[]>([])
  const [staff, setStaff] = useState<{ id: number; name: string }[]>([])
  const [to, setTo] = useState('')
  const [moving, setMoving] = useState(false)
  const canStaff = usePermission('staff.view')   // the staff list only feeds the "reassign" picker — a role without staff.view must still open its own instalments
  useEffect(() => { if (!canStaff) return; staffApi.list({ per_page: 200 }).then((r) => setStaff((r.data.data ?? r.data.staff ?? []).filter((x: any) => x.is_active !== false).map((x: any) => ({ id: x.id, name: x.name })))).catch(() => {}) }, [canStaff])
  const load = useCallback(() => {
    setRows(null); setPicked([])
    installmentApi.settings().then((r) => setPartyTerm(r.data?.data?.party_term || 'Customer')).catch(() => {})
    installmentApi.list({ view, mine: mine ? 1 : undefined }).then((r) => { setRows(r.data.data ?? []); setIsHr(!!r.data.is_hr); setCanSwitch(!!r.data.can_switch) }).catch((e) => { toast.error(getError(e)); setRows([]) })
  }, [view, mine])
  useEffect(() => { load() }, [load])
  const open = (rows ?? []).filter((r) => r.status !== 'paid' && r.status !== 'waived')
  const allPicked = open.length > 0 && open.every((r) => picked.includes(r.id))
  const toggle = (id: number) => setPicked((p) => (p.includes(id) ? p.filter((x) => x !== id) : [...p, id]))
  const move = async () => {
    setMoving(true)
    try {
      const r = await installmentApi.bulkAssign(picked, to === '' || to === 'none' || to === 'nobody' ? null : +to, to === 'nobody')
      toast.success(`${r.data.updated} installment${r.data.updated === 1 ? '' : 's'} moved.`); setTo(''); load()
    } catch (e) { toast.error(getError(e)) } finally { setMoving(false) }
  }
  const totalBal = (rows ?? []).reduce((a, r) => a + (r.status === 'paid' || r.status === 'waived' ? 0 : r.balance), 0)

  return (
    <div className="space-y-5">
      <div className="flex items-center justify-between">
        <div><h1 className="page-title">Installment follow-ups</h1><p className="page-sub">Collect what students still owe — payments, promises and who is chasing</p></div>
        {isHr && <Link to="/crm/installments/rules"><Button variant="secondary">Installment rules →</Button></Link>}   {/* the rules page works with or without the HR service (owner / HR manager) */}
      </div>

      <div className="flex flex-wrap items-center gap-1 border-b border-gray-200">
        {VIEWS.filter(([k]) => k !== 'nobody' || isHr).map(([k, label]) => <button key={k} onClick={() => setView(k)} className={`px-4 py-2 text-sm -mb-px border-b-2 ${view === k ? 'border-brand-600 text-brand-700 font-medium' : 'border-transparent text-gray-500 hover:text-gray-700'}`}>{label}</button>)}
        {isHr && <label className="ml-auto flex items-center gap-2 text-xs text-gray-500"><input type="checkbox" checked={mine} onChange={(e) => setMine(e.target.checked)} /> Only mine</label>}
      </div>

      {rows === null ? <div className="p-10 flex justify-center"><Spinner /></div> : rows.length === 0 ? <EmptyState icon="💸" title="Nothing here" desc="No installments in this view." /> : (
        <div className="card table-wrapper">
          <div className="px-5 py-2 text-xs text-gray-500">{rows.length} installment{rows.length > 1 ? 's' : ''}{view !== 'paid' && <> · balance to collect <b>{money(totalBal)}</b></>}</div>
          {canSwitch && picked.length > 0 && (
            <div className="mx-5 mb-2 flex flex-wrap items-center gap-2 rounded-lg bg-indigo-50 border border-indigo-100 px-3 py-2 text-sm">
              <b>{picked.length}</b> selected — switch follow-up to
              <select className="input w-56" value={to} onChange={(e) => setTo(e.target.value)}>
                <option value="">Choose…</option><option value="none">Back to the lead owner (default)</option>{isHr && <option value="nobody">No one — only HR can act on it</option>}{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}
              </select>
              <Button size="sm" onClick={move} loading={moving} disabled={to === ''}>Switch</Button>
              <button className="text-xs text-gray-500 hover:underline" onClick={() => setPicked([])}>Clear</button>
            </div>
          )}
          <table className="table"><thead><tr>{canSwitch && <th className="w-8"><input type="checkbox" checked={allPicked} onChange={() => setPicked(allPicked ? [] : open.map((r) => r.id))} title="Select all open" /></th>}<th>{partyTerm}</th><th>Installment</th><th>Due</th><th>Amount</th><th>Paid</th><th>Balance</th><th>Status</th><th>Follow-up by</th><th>Last follow-up</th><th /></tr></thead>
            <tbody>
              {rows.map((i) => (
                <tr key={i.id}>
                  {canSwitch && <td>{i.status !== 'paid' && i.status !== 'waived' && <input type="checkbox" checked={picked.includes(i.id)} onChange={() => toggle(i.id)} />}</td>}
                  <td><p className="font-medium text-gray-900">{i.contact_name || i.contact_phone || `Lead #${i.lead_id}`}</p><p className="text-xs text-gray-400">{i.contact_phone}</p></td>
                  <td>#{i.seq}</td>
                  <td className="whitespace-nowrap">{day(i.due_date)}{i.overdue && <div className="text-[11px] text-red-500">{i.days_overdue} days late</div>}</td>
                  <td>{money(i.amount)}{i.late_fee > 0 && <div className="text-[11px] text-red-500">+{money(i.late_fee)} fee</div>}</td>
                  <td className="text-green-700">{money(i.paid)}</td><td className="font-medium">{money(i.balance)}</td>
                  <td><Badge variant={i.overdue ? 'red' : i.status === 'paid' ? 'green' : i.status === 'partial' ? 'yellow' : i.status === 'waived' ? 'gray' : 'blue'}>{i.overdue ? 'overdue' : i.status}</Badge>{i.promised_on && i.status !== 'paid' && <div className="text-[11px] text-gray-400">promised {day(i.promised_on)}</div>}</td>
                  <td className="text-gray-600">{i.assigned_name || i.owner_name || '—'}</td>
                  <td className="text-xs text-gray-400">{i.last_followup_at ? day(i.last_followup_at) : '—'}</td>
                  <td><Link to={`/crm/leads/${pid(i.lead_id)}`} className="text-xs text-brand-600 hover:underline whitespace-nowrap">Open lead ›</Link></td>
                </tr>
              ))}
            </tbody></table>
        </div>
      )}
    </div>
  )
}
