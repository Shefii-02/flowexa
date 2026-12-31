// HR Admin → Attendance Register — the monthly muster roll (one row per person, one cell per day), a CSV download, and a CSV upload to backfill days.
import { useCallback, useEffect, useRef, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { downloadBlob, thisMonth } from '@/utils'
import { PageHeader, Modal, err, inp } from './hrShared'
import { ListSkeleton } from '@/components/ui'

const TONE: Record<string, string> = { P: 'bg-green-100 text-green-700', A: 'bg-red-100 text-red-700', HD: 'bg-amber-100 text-amber-700', L: 'bg-blue-100 text-blue-700', WO: 'bg-gray-100 text-gray-500', H: 'bg-purple-100 text-purple-700', '—': 'text-gray-300' }
const SAMPLE = 'staff,date,in,out,status,note\nanjali@example.com,2026-12-08,09:30,18:15,,\nRahul Menon,2026-12-09,,,absent,No show\n'

export default function HrAttendanceRegisterPage() {
  const [month, setMonth] = useState(thisMonth())
  const [data, setData] = useState<any>(null)
  const [importing, setImporting] = useState(false)
  const load = useCallback(() => { setData(null); api.get('/hr/attendance/register', { params: { month } }).then(r => setData(r.data)).catch(e => toast.error(err(e))) }, [month])
  useEffect(() => { load() }, [load])
  const csv = async () => { try { const r = await api.get('/hr/attendance/register', { params: { month, format: 'csv' }, responseType: 'blob' }); downloadBlob(r.data, `attendance-register-${month}.csv`) } catch (e) { toast.error(err(e)) } }

  return (
    <div className="p-6 mx-auto space-y-4">
      <PageHeader icon="📋" title="Attendance Register" sub="The month at a glance — who was present, absent, on leave or off, day by day" />
      <div className="flex flex-wrap items-center gap-2">
        <input type="month" value={month} max={thisMonth()} onChange={e => setMonth(e.target.value)} className={inp} />
        <button onClick={async () => { try { const r = await api.get('/hr/attendance/export', { params: { month }, responseType: 'blob' }); downloadBlob(new Blob([r.data]), `attendance-register-${month}.xlsx`) } catch (e) { toast.error(err(e)) } }} className="text-sm border border-gray-200 rounded-lg px-3 py-2">⬇ Excel (with totals)</button>
        <button onClick={csv} className="text-sm border border-gray-200 rounded-lg px-3 py-2">⬇ CSV</button>
        <button onClick={() => window.print()} className="text-sm border border-gray-200 rounded-lg px-3 py-2">🖨 Print</button>
        <button onClick={() => setImporting(true)} className="text-sm bg-indigo-600 text-white rounded-lg px-3 py-2">⬆ Import attendance (CSV)</button>
      </div>
      {!data ? <ListSkeleton rows={4} /> : (
        <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto">
          <table className="text-xs border-collapse">
            <thead><tr className="text-gray-500">
              <th className="p-2 text-left sticky left-0 bg-white min-w-[150px]">Staff</th>
              {data.days.map((d: any) => <th key={d.date} title={data.holidays[d.date] ?? d.dow} className={`px-1 py-1 text-center w-8 ${data.holidays[d.date] ? 'text-purple-600' : ''}`}><div>{d.day}</div><div className="font-normal text-[9px]">{d.dow.slice(0, 2)}</div></th>)}
              {['P', 'HD', 'L', 'A', 'WO', 'Late'].map(h => <th key={h} className="px-2 text-center">{h}</th>)}
            </tr></thead>
            <tbody>
              {data.rows.map((r: any) => (
                <tr key={r.user_id} className="border-t border-gray-50">
                  <td className="p-2 sticky left-0 bg-white font-medium whitespace-nowrap">{r.name}{r.department && <span className="text-gray-400 font-normal"> · {r.department}</span>}</td>
                  {data.days.map((d: any) => { const c = r.cells[d.date]; return <td key={d.date} className="px-0.5 py-0.5 text-center"><span className={`inline-block w-7 rounded text-[10px] py-0.5 ${TONE[c] ?? ''}`}>{c}</span></td> })}
                  {[r.totals.P, r.totals.HD, r.totals.L, r.totals.A, r.totals.WO, r.totals.late].map((v, i) => <td key={i} className="px-2 text-center font-medium">{v}</td>)}
                </tr>))}
              {data.rows.length === 0 && <tr><td className="p-4 text-gray-400">No staff.</td></tr>}
            </tbody>
          </table>
          <div className="p-3 flex flex-wrap gap-3 text-[11px] text-gray-500 border-t border-gray-100">
            {Object.entries(data.legend).map(([k, v]) => <span key={k}><span className={`inline-block w-6 text-center rounded mr-1 ${TONE[k] ?? ''}`}>{k}</span>{v as string}</span>)}
          </div>
        </div>
      )}
      {importing && <ImportModal onClose={() => setImporting(false)} onDone={() => { setImporting(false); load() }} />}
    </div>
  )
}

function ImportModal({ onClose, onDone }: { onClose: () => void; onDone: () => void }) {
  const [file, setFile] = useState<File | null>(null)
  const [overwrite, setOverwrite] = useState(false)
  const [res, setRes] = useState<any>(null)
  const [busy, setBusy] = useState(false)
  const ref = useRef<HTMLInputElement>(null)
  const run = async (dry: boolean) => {
    if (!file) { toast.error('Choose a CSV file.'); return }
    const f = new FormData(); f.append('file', file); f.append('dry_run', dry ? '1' : '0'); f.append('overwrite', overwrite ? '1' : '0')
    setBusy(true)
    try { const r = await api.post('/hr/attendance/import', f); setRes(r.data); if (!dry) { toast.success(r.data.message); onDone() } } catch (e) { toast.error(err(e)) } finally { setBusy(false) }
  }
  return (
    <Modal title="Import attendance from CSV" onClose={onClose}>
      <p className="text-xs text-gray-500">One row per person per day. Columns: <b>staff</b> (email or exact name), <b>date</b>, <b>in</b>, <b>out</b> (HH:MM), optional <b>status</b> (present / absent / half_day / weekly_off) and <b>note</b>. Each row gets the same checks as a hand-made entry — nothing is saved until you press Import.</p>
      <button className="text-xs text-indigo-600 underline text-left" onClick={() => downloadBlob(new Blob([SAMPLE], { type: 'text/csv' }), 'attendance-sample.csv')}>Download a sample file</button>
      <input ref={ref} type="file" accept=".csv,.txt" onChange={e => { setFile(e.target.files?.[0] ?? null); setRes(null) }} className="text-sm" />
      <label className="flex items-center gap-2 text-sm"><input type="checkbox" checked={overwrite} onChange={e => { setOverwrite(e.target.checked); setRes(null) }} /> Replace days that already have attendance</label>
      {res && (
        <div className="space-y-1">
          <p className={`text-sm ${res.errors ? 'text-amber-700' : 'text-green-700'}`}>{res.message}</p>
          <div className="max-h-56 overflow-y-auto border border-gray-100 rounded-lg divide-y divide-gray-50 text-xs">
            {res.rows.filter((x: any) => !x.ok).map((x: any, i: number) => <div key={i} className="p-1.5 text-red-700">Line {x.line}: {x.staff} {x.date} — {x.message}</div>)}
            {res.rows.every((x: any) => x.ok) && <div className="p-1.5 text-green-700">All rows look fine.</div>}
          </div>
        </div>)}
      <div className="flex gap-2">
        <button onClick={() => run(true)} disabled={busy || !file} className="px-3 py-2 border border-gray-200 rounded-lg text-sm disabled:opacity-50">Check file</button>
        <button onClick={() => run(false)} disabled={busy || !file || (res && res.saved === 0)} className="px-3 py-2 bg-indigo-600 text-white rounded-lg text-sm disabled:opacity-50">Import{res?.saved ? ` ${res.saved} day(s)` : ''}</button>
      </div>
    </Modal>
  )
}
