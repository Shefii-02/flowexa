import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'

/** Hand a person's open work (leads, tasks, chats, assignments) to someone else — and optionally disable them in the same step. */
export default function HandoverModal({ user, onClose, onDone }: { user: { id: number; name: string }; onClose: () => void; onDone: () => void }) {
  const [counts, setCounts] = useState<{ leads: number; tasks: number; conversations: number; assignments: number } | null>(null)
  const [people, setPeople] = useState<{ id: number; name: string }[]>([])
  const [to, setTo] = useState('')
  const [disable, setDisable] = useState(true)
  const [busy, setBusy] = useState(false)
  useEffect(() => {
    api.get(`/admin/users/${user.id}/handover`).then(r => setCounts(r.data.data)).catch(() => setCounts({ leads: 0, tasks: 0, conversations: 0, assignments: 0 }))
    api.get('/admin/audit-log', { params: { per_page: 1 } }).then(r => setPeople((r.data.users ?? []).filter((p: any) => p.id !== user.id))).catch(() => {})
  }, [user.id])
  const go = async () => {
    setBusy(true)
    try { const r = await api.post(`/admin/users/${user.id}/transfer`, { to_user_id: Number(to), disable }); toast.success(r.data.message); onDone() }
    catch (e: any) { toast.error(e?.response?.data?.message ?? 'Could not hand over.') } finally { setBusy(false) }
  }
  const total = counts ? counts.leads + counts.tasks + counts.conversations + counts.assignments : 0
  return (
    <div className="fixed inset-0 z-50 bg-black/30 flex items-center justify-center p-4" onClick={e => e.target === e.currentTarget && onClose()}>
      <div className="bg-white rounded-xl shadow-xl w-full max-w-md p-5 space-y-3">
        <h3 className="text-sm font-semibold text-gray-900">Hand over {user.name}'s work</h3>
        {!counts ? <p className="text-sm text-gray-400">Checking…</p> : (
          <p className="text-sm text-gray-600">{total === 0 ? 'Nothing is assigned to them.' : <>They hold <b>{counts.leads}</b> leads, <b>{counts.tasks}</b> open tasks, <b>{counts.conversations}</b> chats and <b>{counts.assignments}</b> open assignments.</>}</p>)}
        <select value={to} onChange={e => setTo(e.target.value)} className="w-full text-sm border border-gray-200 rounded-lg px-2 py-2 bg-white"><option value="">Hand everything to…</option>{people.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}</select>
        <label className="flex items-center gap-2 text-sm text-gray-700"><input type="checkbox" checked={disable} onChange={e => setDisable(e.target.checked)} />Disable {user.name} afterwards and sign them out everywhere</label>
        <div className="flex justify-end gap-2 pt-1">
          <button onClick={onClose} className="text-sm px-3 py-1.5 rounded-lg border border-gray-200">Cancel</button>
          <button disabled={!to || busy} onClick={go} className="text-sm px-3 py-1.5 rounded-lg bg-indigo-600 text-white disabled:opacity-40">{disable ? 'Hand over & disable' : 'Hand over'}</button>
        </div>
      </div>
    </div>
  )
}
