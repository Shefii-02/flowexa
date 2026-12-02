// Settings → Data cleanup. For the company owner / company admin: clear test or unwanted data section by section (or all at once), take a backup
// first, and restore a backup later. Every backup, clear and restore asks for the admin's password again.
import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { dataManagementApi } from '@/api'
import { Button, Modal, Spinner } from '@/components/ui'
import { fmt, getError } from '@/utils'

type Section = { key: string; label: string; icon: string; desc: string; rows: number }
type History = { id: number; action: string; sections: string[]; rows: number; by: string | null; at: string }

/** A failed blob download carries its JSON error as a Blob — read the message out of it. */
async function blobError(e: any): Promise<string> {
  const d = e?.response?.data
  if (d instanceof Blob) { try { const j = JSON.parse(await d.text()); return j.message ?? 'Something went wrong.' } catch { /* fall through */ } }
  return getError(e)
}

export default function DataCleanupTab() {
  const [sections, setSections] = useState<Section[] | null>(null)
  const [history, setHistory] = useState<History[]>([])
  const [picked, setPicked] = useState<Set<string>>(new Set())
  const [clearing, setClearing] = useState<string[] | null>(null)     // the sections the open "clear" dialog is about
  const [password, setPassword] = useState('')
  const [confirmText, setConfirmText] = useState('')
  const [backedUp, setBackedUp] = useState(false)
  const [skipBackup, setSkipBackup] = useState(false)
  const [busy, setBusy] = useState(false)

  const [file, setFile] = useState<File | null>(null)
  const [report, setReport] = useState<any>(null)
  const [importPw, setImportPw] = useState('')

  const load = useCallback(() => {
    dataManagementApi.sections().then((r) => { setSections(r.data.sections); setHistory(r.data.history ?? []) }).catch((e) => toast.error(getError(e)))
  }, [])
  useEffect(() => { load() }, [load])

  const total = (keys: string[]) => (sections ?? []).filter((s) => keys.includes(s.key)).reduce((a, s) => a + s.rows, 0)
  const toggle = (k: string) => setPicked((p) => { const n = new Set(p); n.has(k) ? n.delete(k) : n.add(k); return n })
  const openClear = (keys: string[]) => { setClearing(keys); setPassword(''); setConfirmText(''); setBackedUp(false); setSkipBackup(false) }
  const label = (k: string) => sections?.find((s) => s.key === k)?.label ?? k

  const download = async (keys: string[]) => {
    if (!password) return toast.error('Enter your password first.')
    setBusy(true)
    try {
      const r = await dataManagementApi.exportBackup(keys, password)
      const a = document.createElement('a'); a.href = URL.createObjectURL(r.data as Blob)
      a.download = `teamzo-backup-${new Date().toISOString().slice(0, 10)}.json`; a.click(); URL.revokeObjectURL(a.href)
      setBackedUp(true); toast.success('Backup downloaded.'); load()
    } catch (e) { toast.error(await blobError(e)) } finally { setBusy(false) }
  }

  const doClear = async () => {
    if (!clearing) return
    setBusy(true)
    try {
      const r = await dataManagementApi.clear(clearing, password, confirmText)
      toast.success(r.data.message); setClearing(null); setPicked(new Set()); load()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  const check = async (f: File) => {
    setFile(f); setReport(null)
    try { const r = await dataManagementApi.validateImport(f); setReport(r.data) } catch (e) { toast.error(getError(e)); setFile(null) }
  }
  const doImport = async () => {
    if (!file) return
    setBusy(true)
    try {
      const r = await dataManagementApi.importBackup(file, importPw)
      toast.success(r.data.message); setFile(null); setReport(null); setImportPw(''); load()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  if (!sections) return <div className="flex justify-center py-12"><Spinner /></div>
  const all = sections.map((s) => s.key)
  const canClear = !!clearing && !!password && confirmText === 'DELETE' && (backedUp || skipBackup)

  return (
    <div className="space-y-6" data-testid="data-cleanup">
      <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
        <p className="font-semibold">What is this for?</p>
        <p className="mt-0.5">Test or dummy data left in your account? Clear it yourself — one section at a time, several together, or everything at once — without contacting support.
          Before anything is deleted you can download a backup file, and later restore it here. Every backup, clear and restore asks for your password again. <b>Deleting cannot be undone.</b></p>
      </div>

      <div className="flex flex-wrap items-center gap-2">
        <Button variant="secondary" onClick={() => setPicked(new Set(picked.size === all.length ? [] : all))}>{picked.size === all.length ? 'Select none' : 'Select all'}</Button>
        <Button variant="danger" disabled={picked.size === 0} onClick={() => openClear([...picked])}>Clear selected ({picked.size})</Button>
        <Button variant="danger" onClick={() => openClear(all)} className="ml-auto">Clear everything</Button>
      </div>

      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
        {sections.map((s) => (
          <div key={s.key} className={`rounded-xl border p-4 ${picked.has(s.key) ? 'border-red-300 bg-red-50/40' : 'border-gray-200 bg-white'}`}>
            <label className="flex cursor-pointer items-start gap-3">
              <input type="checkbox" className="mt-1" checked={picked.has(s.key)} onChange={() => toggle(s.key)} />
              <span className="flex-1">
                <span className="flex items-center justify-between"><b className="text-gray-900">{s.icon} {s.label}</b><span className="text-sm font-semibold tabular-nums text-gray-700">{fmt.number(s.rows)}</span></span>
                <span className="mt-0.5 block text-xs text-gray-500">{s.desc}</span>
              </span>
            </label>
            <div className="mt-3 text-right"><button disabled={s.rows === 0} onClick={() => openClear([s.key])} className="text-xs text-red-600 hover:underline disabled:text-gray-300 disabled:no-underline">Clear this section…</button></div>
          </div>
        ))}
      </div>

      <div className="card p-5 space-y-3">
        <h3 className="font-semibold text-gray-900">Restore from a backup</h3>
        <p className="text-sm text-gray-500">Choose a backup file you downloaded here. It is checked first — it must be from this company, hold only known data, and point at records that exist — and nothing is written unless every check passes. Rows that already exist are left as they are.</p>
        <input type="file" accept=".json,application/json" onChange={(e) => e.target.files?.[0] && check(e.target.files[0])} className="block text-sm" />
        {report && (
          <div className="space-y-2 text-sm">
            <p className={report.valid ? 'font-medium text-green-700' : 'font-medium text-red-600'}>{report.valid ? '✔ The file passed every check.' : '✖ The file cannot be imported.'}</p>
            {report.errors?.length > 0 && <ul className="list-disc pl-5 text-red-600">{report.errors.map((x: string, i: number) => <li key={i}>{x}</li>)}</ul>}
            {report.warnings?.length > 0 && <ul className="list-disc pl-5 text-amber-700">{report.warnings.map((x: string, i: number) => <li key={i}>{x}</li>)}</ul>}
            {report.tables?.length > 0 && (
              <table className="table"><thead><tr><th>Data</th><th className="text-right">In file</th><th className="text-right">New</th><th className="text-right">Already there</th><th className="text-right">Invalid</th></tr></thead>
                <tbody>{report.tables.map((t: any) => <tr key={t.table}><td>{t.table}</td><td className="text-right">{t.rows}</td><td className="text-right text-green-700">{t.new}</td><td className="text-right text-gray-500">{t.existing}</td><td className={`text-right ${t.invalid ? 'text-red-600 font-medium' : 'text-gray-300'}`}>{t.invalid}</td></tr>)}</tbody></table>
            )}
            {report.valid && (
              <div className="flex flex-wrap items-end gap-2">
                <label className="text-xs text-gray-600">Your password<input type="password" autoComplete="current-password" className="input mt-1 !w-56" value={importPw} onChange={(e) => setImportPw(e.target.value)} /></label>
                <Button loading={busy} disabled={!importPw} onClick={doImport}>Restore this backup</Button>
              </div>
            )}
          </div>
        )}
      </div>

      {history.length > 0 && (
        <div className="card p-5">
          <h3 className="mb-2 font-semibold text-gray-900">Recent activity</h3>
          <ul className="divide-y divide-gray-100 text-sm">
            {history.map((h) => (
              <li key={h.id} className="flex flex-wrap items-center justify-between gap-2 py-1.5">
                <span><b className={h.action === 'clear' ? 'text-red-600' : h.action === 'import' ? 'text-green-700' : 'text-gray-800'}>{h.action === 'clear' ? 'Cleared' : h.action === 'import' ? 'Restored' : 'Backed up'}</b> {h.sections.map(label).join(', ')} · {fmt.number(h.rows)} rows</span>
                <span className="text-xs text-gray-400">{h.by ?? '—'} · {new Date(h.at).toLocaleString()}</span>
              </li>
            ))}
          </ul>
        </div>
      )}

      <Modal open={clearing !== null} onClose={() => setClearing(null)} size="md" title={clearing && clearing.length === all.length ? 'Clear ALL data?' : 'Clear this data?'}
        footer={<div className="flex justify-end gap-2"><Button variant="secondary" onClick={() => setClearing(null)}>Cancel</Button><Button variant="danger" loading={busy} disabled={!canClear} onClick={doClear}>Delete permanently</Button></div>}>
        {clearing && (
          <div className="space-y-4 text-sm">
            <div className="rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-red-800">
              <p className="font-medium">{fmt.number(total(clearing))} row(s) will be deleted for good:</p>
              <p className="mt-0.5">{clearing.map(label).join(' · ')}</p>
            </div>
            <div className="space-y-2">
              <label className="block text-xs text-gray-600">Your password
                <input type="password" autoComplete="current-password" className="input mt-1 w-full" value={password} onChange={(e) => setPassword(e.target.value)} /></label>
              <div className="rounded-lg border border-gray-200 p-3">
                <p className="font-medium text-gray-800">1 · Back up first <span className="font-normal text-gray-400">(recommended)</span></p>
                <p className="text-xs text-gray-500">Downloads everything in these sections as a file you can restore here later.</p>
                <Button variant="secondary" className="mt-2" loading={busy} disabled={!password} onClick={() => download(clearing)}>{backedUp ? '✔ Downloaded — download again' : '⬇ Download backup (JSON)'}</Button>
                <label className="mt-2 flex items-center gap-2 text-xs text-gray-600"><input type="checkbox" checked={skipBackup} onChange={(e) => setSkipBackup(e.target.checked)} /> I don’t need a backup of this data</label>
              </div>
              <label className="block text-xs text-gray-600">2 · Type <b>DELETE</b> to confirm
                <input className="input mt-1 w-full" value={confirmText} onChange={(e) => setConfirmText(e.target.value)} placeholder="DELETE" /></label>
            </div>
            {clearing.includes('contacts') && <p className="text-xs text-amber-700">Contacts are used by leads, chats (WhatsApp, Instagram, website), campaigns, deals and tasks — if any of those still hold data, nothing is deleted and you are told what to clear first.</p>}
          </div>
        )}
      </Modal>
    </div>
  )
}
