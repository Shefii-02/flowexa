import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { exportXlsx as exportCsv } from '@/lib/exportCsv'
import { fmt } from '@/utils'
import { inputCls, PageTitle } from './hrPeople'

type Report = { run: { id: number; period: string; status: string }; rows: { name: string; gross: number; pf_employee: number; pf_employer: number; esi_employee: number; esi_employer: number; pt: number }[]; totals: Record<string, number> }

/** PF, ESI and professional tax per person for a payroll run — the amounts already on each payslip, ready to file or export. */
export default function HrStatutoryPage() {
  const [runs, setRuns] = useState<{ id: number; period: string; status: string }[]>([])
  const [id, setId] = useState('')
  const [rep, setRep] = useState<Report | null>(null)
  useEffect(() => { api.get('/hr/payroll/runs').then(r => { const d = r.data?.data ?? []; setRuns(d); if (d[0]) setId(String(d[0].id)) }).catch(() => toast.error('Could not load payroll runs.')) }, [])
  useEffect(() => { if (id) { setRep(null); api.get(`/hr/payroll/runs/${id}/statutory`).then(r => setRep(r.data)).catch(() => toast.error('Could not load the report.')) } }, [id])
  const m = (n: number) => '₹' + fmt.number(n)
  const csv = () => rep && exportCsv(`statutory-${rep.run.period}`, [['Employee', 'Gross', 'PF (employee)', 'PF (employer)', 'ESI (employee)', 'ESI (employer)', 'Professional tax'],
    ...rep.rows.map(r => [r.name, r.gross, r.pf_employee, r.pf_employer, r.esi_employee, r.esi_employer, r.pt]), ['Total', '', rep.totals.pf_employee, rep.totals.pf_employer, rep.totals.esi_employee, rep.totals.esi_employer, rep.totals.pt]])
  return (
    <div className="space-y-4">
      <PageTitle sub="From the PF / ESI / professional-tax amounts already on each payslip. Set who it applies to under Staff setup.">PF, ESI & PT report</PageTitle>
      <div className="flex gap-2 items-center">
        <select className={inputCls} value={id} onChange={e => setId(e.target.value)}>{runs.map(r => <option key={r.id} value={r.id}>{r.period} · {r.status}</option>)}</select>
        {rep && <button onClick={csv} className="text-sm px-3 py-1.5 rounded-lg border border-gray-200 bg-white hover:bg-gray-50">⬇ Export Excel</button>}
      </div>
      {runs.length === 0 && <p className="text-sm text-gray-400">No payroll runs yet.</p>}
      {rep && (rep.rows.length === 0 ? <p className="text-sm text-gray-500">No PF, ESI or PT on this run.</p> : (
        <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto">
          <table className="w-full text-sm"><thead className="text-xs text-gray-500 border-b border-gray-100"><tr><th className="text-left font-medium px-3 py-2">Employee</th>{['Gross', 'PF emp.', 'PF empr.', 'ESI emp.', 'ESI empr.', 'PT'].map(h => <th key={h} className="text-right font-medium px-3">{h}</th>)}</tr></thead>
            <tbody>{rep.rows.map(r => <tr key={r.name} className="border-b border-gray-50"><td className="px-3 py-1.5 font-medium">{r.name}</td>{[r.gross, r.pf_employee, r.pf_employer, r.esi_employee, r.esi_employer, r.pt].map((v, i) => <td key={i} className="px-3 text-right">{m(v)}</td>)}</tr>)}
              <tr className="font-semibold bg-gray-50"><td className="px-3 py-2">Total</td><td /><td className="px-3 text-right">{m(rep.totals.pf_employee)}</td><td className="px-3 text-right">{m(rep.totals.pf_employer)}</td><td className="px-3 text-right">{m(rep.totals.esi_employee)}</td><td className="px-3 text-right">{m(rep.totals.esi_employer)}</td><td className="px-3 text-right">{m(rep.totals.pt)}</td></tr></tbody></table>
        </div>))}
    </div>
  )
}
