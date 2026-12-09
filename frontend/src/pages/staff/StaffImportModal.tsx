// Bulk staff import: pick a CSV, "Check file" (nothing is created), fix any rows it flags, then import. The sample file shows the columns.
import { useState } from 'react'
import { Button, Modal } from '@/components/ui'
import { api } from '@/api/client'
import { downloadBlob, getError } from '@/utils'
import toast from 'react-hot-toast'

type Row = { row: number; name: string; email: string; role: string; status: 'ok' | 'error' | 'created'; errors: string[]; temp_password?: string; invited?: boolean; invite_sent?: boolean; invite_link?: string }
type Result = { dry_run: boolean; rows: Row[]; total: number; valid: number; invalid: number; created: number; message: string }

export default function StaffImportModal({ onClose, onDone }: { onClose: () => void; onDone: () => void }) {
  const [file, setFile] = useState<File | null>(null)
  const [res, setRes] = useState<Result | null>(null)
  const [busy, setBusy] = useState(false)

  const sample = async () => {
    try { const r = await api.get('/staff/import/sample', { responseType: 'blob' }); downloadBlob(r.data, 'staff-import-sample.csv') }
    catch (e) { toast.error(getError(e)) }
  }
  const send = async (dry: boolean) => {
    if (!file) return
    setBusy(true)
    try {
      const fd = new FormData(); fd.append('file', file); fd.append('dry_run', dry ? '1' : '0')
      const { data } = await api.post('/staff/import', fd, { headers: { 'Content-Type': 'multipart/form-data' } })
      setRes(data)
      if (!dry) { toast.success(data.message); onDone() }
    } catch (e: any) {
      // a problem with the file itself (missing column, too many rows …) comes back as one message
      toast.error(e?.response?.data?.message ?? getError(e)); setRes(null)
    } finally { setBusy(false) }
  }
  const credentials = () => {
    const rows = (res?.rows ?? []).filter(r => r.status === 'created')
    const csv = ['name,email,login', ...rows.map(r => `"${r.name}","${r.email}","${r.invite_link ?? r.temp_password ?? (r.invited ? '(invitation emailed)' : '(the password in your file)')}"`)].join('\n')
    downloadBlob(new Blob([csv], { type: 'text/csv' }), 'new-staff-logins.csv')
  }

  const done = res && !res.dry_run
  return (
    <Modal open onClose={onClose} size="lg" title="Import staff from a CSV file"
      footer={done
        ? <><Button variant="secondary" onClick={credentials}>⬇ Download logins</Button><Button onClick={onClose}>Close</Button></>
        : <><Button variant="secondary" onClick={onClose}>Cancel</Button>
            <Button variant="secondary" onClick={() => send(true)} loading={busy} disabled={!file}>Check file</Button>
            <Button onClick={() => send(false)} loading={busy} disabled={!file || !res || res.valid === 0}>{res && res.valid ? `Import ${res.valid} staff` : 'Import'}</Button></>}>
      <div className="space-y-4 text-sm">
        {!done && <>
          <div className="rounded-lg border border-gray-200 bg-gray-50 p-3 text-xs text-gray-600 space-y-1.5">
            <p>Columns: <b>name</b>, <b>email</b>, <b>role</b> (required) and <b>phone</b>, <b>department</b>, <b>max_leads</b>, <b>password</b> (optional). A row with no password gets a generated one.</p>
            <button type="button" onClick={sample} className="text-brand-600 hover:underline font-medium">⬇ Download sample file</button>
          </div>
          <label className="block">
            <span className="block text-xs font-medium text-gray-600 mb-1">CSV file (up to 500 rows)</span>
            <input type="file" accept=".csv,text/csv" onChange={e => { setFile(e.target.files?.[0] ?? null); setRes(null) }} className="block w-full text-sm" />
          </label>
        </>}

        {res && (
          <div className="space-y-2">
            <p className={`font-medium ${res.invalid ? 'text-amber-700' : 'text-green-700'}`}>{res.message}</p>
            {done && res.rows.some(r => r.temp_password || r.invite_link) && <p className="text-xs text-gray-500">Generated passwords are shown only now — use “Download logins” to keep them.</p>}
            <div className="max-h-72 overflow-auto rounded-lg border border-gray-200">
              <table className="table"><thead><tr><th>Row</th><th>Name</th><th>Email</th><th>Role</th><th>Result</th></tr></thead>
                <tbody>{res.rows.map(r => (
                  <tr key={r.row} className={r.status === 'error' ? 'bg-red-50/60' : ''}>
                    <td className="text-xs text-gray-400">{r.row}</td><td>{r.name}</td><td className="text-xs">{r.email}</td><td className="text-xs">{r.role}</td>
                    <td className="text-xs">{r.status === 'error' ? <span className="text-red-600">{r.errors.join(' ')}</span> : r.status === 'created' ? <span className="text-green-700">Created{r.invited ? (r.invite_sent ? ' · invitation emailed' : ' · invitation link ready (download logins)') : r.temp_password ? ` · password ${r.temp_password}` : ''}</span> : <span className="text-green-700">Ready</span>}</td>
                  </tr>))}</tbody></table>
            </div>
          </div>
        )}
      </div>
    </Modal>
  )
}
