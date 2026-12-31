// Node-based Instagram flows: list, create, switch on/off. The canvas lives in InstagramFlowBuilderPage.
import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { Button, Input, Badge, EmptyState, Modal, ConfirmModal } from '@/components/ui'
import { getError } from '@/utils'
import toast from 'react-hot-toast'
import { instagramApi, type IgAccount, type IgFlowSummary } from './api/instagram'
import FlowSampleDrawer, { SAMPLE_FLOW } from './FlowSampleDrawer'
import { ListSkeleton } from '@/components/ui'

export default function InstagramFlowsPage({ channel = 'instagram' }: { channel?: 'instagram' | 'facebook' }) {
  const navigate = useNavigate()
  const base = channel === 'facebook' ? '/messenger' : '/instagram'
  const fb = channel === 'facebook'   // this page serves both channels — only the wording differs
  const [accounts, setAccounts] = useState<IgAccount[]>([])
  const [accountId, setAccountId] = useState<number | null>(null)
  const [flows, setFlows] = useState<IgFlowSummary[]>([])
  const [loading, setLoading] = useState(true)
  const [creating, setCreating] = useState(false)
  const [name, setName] = useState('')
  const [deleteId, setDeleteId] = useState<number | null>(null)
  const [sampleOpen, setSampleOpen] = useState(false)
  const [sampleBusy, setSampleBusy] = useState(false)

  const load = async (accId?: number) => {
    setLoading(true)
    try {
      const accs: IgAccount[] = (await instagramApi.accounts(channel)).data.accounts ?? []
      setAccounts(accs)
      const active = accId ?? accountId ?? accs[0]?.id ?? null
      setAccountId(active)
      if (active) setFlows((await instagramApi.flows(active, channel)).data.flows ?? [])
    } catch (e) { toast.error(getError(e)) }
    finally { setLoading(false) }
  }
  useEffect(() => { void load() }, []) // eslint-disable-line react-hooks/exhaustive-deps

  const create = async () => {
    if (!accountId || !name.trim()) return
    try {
      const r = await instagramApi.createFlow({ instagram_account_id: accountId, name: name.trim() })
      navigate(`${base}/flows/${r.data.flow.id}`)
    } catch (e) { toast.error(getError(e)) }
  }

  const createSample = async () => {
    if (!accountId) return
    setSampleBusy(true)
    try {
      const r = await instagramApi.createFlow({ instagram_account_id: accountId, name: 'Sample: comment → price list', ...SAMPLE_FLOW })
      toast.success('Sample flow created (switched off). Review it, then turn it on.')
      navigate(`${base}/flows/${r.data.flow.id}`)
    } catch (e) { toast.error(getError(e)) } finally { setSampleBusy(false) }
  }

  const toggle = async (f: IgFlowSummary) => {
    try {
      await instagramApi.toggleFlow(f.id)
      setFlows(list => list.map(x => x.id === f.id ? { ...x, is_active: !x.is_active } : x))
    } catch (e: any) {
      const errs: string[] | undefined = e?.response?.data?.errors
      toast.error(errs?.length ? errs[0] : getError(e))
    }
  }

  const remove = async () => {
    if (!deleteId) return
    try { await instagramApi.deleteFlow(deleteId); toast.success('Flow deleted.'); setDeleteId(null); void load() }
    catch (e) { toast.error(getError(e)) }
  }

  return (
    <div className="space-y-5">
      <div className="flex items-center gap-3">
        <div className="flex-1">
          <h1 className="page-title">{fb ? 'Messenger Flows' : 'Instagram Flows'}</h1>
          <p className="page-sub">
            {fb ? 'Build message journeys on a canvas: a reply, buttons and follow-up steps. Flows run before the simple Auto-DM rules.' : 'Build comment → reply → DM → follower-check journeys on a canvas. Flows run before the simple Auto-DM rules.'}
          </p>
        </div>
        {accounts.length > 1 && (
          <select className="select max-w-[180px]" value={accountId ?? ''} onChange={e => { setAccountId(+e.target.value); void load(+e.target.value) }}>
            {accounts.map(a => <option key={a.id} value={a.id}>@{a.username}</option>)}
          </select>
        )}
        <Button variant="secondary" onClick={() => setSampleOpen(true)}>See sample flow</Button>
        {accountId && <Button onClick={() => { setName(''); setCreating(true) }}>+ New flow</Button>}
      </div>

      {loading ? (
        <ListSkeleton rows={4} />
      ) : !accountId ? (
        <EmptyState icon={fb ? '💬' : '📸'} title={fb ? 'Connect a Facebook page first' : 'Connect an Instagram account first'} desc={fb ? 'Flows run on a connected page' : 'Flows run on a connected account'} />
      ) : flows.length === 0 ? (
        <EmptyState icon="🧩" title="No flows yet" desc={'e.g. comment "price" → public reply → DM with a button → check they follow you → send the price list'}
          action={<div className="flex flex-wrap justify-center gap-2"><Button onClick={() => setCreating(true)}>Create your first flow</Button><Button variant="secondary" onClick={() => setSampleOpen(true)}>See sample flow</Button></div>} />
      ) : (
        <div className="grid gap-3">
          {flows.map(f => (
            <div key={f.id} className="card p-4 flex items-center gap-3">
              <div className="flex-1 min-w-0">
                <div className="flex items-center gap-2">
                  <button onClick={() => navigate(`${base}/flows/${f.id}`)} className="font-medium text-gray-900 hover:underline truncate">{f.name}</button>
                  <Badge variant={f.is_active ? 'green' : 'gray'}>{f.is_active ? 'On' : 'Off'}</Badge>
                  <Badge variant="blue">{f.trigger_type === 'comment' ? 'Comment' : 'DM keyword'}</Badge>
                </div>
                <p className="text-xs text-gray-500 mt-1">
                  Started {f.triggered_count}×{(f.waiting_runs_count ?? 0) > 0 && ` · ${f.waiting_runs_count} waiting on a reply`}
                </p>
              </div>
              <div className="flex gap-3 text-xs whitespace-nowrap">
                <button onClick={() => toggle(f)} className="text-gray-500 hover:underline">{f.is_active ? 'Turn off' : 'Turn on'}</button>
                <button onClick={() => navigate(`${base}/flows/${f.id}`)} className="text-brand-600 hover:underline">Open builder</button>
                <button onClick={() => setDeleteId(f.id)} className="text-red-500 hover:underline">Delete</button>
              </div>
            </div>
          ))}
        </div>
      )}

      <Modal open={creating} onClose={() => setCreating(false)} title="New flow"
        footer={<div className="flex justify-end gap-2">
          <Button variant="secondary" onClick={() => setCreating(false)}>Cancel</Button>
          <Button onClick={create} disabled={!name.trim()}>Create &amp; open builder</Button>
        </div>}>
        <Input label="Flow name *" value={name} onChange={e => setName(e.target.value)} placeholder="Reel → price list (followers only)" />
      </Modal>

      <FlowSampleDrawer open={sampleOpen} onClose={() => setSampleOpen(false)} onCreate={createSample} creating={sampleBusy} canCreate={!!accountId} />

      <ConfirmModal open={deleteId !== null} title="Delete flow?" message="People already mid-flow will stop receiving its messages."
        confirmLabel="Delete" onConfirm={remove} onCancel={() => setDeleteId(null)} />
    </div>
  )
}
