import { useState } from 'react'
import { confirmDialog } from '@/lib/confirmDialog'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Button, Spinner } from '@/components/ui'
import { getError } from '@/utils'
import { reloadLeadStages, useLeadStages } from '@/hooks/useLeadStages'

const TYPE_NOTE: Record<string, string> = { won: 'Counts as converted', lost: 'Counts as lost', open: '' }

/** Company-managed lead stages. The built-in five are prefilled — rename, recolour and reorder them, or add your own. */
export default function LeadStagesPage() {
  const { stages } = useLeadStages()
  const [label, setLabel] = useState('')
  const [color, setColor] = useState('#6366f1')
  const [busy, setBusy] = useState(false)

  const run = async (fn: () => Promise<unknown>, ok?: string) => {
    setBusy(true)
    try { await fn(); await reloadLeadStages(); if (ok) toast.success(ok) } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const move = (i: number, d: number) => {
    if (!stages) return
    const ids = stages.map((s) => s.id); const j = i + d
    if (j < 0 || j >= ids.length) return
    ;[ids[i], ids[j]] = [ids[j], ids[i]]
    void run(() => api.put('/leads/stages/order', { ids }))
  }

  return (
    <div className="p-6 space-y-5 max-w-3xl">
      <div>
        <h1 className="page-title">🧩 Lead Stages</h1>
        <p className="page-sub">The stages your leads move through. The five defaults are ready for you — rename or recolour them, change their order, or add your own stages.</p>
      </div>

      <div className="card">
        {!stages ? <div className="flex justify-center py-10"><Spinner /></div> : (
          <ul className="divide-y divide-gray-100">
            {stages.map((s, i) => (
              <li key={s.id} className="flex items-center gap-3 px-4 py-3">
                <div className="flex flex-col">
                  <button disabled={busy || i === 0} onClick={() => move(i, -1)} className="text-xs text-gray-400 hover:text-gray-700 disabled:opacity-30" aria-label="Move up">▲</button>
                  <button disabled={busy || i === stages.length - 1} onClick={() => move(i, 1)} className="text-xs text-gray-400 hover:text-gray-700 disabled:opacity-30" aria-label="Move down">▼</button>
                </div>
                <input type="color" defaultValue={s.color} className="w-8 h-8 rounded cursor-pointer border border-gray-200"
                  onBlur={(e) => e.target.value !== s.color && run(() => api.patch(`/leads/stages/${s.id}`, { color: e.target.value }))} />
                <input className="input flex-1" defaultValue={s.label} maxLength={40}
                  onBlur={(e) => { const v = e.target.value.trim(); if (v && v !== s.label) void run(() => api.patch(`/leads/stages/${s.id}`, { label: v }), 'Saved') }} />
                <div className="text-xs text-gray-400 w-36 text-right">
                  <div>{s.leads} lead{s.leads === 1 ? '' : 's'}</div>
                  <div>{s.is_default ? `Built-in${TYPE_NOTE[s.type] ? ' · ' + TYPE_NOTE[s.type].toLowerCase() : ''}` : 'Custom'}</div>
                </div>
                {s.is_default ? <span className="w-8" /> : (
                  <button className="text-red-500 hover:text-red-700 text-sm w-8" title="Delete stage"
                    onClick={async () => (await confirmDialog(`Delete the “${s.label}” stage?`)) && run(() => api.delete(`/leads/stages/${s.id}`), 'Stage deleted')}>🗑️</button>
                )}
              </li>
            ))}
          </ul>
        )}
      </div>

      <div className="card p-4">
        <h2 className="text-sm font-semibold text-gray-800 mb-3">Add a stage</h2>
        <div className="flex items-center gap-3">
          <input type="color" value={color} onChange={(e) => setColor(e.target.value)} className="w-8 h-8 rounded cursor-pointer border border-gray-200" />
          <input onKeyDown={(e) => { if (e.key === 'Enter' && label.trim() && !busy) { e.preventDefault(); run(async () => { await api.post('/leads/stages', { label: label.trim(), color }); setLabel('') }, 'Stage added') } }} className="input flex-1" placeholder="e.g. Demo booked" value={label} maxLength={40} onChange={(e) => setLabel(e.target.value)} />
          <Button loading={busy} disabled={!label.trim()} onClick={() => run(async () => { await api.post('/leads/stages', { label: label.trim(), color }); setLabel('') }, 'Stage added')}>Add</Button>
        </div>
        <p className="text-xs text-gray-400 mt-2">Your own stages are “open” stages (the lead is still being worked). Enrolled and Lost stay built-in so conversion and lost reports keep working.</p>
      </div>
    </div>
  )
}
