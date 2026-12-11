import { useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { downloadBlob } from '@/utils'
import { PageTitle } from '../hr/hrPeople'

const SETS = [['contacts', 'Contacts', 'Name, phone, email'], ['leads', 'Leads', 'Stage, source, owner, sale value'], ['staff', 'Staff', 'Role, department, last login'], ['attendance', 'Attendance (last 90 days)', 'Clock in/out, late, overtime']] as const

/** Download the company's data as one Excel workbook, a sheet per dataset. Every export is written to the audit log. */
export default function DataExportPage() {
  const [sel, setSel] = useState<string[]>(['contacts', 'leads']); const [busy, setBusy] = useState(false)
  const go = async () => {
    setBusy(true)
    try { const r = await api.post('/admin/export', { datasets: sel }, { responseType: 'blob' }); downloadBlob(new Blob([r.data]), `company-data-${new Date().toISOString().slice(0, 10)}.xlsx`) } catch { toast.error('Export failed.') } finally { setBusy(false) }
  }
  return (
    <div className="space-y-4 max-w-xl">
      <PageTitle sub="One Excel file, a sheet per dataset (up to 50,000 rows each). For a full backup and restore use Settings → Data cleanup.">Export data</PageTitle>
      <div className="bg-white border border-gray-200 rounded-xl p-4 space-y-2">
        {SETS.map(([k, l, d]) => <label key={k} className="flex items-start gap-2 text-sm"><input type="checkbox" className="mt-1" checked={sel.includes(k)} onChange={e => setSel(s => e.target.checked ? [...s, k] : s.filter(x => x !== k))} /><span><span className="text-gray-900">{l}</span><span className="block text-xs text-gray-400">{d}</span></span></label>)}
        <button disabled={!sel.length || busy} onClick={go} className="mt-2 px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm disabled:opacity-40">{busy ? 'Preparing…' : '⬇ Download Excel'}</button>
      </div>
    </div>
  )
}
