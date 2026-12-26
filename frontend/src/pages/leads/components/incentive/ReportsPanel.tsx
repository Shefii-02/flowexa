// The twelve admin reports, with filters and CSV / Excel download.
import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { payoutApi, type ReportResult } from '@/api'
import { Spinner } from '@/components/ui'
import { getError } from '@/utils'

const REPORTS: [string, string][] = [['staff_incentive', 'Staff-wise incentive'], ['staff_commission', 'Staff-wise commission'], ['admission_attribution', 'Admission attribution'], ['ownership_history', 'Lead ownership history'], ['temporary_assignment', 'Temporary assignment'], ['course_commission', 'Course-wise commission'],
  ['installment_commission', 'Installment-wise commission'], ['monthly_performance', 'Monthly staff performance'], ['pending_commission', 'Pending commission'], ['payout', 'Commission payout'], ['refund_reversal', 'Refund and reversal'], ['adjustment_audit', 'Manual adjustment and audit']]

export default function ReportsPanel() {
  const [key, setKey] = useState(REPORTS[0][0])
  const [f, setF] = useState<Record<string, string>>({})
  const [res, setRes] = useState<ReportResult | null>(null)
  const [people, setPeople] = useState<{ id: number; name: string }[]>([])
  const [courses, setCourses] = useState<{ id: number; title: string }[]>([])
  const params = () => Object.fromEntries(Object.entries(f).filter(([, v]) => v))
  const load = () => { setRes(null); payoutApi.report(key, params()).then((r) => setRes(r.data)).catch((e) => { toast.error(getError(e)); setRes({ title: '', columns: [], rows: [] }) }) }
  useEffect(load, [key]) // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => {
    api.get('/staff/performance').then((r) => setPeople(r.data.performance ?? [])).catch(() => undefined)
    api.get('/listings', { params: { per_page: 200 } }).then((r) => setCourses((r.data.data ?? r.data.listings ?? []).map((l: any) => ({ id: l.id, title: l.title })))).catch(() => undefined)
  }, [])

  const download = async (format: 'csv' | 'xls') => {
    try {
      const r = await payoutApi.download(key, params(), format)
      const url = URL.createObjectURL(r.data as Blob); const a = document.createElement('a'); a.href = url; a.download = `${key}.${format}`; a.click(); URL.revokeObjectURL(url)
    } catch (e) { toast.error('Export not allowed or failed — check Advanced settings.') }
  }
  const set = (k: string, v: string) => setF((p) => ({ ...p, [k]: v }))
  return (
    <div className="space-y-3">
      <div className="flex flex-wrap gap-2 items-end">
        <select className="select w-64" value={key} onChange={(e) => setKey(e.target.value)}>{REPORTS.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select>
        <label className="text-xs text-gray-500">From<input type="date" className="input block" value={f.from ?? ''} onChange={(e) => set('from', e.target.value)} /></label>
        <label className="text-xs text-gray-500">To<input type="date" className="input block" value={f.to ?? ''} onChange={(e) => set('to', e.target.value)} /></label>
        <select className="select w-40" value={f.staff ?? ''} onChange={(e) => set('staff', e.target.value)}><option value="">All staff</option>{people.map((p) => <option key={p.id} value={p.id}>{p.name}</option>)}</select>
        <select className="select w-40" value={f.course ?? ''} onChange={(e) => set('course', e.target.value)}><option value="">All courses</option>{courses.map((p) => <option key={p.id} value={p.id}>{p.title}</option>)}</select>
        <select className="select w-40" value={f.role ?? ''} onChange={(e) => set('role', e.target.value)}><option value="">Any role</option><option value="owner">Owner</option><option value="follow_up">Follow-up</option><option value="closer">Closer</option><option value="receiver">Receiver</option></select>
        <select className="select w-40" value={f.admission_status ?? ''} onChange={(e) => set('admission_status', e.target.value)}><option value="">Any admission</option><option value="approved">Approved</option><option value="awaiting">Awaiting</option><option value="rejected">Rejected</option></select>
        <select className="select w-40" value={f.payment_status ?? ''} onChange={(e) => set('payment_status', e.target.value)}><option value="">Any payment</option><option value="collected">Collected payment</option><option value="admission">On admission</option></select>
        <select className="select w-40" value={f.commission_status ?? ''} onChange={(e) => set('commission_status', e.target.value)}><option value="">Any commission status</option>{['pending', 'earned', 'approved', 'paid', 'reversed', 'draft', 'authorized'].map((s) => <option key={s}>{s}</option>)}</select>
        <button type="button" className="btn-primary" onClick={load}>Apply</button>
        <button type="button" className="text-sm text-brand-600 hover:underline" onClick={() => void download('csv')}>CSV</button>
        <button type="button" className="text-sm text-brand-600 hover:underline" onClick={() => void download('xls')}>Excel</button>
      </div>
      {!res ? <div className="card p-6"><Spinner /></div> : (
        <div className="card overflow-x-auto"><table className="w-full text-xs"><thead><tr className="text-left text-gray-500">{res.columns.map((c) => <th key={c} className="p-2 whitespace-nowrap">{c}</th>)}</tr></thead>
          <tbody>{res.rows.length === 0 && <tr><td colSpan={Math.max(1, res.columns.length)} className="p-6 text-center text-gray-400">No rows for these filters.</td></tr>}
            {res.rows.map((r, i) => <tr key={i} className="border-t border-gray-100">{r.map((v, j) => <td key={j} className="p-2 whitespace-nowrap">{typeof v === 'boolean' ? (v ? 'Yes' : 'No') : v}</td>)}</tr>)}</tbody></table></div>
      )}
    </div>
  )
}
