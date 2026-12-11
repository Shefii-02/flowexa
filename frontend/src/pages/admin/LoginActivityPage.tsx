import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { inputCls, PageTitle } from '../hr/hrPeople'

type Ev = { id: number; email: string | null; success: number | boolean; channel: string; reason: string | null; ip: string | null; user_agent: string | null; created_at: string; user: string | null }
type Sess = { id: number; user_id: number; user: string | null; device: string | null; platform: string | null; ip: string | null; last_active_at: string | null }
const when = (i: string | null) => i ? new Date(i).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '—'

/** Sign-in history (good and bad attempts) and every browser / phone still signed in, with sign-out for each and for a whole person. */
export default function LoginActivityPage() {
  const [tab, setTab] = useState<'history' | 'sessions'>('history')
  const [ev, setEv] = useState<Ev[] | null>(null); const [sess, setSess] = useState<Sess[] | null>(null)
  const [only, setOnly] = useState('')
  const loadEv = useCallback(() => { api.get('/admin/login-activity', { params: { success: only === '' ? undefined : only, per_page: 100 } }).then(r => setEv(r.data.data)).catch(() => setEv([])) }, [only])
  const loadSess = useCallback(() => { api.get('/admin/sessions').then(r => setSess(r.data.data)).catch(() => setSess([])) }, [])
  useEffect(() => { loadEv() }, [loadEv]); useEffect(() => { loadSess() }, [loadSess])
  const revoke = async (s: Sess) => { try { await api.post(`/admin/sessions/${s.id}/revoke`); toast.success('Signed out'); loadSess() } catch { toast.error('Could not sign out.') } }
  const everywhere = async (s: Sess) => { if (!window.confirm(`Sign ${s.user} out of every device?`)) return; try { const r = await api.post(`/admin/users/${s.user_id}/logout-all`); toast.success(r.data.message); loadSess() } catch { toast.error('Could not sign out.') } }
  return (
    <div className="space-y-4">
      <PageTitle sub="Every sign-in attempt, and who is signed in right now.">Login activity & sessions</PageTitle>
      <div className="flex gap-1 border-b border-gray-200">{([['history', 'Sign-in history'], ['sessions', 'Signed-in devices']] as const).map(([k, l]) => <button key={k} onClick={() => setTab(k)} className={`px-4 py-2 text-sm border-b-2 -mb-px ${tab === k ? 'border-indigo-600 text-indigo-700 font-medium' : 'border-transparent text-gray-500'}`}>{l}</button>)}</div>
      {tab === 'history' ? <>
        <select className={inputCls} value={only} onChange={e => setOnly(e.target.value)}><option value="">All attempts</option><option value="1">Successful</option><option value="0">Failed only</option></select>
        <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto"><table className="w-full text-sm"><thead className="text-xs text-gray-500 border-b border-gray-100"><tr>{['When', 'Person', 'Result', 'Channel', 'IP', 'Why'].map(h => <th key={h} className="text-left font-medium px-3 py-2">{h}</th>)}</tr></thead>
          <tbody>{ev === null && <tr><td colSpan={6} className="p-6 text-center text-gray-400">Loading…</td></tr>}{ev?.length === 0 && <tr><td colSpan={6} className="p-6 text-center text-gray-400">No sign-ins recorded yet.</td></tr>}
            {ev?.map(e => <tr key={e.id} className="border-b border-gray-50"><td className="px-3 py-1.5 text-xs text-gray-500 whitespace-nowrap">{when(e.created_at)}</td><td className="px-3">{e.user ?? e.email ?? '—'}</td>
              <td className="px-3"><span className={`text-xs px-2 py-0.5 rounded-full ${Number(e.success) ? 'bg-green-50 text-green-700' : 'bg-red-50 text-red-700'}`}>{Number(e.success) ? 'Signed in' : 'Failed'}</span></td><td className="px-3 text-xs capitalize">{e.channel}</td><td className="px-3 text-xs text-gray-400">{e.ip}</td><td className="px-3 text-xs text-gray-500">{e.reason}</td></tr>)}</tbody></table></div>
      </> : (
        <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto"><table className="w-full text-sm"><thead className="text-xs text-gray-500 border-b border-gray-100"><tr>{['Person', 'Device', 'IP', 'Last active', ''].map(h => <th key={h} className="text-left font-medium px-3 py-2">{h}</th>)}</tr></thead>
          <tbody>{sess === null && <tr><td colSpan={5} className="p-6 text-center text-gray-400">Loading…</td></tr>}{sess?.length === 0 && <tr><td colSpan={5} className="p-6 text-center text-gray-400">Nobody is signed in on a tracked device.</td></tr>}
            {sess?.map(s => <tr key={s.id} className="border-b border-gray-50"><td className="px-3 py-1.5 font-medium">{s.user}</td><td className="px-3 text-xs text-gray-600 max-w-[260px] truncate">{s.device ?? s.platform}</td><td className="px-3 text-xs text-gray-400">{s.ip}</td><td className="px-3 text-xs text-gray-500">{when(s.last_active_at)}</td>
              <td className="px-3 text-right whitespace-nowrap"><button onClick={() => revoke(s)} className="text-xs text-gray-600 hover:text-red-600">Sign out</button><button onClick={() => everywhere(s)} className="ml-3 text-xs text-red-600 hover:underline">Log out everywhere</button></td></tr>)}</tbody></table></div>)}
    </div>
  )
}
