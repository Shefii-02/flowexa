import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import { getError } from '@/utils'
import { usePermission } from '@/store'
import { useLeadStages } from '@/hooks/useLeadStages'

type Rule = { change_status: boolean; status: string; followup: boolean; followup_days: number; followup_time: string; enabled?: boolean; message?: string }
type WaReply = { phone: Rule; auto: Rule }

/** What a WhatsApp reply does to a "New" lead — one block for a person's reply (phone / chat screen), one for the auto reply (recognised by its text). */
function WaReplySetup() {
  const canManage = usePermission('leads.manage')
  const { stages } = useLeadStages()
  const [v, setV] = useState<WaReply | null>(null)
  const [saving, setSaving] = useState(false)
  useEffect(() => { api.get('/leads/wa-reply').then((r) => setV(r.data.data)).catch((e) => toast.error(getError(e))) }, [])
  const set = (k: 'phone' | 'auto', patch: Partial<Rule>) => setV((p) => (p ? { ...p, [k]: { ...p[k], ...patch } } : p))
  const save = async () => {
    if (!v) return
    setSaving(true)
    try { const r = await api.put('/leads/wa-reply', v); setV(r.data.data); toast.success('Saved') } catch (e) { toast.error(getError(e)) } finally { setSaving(false) }
  }
  const options = (stages ?? []).filter((s) => s.type !== 'won')
  const block = (k: 'phone' | 'auto', title: string, hint: string) => {
    const r = v![k]; const off = !canManage || (k === 'auto' && !r.enabled)
    return (
      <div className="px-4 py-4 space-y-3">
        <div>
          <p className="text-sm font-semibold text-gray-800">{title}</p>
          <p className="text-xs text-gray-400">{hint}</p>
        </div>
        {k === 'auto' && (
          <>
            <label className="flex items-center gap-2 text-sm"><input type="checkbox" className="h-4 w-4" disabled={!canManage} checked={!!r.enabled} onChange={(e) => set(k, { enabled: e.target.checked })} />Recognise our auto reply</label>
            <textarea className="input w-full text-sm" rows={3} disabled={!canManage} value={r.message ?? ''} onChange={(e) => set(k, { message: e.target.value })}
              placeholder="Type the auto-reply message exactly as it is sent — a sent message that contains this text counts as the auto reply" />
          </>
        )}
        <fieldset disabled={off} className={`space-y-3 ${off ? 'opacity-50' : ''}`}>
          <div className="flex flex-wrap items-center gap-2 text-sm">
            <label className="flex items-center gap-2"><input type="checkbox" className="h-4 w-4" checked={r.change_status} onChange={(e) => set(k, { change_status: e.target.checked })} />Change a New lead’s status to</label>
            <select className="input w-44" disabled={!r.change_status} value={r.status} onChange={(e) => set(k, { status: e.target.value })}>
              {options.map((s) => <option key={s.key} value={s.key}>{s.label}</option>)}
            </select>
          </div>
          <div className="flex flex-wrap items-center gap-2 text-sm">
            <label className="flex items-center gap-2"><input type="checkbox" className="h-4 w-4" checked={r.followup} onChange={(e) => set(k, { followup: e.target.checked })} />Set the next follow-up</label>
            <input type="number" min={0} max={365} className="input w-20" disabled={!r.followup} value={r.followup_days} onChange={(e) => set(k, { followup_days: Math.max(0, Number(e.target.value) || 0) })} />
            <span className="text-gray-500">day(s) after, at</span>
            <input type="time" className="input w-32" disabled={!r.followup} value={r.followup_time} onChange={(e) => set(k, { followup_time: e.target.value })} />
          </div>
        </fieldset>
      </div>
    )
  }
  return (
    <div className="card divide-y divide-gray-100">
      <div className="px-4 py-3">
        <p className="text-sm font-semibold text-gray-800">WA Chat replies — lead status</p>
        <p className="text-xs text-gray-400">Applies when a message goes out to a lead that is still “New”. Each change adds an automatic note (with the time) to the lead’s activity log.</p>
      </div>
      {!v ? <div className="p-6"><Spinner /></div> : <>
        {block('phone', 'Reply from the phone or chat screen', 'A person answers the lead (typed on the phone itself or in WA Chat). Counts as contacted.')}
        {block('auto', 'Auto reply', 'The automatic message sent when a lead writes in. It is told apart from a person’s reply by its text.')}
        {canManage && <div className="px-4 py-3"><button type="button" className="btn-primary" disabled={saving} onClick={() => void save()}>{saving ? 'Saving…' : 'Save'}</button></div>}
      </>}
    </div>
  )
}

export default function LeadWaReplyPage() {
  return (
    <div className="space-y-5 max-w-2xl">
      <div>
        <h1 className="page-title">WA Chat replies</h1>
        <p className="page-sub">What happens to a lead’s status and follow-up when a WhatsApp reply or auto reply goes out. Applies to everyone in the company.</p>
      </div>
      <WaReplySetup />
    </div>
  )
}
