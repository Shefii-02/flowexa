// Add or edit one row. The form is built from the month's columns; calculated columns are shown by the grid, never typed here.
import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { salesTrackerApi, type TrackerColumn, type TrackerRow } from '@/api'
import { Button, Drawer } from '@/components/ui'
import { getError } from '@/utils'
import { monthKey } from './trackerFormat'

type Dup = { message: string; staff: string | null }
const STATUSES = ['Lead', 'Converted', 'Lost']

export default function EntryDrawer({ open, onClose, month, columns, entry, staff, canManage, meId, onSaved }: {
  open: boolean; onClose: () => void; month: string; columns: TrackerColumn[]; entry: TrackerRow | null
  staff: { id: number; name: string }[]; canManage: boolean; meId: number | null; onSaved: () => void
}) {
  const [vals, setVals] = useState<Record<string, any>>({})
  const [status, setStatus] = useState('Converted')
  const [initialStatus, setInitialStatus] = useState('Converted')
  const [userId, setUserId] = useState<string>('')
  const [dup, setDup] = useState<Dup | null>(null)
  const [busy, setBusy] = useState(false)
  const inputs = columns.filter((c) => !c.computed)

  useEffect(() => {
    if (!open) return
    setDup(null)
    if (entry) { setVals({ ...entry.data }); setStatus(entry.status); setInitialStatus(entry.status); setUserId(entry.user_id ? String(entry.user_id) : '') }
    else { setVals({ date: month === monthKey() ? new Date().toISOString().slice(0, 10) : `${month}-01` }); setStatus('Converted'); setInitialStatus('Converted'); setUserId(meId ? String(meId) : '') }
  }, [open, entry, month, meId])

  const save = async (allow = false) => {
    setBusy(true); setDup(null)
    try {
      const data: Record<string, any> = {}
      inputs.forEach((c) => { const v = vals[c.key]; if (entry || (v !== undefined && v !== '')) data[c.key] = v === undefined ? '' : v })
      if (entry) await salesTrackerApi.updateEntry(entry.id, { data, status: status !== initialStatus ? status : undefined, allow_duplicate: allow || undefined })   // never re-send a status the person did not change
      else await salesTrackerApi.addEntry(month, { data, status, user_id: canManage && userId ? +userId : undefined, allow_duplicate: allow || undefined })
      toast.success(entry ? 'Entry updated' : 'Entry added')
      onSaved(); onClose()
    } catch (e: any) {
      const d = e?.response?.data
      if (e?.response?.status === 422 && d?.duplicate) setDup({ message: d.message, staff: d.duplicate.staff })
      else toast.error(getError(e))
    } finally { setBusy(false) }
  }

  const field = (c: TrackerColumn) => {
    const v = vals[c.key] ?? ''
    const set = (x: any) => setVals((p) => ({ ...p, [c.key]: x }))
    const cls = 'input mt-1 block w-full'
    if (c.type === 'select') return <select className="select mt-1 block w-full" value={v} onChange={(e) => set(e.target.value)}><option value="">—</option>{(c.options ?? []).map((o) => <option key={o}>{o}</option>)}</select>
    if (c.type === 'date') return <input type="date" className={cls} value={v} onChange={(e) => set(e.target.value)} />
    if (c.type === 'money' || c.type === 'number') return <input type="number" min={0} step="any" className={cls} value={v} onChange={(e) => set(e.target.value)} />
    return <input type={c.type === 'phone' ? 'tel' : 'text'} className={cls} value={v} onChange={(e) => set(e.target.value)} />
  }

  return (
    <Drawer open={open} onClose={onClose} size="md" title={entry ? 'Edit entry' : 'Add entry'}
      footer={<><Button variant="secondary" onClick={onClose} disabled={busy}>Cancel</Button><Button loading={busy} onClick={() => save(false)}>{entry ? 'Save changes' : 'Add entry'}</Button></>}>
      <div className="space-y-4">
        {dup && (
          <div className="rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-900">
            <p className="font-medium">Possible duplicate</p>
            <p className="mt-0.5">{dup.message}</p>
            {canManage
              ? <Button className="mt-2" size="sm" variant="secondary" loading={busy} onClick={() => save(true)}>Add anyway</Button>
              : <p className="mt-1 text-xs">If this is a genuine separate sale, ask HR or admin to add it.</p>}
          </div>)}
        <div className="grid gap-3 sm:grid-cols-2">
          {inputs.map((c) => (
            <label key={c.key} className="block text-xs font-medium text-gray-600">{c.label}{c.required && <span className="text-red-500"> *</span>}
              {field(c)}</label>))}
        </div>
        <div className="grid gap-3 sm:grid-cols-2">
          <label className="block text-xs font-medium text-gray-600">Status
            <select className="select mt-1 block w-full" value={status} disabled={status.startsWith('Converted in')} onChange={(e) => setStatus(e.target.value)}>{status.startsWith('Converted in') && <option>{status}</option>}{STATUSES.map((s) => <option key={s}>{s}</option>)}</select>
            {status.startsWith('Converted in') && <span className="mt-1 block text-[11px] font-normal text-gray-400">Set by the lead — this sale was counted in a later month.</span>}</label>
          {canManage && !entry && (
            <label className="block text-xs font-medium text-gray-600">Employee
              <select className="select mt-1 block w-full" value={userId} onChange={(e) => setUserId(e.target.value)}>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select></label>)}
        </div>
        <p className="text-[11px] text-gray-400">Balance, total due, incentive and target reduced are calculated for you.</p>
      </div>
    </Drawer>
  )
}
