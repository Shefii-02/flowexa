import { useState } from 'react'
import { confirmDialog } from '@/lib/confirmDialog'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Button, Spinner } from '@/components/ui'
import { getError } from '@/utils'
import { reloadLeadPriorities, useLeadPriorities } from '@/hooks/useLeadPriorities'

/** Company-managed lead priorities. Low / Medium / High are prefilled — rename, recolour and reorder them, or add your own. */
export default function LeadPrioritiesPage() {
  const { priorities } = useLeadPriorities()
  const [label, setLabel] = useState('')
  const [color, setColor] = useState('#f59e0b')
  const [busy, setBusy] = useState(false)

  const run = async (fn: () => Promise<unknown>, ok?: string) => {
    setBusy(true)
    try { await fn(); await reloadLeadPriorities(); if (ok) toast.success(ok) } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const move = (i: number, d: number) => {
    if (!priorities) return
    const ids = priorities.map((p) => p.id); const j = i + d
    if (j < 0 || j >= ids.length) return
    ;[ids[i], ids[j]] = [ids[j], ids[i]]
    void run(() => api.put('/leads/priorities/order', { ids }))
  }

  return (
    <div className="p-6 space-y-5 max-w-3xl">
      <div>
        <h1 className="page-title">🚩 Lead Priorities</h1>
        <p className="page-sub">How urgent a lead is. Low, Medium and High are ready for you — rename or recolour them, change their order, or add your own priorities.</p>
      </div>

      <div className="card">
        {!priorities ? <div className="flex justify-center py-10"><Spinner /></div> : (
          <ul className="divide-y divide-gray-100">
            {priorities.map((p, i) => (
              <li key={p.id} className="flex items-center gap-3 px-4 py-3">
                <div className="flex flex-col">
                  <button disabled={busy || i === 0} onClick={() => move(i, -1)} className="text-xs text-gray-400 hover:text-gray-700 disabled:opacity-30" aria-label="Move up">▲</button>
                  <button disabled={busy || i === priorities.length - 1} onClick={() => move(i, 1)} className="text-xs text-gray-400 hover:text-gray-700 disabled:opacity-30" aria-label="Move down">▼</button>
                </div>
                <input type="color" defaultValue={p.color} className="w-8 h-8 rounded cursor-pointer border border-gray-200"
                  onBlur={(e) => e.target.value !== p.color && run(() => api.patch(`/leads/priorities/${p.id}`, { color: e.target.value }))} />
                <input className="input flex-1" defaultValue={p.label} maxLength={30}
                  onBlur={(e) => { const v = e.target.value.trim(); if (v && v !== p.label) void run(() => api.patch(`/leads/priorities/${p.id}`, { label: v }), 'Saved') }} />
                <div className="text-xs text-gray-400 w-32 text-right">
                  <div>{p.leads} lead{p.leads === 1 ? '' : 's'}</div>
                  <div>{p.is_default ? 'Built-in' : 'Custom'}</div>
                </div>
                {p.is_default ? <span className="w-8" /> : (
                  <button className="text-red-500 hover:text-red-700 text-sm w-8" title="Delete priority"
                    onClick={async () => (await confirmDialog(`Delete the “${p.label}” priority?`)) && run(() => api.delete(`/leads/priorities/${p.id}`), 'Priority deleted')}>🗑️</button>
                )}
              </li>
            ))}
          </ul>
        )}
      </div>

      <div className="card p-4">
        <h2 className="text-sm font-semibold text-gray-800 mb-3">Add a priority</h2>
        <div className="flex items-center gap-3">
          <input type="color" value={color} onChange={(e) => setColor(e.target.value)} className="w-8 h-8 rounded cursor-pointer border border-gray-200" />
          <input onKeyDown={(e) => { if (e.key === 'Enter' && label.trim() && !busy) { e.preventDefault(); run(async () => { await api.post('/leads/priorities', { label: label.trim(), color }); setLabel('') }, 'Priority added') } }} className="input flex-1" placeholder="e.g. Urgent" value={label} maxLength={30} onChange={(e) => setLabel(e.target.value)} />
          <Button loading={busy} disabled={!label.trim()} onClick={() => run(async () => { await api.post('/leads/priorities', { label: label.trim(), color }); setLabel('') }, 'Priority added')}>Add</Button>
        </div>
      </div>
    </div>
  )
}
