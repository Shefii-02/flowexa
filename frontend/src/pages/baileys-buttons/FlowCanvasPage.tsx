// src/pages/baileys-buttons/FlowCanvasPage.tsx — the step tree of one Baileys button flow
import { useCallback, useEffect, useMemo, useState } from 'react'
import { useNavigate, useParams } from 'react-router-dom'
import toast from 'react-hot-toast'
import { baileysButtonsApi, type BbFlow, type BbNode, type BbNodeType } from '@/api'
import { Badge, Button, ConfirmModal, Input, Modal, Select, Textarea } from '@/components/ui'
import { getError } from '@/utils'
import InstructionsDrawer from './InstructionsDrawer'
import TestFlowModal from './TestFlowModal'
import { useBbNumber } from './useBbNumber'

const TYPES: Record<BbNodeType, { icon: string; label: string; hint: string }> = {
  text:    { icon: '💬', label: 'Message',  hint: 'Send a text message' },
  button:  { icon: '🔘', label: 'Buttons',  hint: 'Up to 3 reply buttons' },
  list:    { icon: '📋', label: 'List',     hint: 'Up to 10 rows' },
  media:   { icon: '🖼️', label: 'Media',    hint: 'Image, video or document' },
  delay:   { icon: '⏱️', label: 'Delay',    hint: 'Wait, then continue' },
  capture: { icon: '✍️', label: 'Ask',      hint: 'Ask a question, keep the typed answer' },
}
const MAX_CHILDREN: Partial<Record<BbNodeType, number>> = { button: 3, list: 10 }   // every other step continues to exactly one next step
const isOptionParent = (t?: BbNodeType) => t === 'button' || t === 'list'

type Draft = Partial<BbNode> & { type: BbNodeType; parent_id: number | null }

export default function FlowCanvasPage() {
  const { id } = useParams()
  const flowId = Number(id)
  const navigate = useNavigate()
  const [flow, setFlow] = useState<BbFlow | null>(null)
  const [nodes, setNodes] = useState<BbNode[]>([])
  const [limit, setLimit] = useState(30)
  const [draft, setDraft] = useState<Draft | null>(null)
  const [picking, setPicking] = useState<number | null | undefined>(undefined)   // undefined = closed; null = root; n = child of node n
  const [del, setDel] = useState<BbNode | null>(null)
  const [busy, setBusy] = useState(false)
  const [testing, setTesting] = useState(false)
  const [help, setHelp] = useState(false)
  const { numbers } = useBbNumber()

  const load = useCallback(() => baileysButtonsApi.flows.get(flowId).then(r => { setFlow(r.data.flow); setNodes(r.data.nodes); setLimit(r.data.node_limit) }).catch(e => { toast.error(getError(e)); navigate('/wa-chat/flow-button/flows') }), [flowId, navigate])
  useEffect(() => { void load() }, [load])

  const byParent = useMemo(() => {
    const m = new Map<number | null, BbNode[]>()
    nodes.forEach(n => m.set(n.parent_id, [...(m.get(n.parent_id) ?? []), n]))
    return m
  }, [nodes])
  const nodeById = useMemo(() => new Map(nodes.map(n => [n.id, n])), [nodes])
  const parentOfDraft = draft?.parent_id != null ? nodeById.get(draft.parent_id) : undefined
  const needsLabel = isOptionParent(parentOfDraft?.type)

  const startAdd = (parentId: number | null, type: BbNodeType) => { setPicking(undefined); setDraft({ type, parent_id: parentId, message: '', title: '', ...(type === 'media' ? { media_type: 'image' as const } : {}) }) }

  const save = async () => {
    if (!draft) return
    if (needsLabel && !draft.title?.trim()) { toast.error('Give this option a label'); return }
    setBusy(true)
    try {
      const { id: nodeId, ...body } = draft as BbNode
      if (nodeId) await baileysButtonsApi.nodes.update(flowId, nodeId, body)
      else await baileysButtonsApi.nodes.create(flowId, body as Draft)
      setDraft(null); await load()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  const remove = async () => {
    if (!del) return
    try { await baileysButtonsApi.nodes.remove(flowId, del.id); setDel(null); await load() } catch (e) { toast.error(getError(e)) }
  }

  const preview = (n: BbNode) => n.type === 'delay' ? `Wait ${n.delay_seconds ?? 0}s` : n.type === 'media' ? `${n.media_type ?? 'media'}: ${n.media_url ?? ''}` : (n.message || '(no message)')

  const renderNode = (n: BbNode, depth: number): JSX.Element => {
    const kids = byParent.get(n.id) ?? []
    const max = MAX_CHILDREN[n.type] ?? 1
    const full = kids.length >= max
    return (
      <div key={n.id} className={depth ? 'ml-6 border-l-2 border-gray-100 pl-4' : ''}>
        <div className="card p-3 my-2 flex items-start gap-3">
          <span className="text-lg leading-none mt-0.5">{TYPES[n.type].icon}</span>
          <div className="flex-1 min-w-0">
            <div className="flex items-center gap-2 flex-wrap">
              {n.title && <Badge variant="blue">{n.title}</Badge>}
              <span className="text-xs text-gray-400">{TYPES[n.type].label}{n.type === 'capture' && n.capture_key ? ` → {${n.capture_key}}` : ''}</span>
            </div>
            <p className="text-sm text-gray-700 whitespace-pre-wrap break-words mt-0.5">{preview(n)}</p>
          </div>
          <div className="flex gap-1.5 shrink-0">
            {!full && <Button size="sm" variant="secondary" onClick={() => setPicking(n.id)}>{isOptionParent(n.type) ? '+ Option' : '+ Next'}</Button>}
            <Button size="sm" variant="secondary" onClick={() => setDraft({ ...n })}>Edit</Button>
            <Button size="sm" variant="secondary" onClick={() => setDel(n)}>✕</Button>
          </div>
        </div>
        {isOptionParent(n.type) && <p className="text-[11px] text-gray-400 ml-1">{kids.length} / {max} options</p>}
        {kids.map(k => renderNode(k, depth + 1))}
      </div>
    )
  }

  const roots = byParent.get(null) ?? []
  const atLimit = nodes.length >= limit

  return (
    <div className="space-y-5">
      <div className="flex items-start justify-between gap-4 flex-wrap">
        <div>
          <button className="text-xs text-gray-400 hover:text-gray-600" onClick={() => navigate('/wa-chat/flow-button/flows')}>← All flows</button>
          <h1 className="page-title">{flow?.name ?? 'Flow'}</h1>
          <p className="page-sub">{numbers.find(n => n.id === flow?.number_id)?.label ?? 'Number'} · {nodes.length} / {limit} steps · {flow?.status === 'active' ? 'Active' : 'Draft'} · starts when a customer types: {flow?.trigger_keywords?.join(', ') || '—'}</p>
        </div>
        <div className="flex gap-2 flex-wrap">
          <Button variant="secondary" onClick={() => setHelp(true)}>📖 How it works</Button>
          <Button variant="secondary" disabled={nodes.length === 0} onClick={() => setTesting(true)}>▶ Test flow</Button>
          {roots.length === 0 && <Button disabled={atLimit} onClick={() => setPicking(null)}>+ Add first step</Button>}
        </div>
      </div>

      {roots.length === 0 ? <div className="card p-8 text-center text-sm text-gray-500">No steps yet. Add a first step — usually a Buttons or List step.</div> : roots.map(r => renderNode(r, 0))}
      {atLimit && <p className="text-xs text-amber-600">This flow has reached its limit of {limit} steps.</p>}

      <Modal open={picking !== undefined} onClose={() => setPicking(undefined)} title="Add a step" size="sm">
        <div className="grid gap-2">
          {(Object.keys(TYPES) as BbNodeType[]).map(t => (
            <button key={t} className="card p-3 text-left hover:border-brand-300" onClick={() => startAdd(picking ?? null, t)}>
              <span className="mr-2">{TYPES[t].icon}</span><b className="text-sm">{TYPES[t].label}</b><span className="block text-xs text-gray-400">{TYPES[t].hint}</span>
            </button>
          ))}
        </div>
      </Modal>

      <Modal open={!!draft} onClose={() => setDraft(null)} title={draft ? `${draft.id ? 'Edit' : 'New'} ${TYPES[draft.type].label.toLowerCase()} step` : ''} size="md"
        footer={<><Button variant="secondary" onClick={() => setDraft(null)}>Cancel</Button><Button onClick={save} loading={busy}>Save</Button></>}>
        {draft && (
          <div className="space-y-4">
            {needsLabel && <Input label="Option label *" value={draft.title ?? ''} maxLength={needsLabel && parentOfDraft?.type === 'button' ? 20 : 24}
              onChange={e => setDraft({ ...draft, title: e.target.value })} />}
            {draft.type !== 'delay' && (
              <Textarea label={draft.type === 'media' ? 'Caption' : draft.type === 'capture' ? 'Question to ask' : 'Message'} rows={4}
                value={draft.message ?? ''} onChange={e => setDraft({ ...draft, message: e.target.value })} />
            )}
            {draft.type === 'media' && (
              <>
                <Select label="Media type" value={draft.media_type ?? 'image'} onChange={e => setDraft({ ...draft, media_type: e.target.value as BbNode['media_type'] })}
                  options={[{ value: 'image', label: 'Image' }, { value: 'video', label: 'Video' }, { value: 'document', label: 'Document' }]} />
                <Input label="Public file URL *" value={draft.media_url ?? ''} placeholder="https://… (public https link)" onChange={e => setDraft({ ...draft, media_url: e.target.value })} />
              </>
            )}
            {draft.type === 'delay' && <Input label="Wait (seconds) *" type="number" min={1} value={draft.delay_seconds ?? ''} onChange={e => setDraft({ ...draft, delay_seconds: Number(e.target.value) || null })} />}
            {draft.type === 'capture' && <Input label="Save the answer as *" value={draft.capture_key ?? ''} placeholder="name" onChange={e => setDraft({ ...draft, capture_key: e.target.value.replace(/[^A-Za-z0-9_]/g, '') })} />}
          </div>
        )}
      </Modal>

      {testing && flow && <TestFlowModal nodes={nodes} flowName={flow.name} onClose={() => setTesting(false)} />}
      <InstructionsDrawer open={help} onClose={() => setHelp(false)} />
      <ConfirmModal open={!!del} title="Delete step" message="This step and everything after it will be deleted." confirmLabel="Delete" onConfirm={remove} onCancel={() => setDel(null)} />
    </div>
  )
}
