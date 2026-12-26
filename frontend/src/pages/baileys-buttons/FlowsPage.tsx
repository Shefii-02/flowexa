// src/pages/baileys-buttons/FlowsPage.tsx — the Baileys button flows of the chosen number (WA Chat → Flow Chat Button → Flow Builder)
import { useCallback, useEffect, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import toast from 'react-hot-toast'
import { baileysButtonsApi, type BbFlow } from '@/api'
import { Badge, Button, ConfirmModal, EmptyState, Input, Modal, TableSkeleton } from '@/components/ui'
import { getError } from '@/utils'
import InstructionsDrawer from './InstructionsDrawer'
import NumberSelector from './NumberSelector'
import { useBbNumber } from './useBbNumber'

export default function FlowsPage() {
  const navigate = useNavigate()
  const { numbers, current, setCurrentId, loading: loadingNumbers } = useBbNumber()
  const [flows, setFlows] = useState<BbFlow[]>([])
  const [limit, setLimit] = useState(30)
  const [loading, setLoading] = useState(true)
  const [edit, setEdit] = useState<Partial<BbFlow> | null>(null)
  const [kw, setKw] = useState('')
  const [del, setDel] = useState<BbFlow | null>(null)
  const [busy, setBusy] = useState(false)
  const [help, setHelp] = useState(false)
  const numberId = current?.id

  const load = useCallback(() => {
    if (!numberId) { setFlows([]); setLoading(false); return Promise.resolve() }
    setLoading(true)
    return baileysButtonsApi.flows.list({ number_id: numberId }).then(r => { setFlows(r.data.flows); setLimit(r.data.node_limit) }).catch(e => toast.error(getError(e))).finally(() => setLoading(false))
  }, [numberId])
  useEffect(() => { void load() }, [load])

  const openEdit = (f: Partial<BbFlow>) => { setEdit(f); setKw((f.trigger_keywords ?? []).join(', ')) }
  const keywords = () => kw.split(',').map(k => k.trim()).filter(Boolean)

  const save = async () => {
    if (!edit?.name?.trim() || !numberId) { toast.error('Give the flow a name'); return }
    setBusy(true)
    try {
      const any = edit.trigger_type === 'any'
      if (!any && keywords().length === 0 && !window.confirm('This flow has no keywords, so it can only be tested until you add some (or set it to start on a first message). Save anyway?')) { setBusy(false); return }
      const body = { name: edit.name.trim(), trigger_type: (any ? 'any' : 'keyword') as 'any' | 'keyword', trigger_keywords: any ? [] : keywords() }
      if (edit.id) { await baileysButtonsApi.flows.update(edit.id, body); toast.success('Saved.') }
      else { const r = await baileysButtonsApi.flows.create({ ...body, number_id: numberId }); toast.success('Flow created.'); navigate(`/wa-chat/flow-button/flows/${r.data.flow.id}`) }
      setEdit(null); void load()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  const samples = async () => {
    if (!numberId) return
    setBusy(true)
    try {
      const r = await baileysButtonsApi.flows.seedSamples(numberId)
      toast.success(r.data.flows.length ? `${r.data.flows.length} sample flows created — open one and press ▶ Test flow.` : 'The sample flows are already here.')
      void load()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  const toggle = async (f: BbFlow) => {
    try {
      await (f.status === 'active' ? baileysButtonsApi.flows.deactivate(f.id) : baileysButtonsApi.flows.activate(f.id))
      toast.success(f.status === 'active' ? 'Deactivated.' : 'Activated.'); void load()
    } catch (e) { toast.error(getError(e)) }
  }

  const remove = async () => {
    if (!del) return
    try { await baileysButtonsApi.flows.remove(del.id); toast.success('Deleted.'); setDel(null); void load() }
    catch (e) { toast.error(getError(e)) }
  }

  if (!loadingNumbers && numbers.length === 0) {
    return <div className="card"><EmptyState icon="📱" title="Link a number first" desc="Flows run on a connected WhatsApp number." action={<Link to="/wa-chat/flow-button/number"><Button>Go to Button Number</Button></Link>} /></div>
  }

  return (
    <div className="space-y-5">
      <div className="flex items-start justify-between gap-4 flex-wrap">
        <div>
          <h1 className="page-title">Flow Builder — Button Number</h1>
          <p className="page-sub">Flows sent from your connected WhatsApp number as buttons and lists. Up to {limit} steps per flow. Separate from the WA Cloud flows.</p>
        </div>
        <div className="flex items-end gap-2 flex-wrap">
          <NumberSelector numbers={numbers} value={current?.id ?? null} onChange={setCurrentId} />
          <Button variant="secondary" onClick={() => setHelp(true)}>📖 How it works</Button>
          <Button variant="secondary" disabled={busy || !numberId} onClick={samples}>✨ Create sample flows</Button>
          <Button disabled={!numberId} onClick={() => openEdit({ name: '', trigger_keywords: [] })}>+ New flow</Button>
        </div>
      </div>

      <div className="card">
        <div className="table-wrapper">
          {loading ? <TableSkeleton rows={4} cols={4} /> : flows.length === 0 ? (
            <EmptyState icon="🧭" title="No flows on this number yet" desc="Create all three ready-made sample flows in one click, or start your own."
              action={<div className="flex gap-2 justify-center"><Button disabled={busy} onClick={samples}>✨ Create sample flows</Button><Button variant="secondary" onClick={() => openEdit({ name: '', trigger_keywords: [] })}>+ New flow</Button></div>} />
          ) : (
            <table className="table">
              <thead><tr><th>Flow</th><th>Starts when</th><th>Steps</th><th>Status</th><th className="text-right">Actions</th></tr></thead>
              <tbody>
                {flows.map(f => (
                  <tr key={f.id}>
                    <td><button className="font-medium text-sm text-brand-700 hover:underline" onClick={() => navigate(`/wa-chat/flow-button/flows/${f.id}`)}>{f.name}</button></td>
                    <td className="text-xs text-gray-500">{f.trigger_type === 'any' ? <Badge variant="blue">Any first message</Badge> : f.trigger_keywords?.length ? f.trigger_keywords.join(', ') : <span className="text-amber-600">no keywords yet</span>}</td>
                    <td className="text-sm">{f.nodes_count ?? 0} / {limit}</td>
                    <td><Badge variant={f.status === 'active' ? 'green' : 'gray'}>{f.status === 'active' ? 'Active' : 'Draft'}</Badge></td>
                    <td className="text-right whitespace-nowrap space-x-2">
                      <Button size="sm" variant="secondary" onClick={() => navigate(`/wa-chat/flow-button/flows/${f.id}`)}>Open</Button>
                      <Button size="sm" variant="secondary" onClick={() => toggle(f)}>{f.status === 'active' ? 'Deactivate' : 'Activate'}</Button>
                      <Button size="sm" variant="secondary" onClick={() => openEdit(f)}>Edit</Button>
                      <Button size="sm" variant="secondary" onClick={() => setDel(f)}>Delete</Button>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          )}
        </div>
      </div>

      <Modal open={!!edit} onClose={() => setEdit(null)} title={edit?.id ? `Edit — ${edit.name}` : `New flow on ${current?.label ?? ''}`} size="md"
        footer={<><Button variant="secondary" onClick={() => setEdit(null)}>Cancel</Button><Button onClick={save} loading={busy}>Save</Button></>}>
        <div className="space-y-4">
          <Input label="Flow name *" value={edit?.name ?? ''} onChange={e => setEdit(v => ({ ...v, name: e.target.value }))} />
          <div>
            <label className="label">Starts when</label>
            <div className="grid gap-2">
              {([['keyword', 'The customer types a keyword', 'Exact word(s) you choose, like "menu" or "offers".'], ['any', 'The customer sends their first message', 'Answers any message that matches no keyword, once a day per customer. One such flow per number.']] as const).map(([v, t, h]) => (
                <label key={v} className={`flex cursor-pointer items-start gap-2 rounded-lg border p-2.5 text-sm ${(edit?.trigger_type ?? 'keyword') === v ? 'border-brand-500 bg-brand-50' : 'border-gray-200 hover:bg-gray-50'}`}>
                  <input type="radio" className="mt-0.5" checked={(edit?.trigger_type ?? 'keyword') === v} onChange={() => setEdit(e => ({ ...e, trigger_type: v }))} />
                  <span><b className="text-gray-800">{t}</b><span className="block text-xs text-gray-500">{h}</span></span>
                </label>
              ))}
            </div>
          </div>
          {(edit?.trigger_type ?? 'keyword') === 'keyword' && (
            <div>
              <Input label="Trigger keywords" value={kw} placeholder="hi, menu, offers" onChange={e => setKw(e.target.value)} />
              <p className="text-xs text-gray-400 mt-1">Comma separated. A customer typing exactly one of these starts the flow (when it is active).</p>
            </div>
          )}
        </div>
      </Modal>

      <ConfirmModal open={!!del} title="Delete flow" message={<>Delete <b>{del?.name}</b> and all its steps? This cannot be undone.</>}
        confirmLabel="Delete" onConfirm={remove} onCancel={() => setDel(null)} />
      <InstructionsDrawer open={help} onClose={() => setHelp(false)} />
    </div>
  )
}
