// src/pages/flow/FlowBuildersPage.tsx
// Multiple flow builders — only one active at a time
// Season flows, keyword triggers, activate/switch
// src/pages/flow/FlowBuildersPage.tsx
// Multiple flow builders — only one active at a time
// Season flows, keyword triggers, activate/switch, live preview simulator
// src/pages/flow/FlowBuildersPage.tsx
import { usePermission } from '@/store'
import { useEffect, useState, useCallback } from 'react'
import { useNavigate } from 'react-router-dom'
import { flowBuilderApi } from '@/api'
import { Button, Input, Modal, ConfirmModal, Badge, EmptyState } from '@/components/ui'
import { fmt, getError } from '@/utils'
import { FlowImportExportModal } from './components/FlowImportExportModal.tsx'
import toast from 'react-hot-toast'
import SeedSamplesButton from '@/components/shared/SeedSamplesButton'
import { pid } from '@/lib/publicId'

const TRIGGER_TYPES = [
  { value: 'default', label: 'Default',  icon: '🌿', desc: 'Fallback when no other flow matches' },
  { value: 'keyword', label: 'Keyword',  icon: '🔑', desc: 'Triggered by specific keyword message' },
  { value: 'season',  label: 'Season',   icon: '📅', desc: 'Active between specific start & end dates' },
]

const DEFAULT_FORM = {
  name: '', description: '', trigger_type: 'default',
  trigger_keywords: [] as string[],
  active_from: '', active_until: '',
}

export default function FlowBuildersPage() {
  const canDelete = usePermission('flow_builder.delete')   // a role that cannot delete is not offered Delete
  const navigate  = useNavigate()
  const [builders,   setBuilders]   = useState<any[]>([])
  const [loading,    setLoading]    = useState(true)
  const [showForm,   setShowForm]   = useState(false)
  const [editB,      setEditB]      = useState<any>(null)
  const [delB,       setDelB]       = useState<any>(null)
  const [activating, setActivating] = useState<number | null>(null)
  const [saving,     setSaving]     = useState(false)
  const [kwInput,    setKwInput]    = useState('')
  const [form,       setForm]       = useState(DEFAULT_FORM)
  const [importExport, setImportExport] = useState<{
    mode: 'import' | 'export'
    builderId?:   number
    builderName?: string
  } | null>(null)

  const set = (k: string, v: any) => setForm(f => ({ ...f, [k]: v }))

  const load = useCallback(() => {
    setLoading(true)
    flowBuilderApi.list()
      .then(r => setBuilders(r.data.builders || []))
      .catch(e => toast.error(getError(e)))
      .finally(() => setLoading(false))
  }, [])

  useEffect(() => { load() }, [load])

  const openCreate = () => {
    setEditB(null)
    setForm(DEFAULT_FORM)
    setKwInput('')
    setShowForm(true)
  }

  const openEdit = (b: any) => {
    setEditB(b)
    setForm({
      name:             b.name,
      description:      b.description    || '',
      trigger_type:     b.trigger_type   || 'default',
      trigger_keywords: Array.isArray(b.trigger_keywords) ? b.trigger_keywords : [],
      active_from:      b.active_from?.slice(0, 16) || '',
      active_until:     b.active_until?.slice(0, 16) || '',
    })
    setKwInput('')
    setShowForm(true)
  }

  const addKeyword = () => {
    const kw = kwInput.trim().toLowerCase()
    if (!kw) return
    if (form.trigger_keywords.includes(kw)) { toast.error('Already added'); return }
    set('trigger_keywords', [...form.trigger_keywords, kw])
    setKwInput('')
  }

  const removeKeyword = (kw: string) =>
    set('trigger_keywords', form.trigger_keywords.filter((k: string) => k !== kw))

  const handleSave = async () => {
    if (!form.name.trim()) { toast.error('Name required'); return }
    if (form.trigger_type === 'keyword' && form.trigger_keywords.length === 0) {
      toast.error('Add at least one keyword'); return
    }
    if (form.trigger_type === 'season' && (!form.active_from || !form.active_until)) {
      toast.error('Set active from and until dates'); return
    }
    setSaving(true)
    try {
      if (editB) {
        await flowBuilderApi.update(editB.id, form)
        toast.success('Updated.')
      } else {
        await flowBuilderApi.create(form)
        toast.success('Flow builder created.')
      }
      setShowForm(false)
      load()
    } catch (e) { toast.error(getError(e)) }
    finally     { setSaving(false) }
  }

  const handleActivate = async (id: number) => {
    setActivating(id)
    try {
      const { data } = await flowBuilderApi.activate(id)
      toast.success(data.message)
      load()
    } catch (e) { toast.error(getError(e)) }
    finally     { setActivating(null) }
  }

  const handleDeactivate = async (id: number) => {
    try {
      await flowBuilderApi.deactivate(id)
      toast.success('Deactivated.')
      load()
    } catch (e) { toast.error(getError(e)) }
  }

  const handleDelete = async () => {
    try {
      await flowBuilderApi.delete(delB.id)
      toast.success('Deleted.')
      setDelB(null)
      load()
    } catch (e) { toast.error(getError(e)) }
  }

  const activeBuilder = builders.find(b => b.is_active && b.trigger_type === 'default')

  return (
    <div className="space-y-5">

      {/* ── Header ── */}
      <div className="flex items-start justify-between gap-4 flex-wrap">
        <div>
          <h1 className="page-title">Flow Builders</h1>
          <p className="page-sub">{builders.length} builders — one active per trigger type at a time</p>
        </div>
        <div className="flex gap-2 flex-wrap">
          <Button
            variant="secondary"
            onClick={() => setImportExport({ mode: 'import' })}
          >
            ⬆️ Import JSON
          </Button>
          <SeedSamplesButton seed={flowBuilderApi.seedSamples} onDone={load} />
          <Button onClick={openCreate}>+ New builder</Button>
        </div>
      </div>

      {/* ── How it works ── */}
      <div className="bg-brand-50 border border-brand-200 rounded-xl p-4 text-sm">
        <p className="font-semibold text-brand-800 mb-2">Flow priority order when customer sends a message:</p>
        <div className="grid grid-cols-3 gap-3 text-xs">
          {[
            ['🔑 Keyword', 'Customer sends a matching keyword → triggers that flow immediately'],
            ['📅 Season',  'Today is within the active date range → uses season flow'],
            ['🌿 Default', 'No keyword or season matched → uses the default active flow'],
          ].map(([t, d]) => (
            <div key={t} className="bg-white border border-brand-100 rounded-lg p-3">
              <p className="font-semibold text-brand-700 mb-1">{t}</p>
              <p className="text-brand-600">{d}</p>
            </div>
          ))}
        </div>
      </div>

      {/* ── Active default banner ── */}
      {activeBuilder && (
        <div className="bg-green-50 border border-green-300 rounded-xl px-4 py-3 flex items-center justify-between gap-4">
          <div className="flex items-center gap-3">
            <div className="w-2.5 h-2.5 rounded-full bg-green-500 animate-pulse flex-shrink-0" />
            <div>
              <span className="font-semibold text-green-800">Active default: {activeBuilder.name}</span>
              <span className="text-xs text-green-600 ml-2">
                · {activeBuilder.nodes_count} nodes
              </span>
            </div>
          </div>
          <button
            onClick={() => navigate(`/flow-builders/${pid(activeBuilder.id)}`)}
            className="text-xs text-green-700 font-medium hover:underline"
          >
            Edit nodes →
          </button>
        </div>
      )}

      {/* ── Builder list ── */}
      {loading ? (
        <div className="card p-10 text-center text-gray-400">Loading...</div>
      ) : builders.length === 0 ? (
        <EmptyState
          icon="🌿"
          title="No flow builders"
          desc="Create your first WhatsApp chatbot flow or import from a JSON file"
          action={
            <div className="flex gap-2 justify-center">
              <Button onClick={openCreate}>Create builder</Button>
              <Button variant="secondary" onClick={() => setImportExport({ mode: 'import' })}>
                Import JSON
              </Button>
            </div>
          }
        />
      ) : (
        <div className="space-y-3">
          {builders.map(b => {
            const triggerInfo = TRIGGER_TYPES.find(t => t.value === b.trigger_type)
            const isActivating = activating === b.id

            return (
              <div
                key={b.id}
                className={`card border-2 transition-all ${
                  b.is_active ? 'border-green-300 shadow-sm' : 'border-transparent'
                }`}
              >
                <div className="p-5">
                  <div className="flex items-start gap-4">

                    {/* Icon */}
                    <div className={`w-11 h-11 rounded-xl flex items-center justify-center text-xl flex-shrink-0 ${
                      b.is_active ? 'bg-green-100' : 'bg-gray-100'
                    }`}>
                      {triggerInfo?.icon || '🌿'}
                    </div>

                    {/* Info */}
                    <div className="flex-1 min-w-0">
                      <div className="flex items-center gap-2 flex-wrap">
                        <h3 className="font-bold text-gray-900">{b.name}</h3>

                        {b.is_active && (
                          <span className="text-xs bg-green-100 text-green-700 border border-green-300 px-2 py-0.5 rounded-full font-semibold">
                            🟢 Active
                          </span>
                        )}

                        <Badge variant="blue">{b.trigger_type}</Badge>

                        <span className="text-xs text-gray-400">
                          {b.nodes_count || 0} nodes
                          {b.active_nodes_count != null && b.active_nodes_count !== b.nodes_count
                            ? ` (${b.active_nodes_count} active)`
                            : ''}
                        </span>
                      </div>

                      {b.description && (
                        <p className="text-xs text-gray-400 mt-0.5">{b.description}</p>
                      )}

                      {/* Keywords */}
                      {b.trigger_type === 'keyword' && (Array.isArray(b.trigger_keywords) ? b.trigger_keywords : []).length > 0 && (
                        <div className="flex gap-1.5 flex-wrap mt-2">
                          {(Array.isArray(b.trigger_keywords) ? b.trigger_keywords : []).map((kw: string) => (
                            <span
                              key={kw}
                              className="bg-blue-50 text-blue-600 text-xs px-2 py-0.5 rounded-full border border-blue-200 font-mono"
                            >
                              {kw}
                            </span>
                          ))}
                        </div>
                      )}

                      {/* Season dates */}
                      {b.trigger_type === 'season' && (
                        <p className="text-xs text-gray-500 mt-1.5">
                          📅 {b.active_from?.slice(0, 16)?.replace('T', ' ')}
                          {' → '}
                          {b.active_until?.slice(0, 16)?.replace('T', ' ')}
                          {(() => {
                            const now = new Date()
                            const from = new Date(b.active_from)
                            const until = new Date(b.active_until)
                            if (now >= from && now <= until) return <span className="ml-2 text-green-500 font-medium">● In range</span>
                            if (now < from) return <span className="ml-2 text-amber-500">⏳ Upcoming</span>
                            return <span className="ml-2 text-gray-400">Expired</span>
                          })()}
                        </p>
                      )}

                      {/* Stats */}
                      <div className="flex gap-4 mt-2 text-xs text-gray-400">
                        <span>🔥 {b.total_sessions || 0} sessions</span>
                        <span>🎯 {b.total_leads || 0} leads</span>
                        <span>Created {b.created_at?.slice(0, 10)}</span>
                      </div>
                    </div>

                    {/* Actions */}
                    <div className="flex items-center gap-2 flex-wrap flex-shrink-0">

                      {/* Activate / Deactivate */}
                      {b.is_active ? (
                        <Button
                          variant="secondary"
                          onClick={() => handleDeactivate(b.id)}
                          className="text-xs"
                        >
                          ⏸ Deactivate
                        </Button>
                      ) : (
                        <Button
                          variant="secondary"
                          onClick={() => handleActivate(b.id)}
                          loading={isActivating}
                          className="text-xs"
                        >
                          ▶ Activate
                        </Button>
                      )}

                      {/* Edit nodes */}
                      <Button
                        variant="secondary"
                        onClick={() => navigate(`/flow-builders/${pid(b.id)}`)}
                        className="text-xs"
                      >
                        🌿 Nodes
                      </Button>

                      {/* ⋯ menu */}
                      <MoreMenu
                        onEdit={() => openEdit(b)}
                        onExport={() => setImportExport({ mode: 'export', builderId: b.id, builderName: b.name })}
                        onDelete={!b.is_active && canDelete ? () => setDelB(b) : undefined}
                      />
                    </div>
                  </div>
                </div>
              </div>
            )
          })}
        </div>
      )}

      {/* ── Create / Edit Modal ── */}
      <Modal
        open={showForm}
        onClose={() => setShowForm(false)}
        title={editB ? `Edit — ${editB.name}` : 'New flow builder'}
        size="md"
        footer={
          <>
            <Button variant="secondary" onClick={() => setShowForm(false)}>Cancel</Button>
            <Button onClick={handleSave} loading={saving}>
              {editB ? 'Save changes' : 'Create builder'}
            </Button>
          </>
        }
      >
        <div className="space-y-4">
          <Input
            label="Name *"
            placeholder="Main Flow / Onam Special / Support Flow"
            value={form.name}
            onChange={e => set('name', e.target.value)}
            autoFocus
          />

          <Input
            label="Description"
            placeholder="Brief description (internal use)"
            value={form.description}
            onChange={e => set('description', e.target.value)}
          />

          {/* Trigger type */}
          <div>
            <label className="label">Trigger type *</label>
            <div className="grid grid-cols-3 gap-2">
              {TRIGGER_TYPES.map(t => (
                <button
                  key={t.value}
                  type="button"
                  onClick={() => set('trigger_type', t.value)}
                  className={`p-3 rounded-xl border text-left transition-all ${
                    form.trigger_type === t.value
                      ? 'border-brand-500 bg-brand-50'
                      : 'border-gray-200 hover:border-gray-300'
                  }`}
                >
                  <div className="text-xl mb-1">{t.icon}</div>
                  <div className="text-sm font-semibold">{t.label}</div>
                  <div className="text-xs text-gray-400 mt-0.5">{t.desc}</div>
                </button>
              ))}
            </div>
          </div>

          {/* Keywords */}
          {form.trigger_type === 'keyword' && (
            <div>
              <label className="label">Trigger keywords *</label>
              <p className="text-xs text-gray-400 mb-2">
                Customer sending any of these exact words will trigger this flow
              </p>
              <div className="flex gap-2">
                <input
                  className="form-control flex-1"
                  placeholder="e.g. onam, offer, crack30"
                  value={kwInput}
                  onChange={e => setKwInput(e.target.value)}
                  onKeyDown={e => e.key === 'Enter' && addKeyword()}
                />
                <Button variant="secondary" onClick={addKeyword}>Add</Button>
              </div>
              {form.trigger_keywords.length > 0 && (
                <div className="flex gap-2 flex-wrap mt-2">
                  {form.trigger_keywords.map((kw: string) => (
                    <span
                      key={kw}
                      className="inline-flex items-center gap-1 bg-blue-50 text-blue-700 text-xs px-2.5 py-1 rounded-full border border-blue-200 font-mono"
                    >
                      {kw}
                      <button
                        onClick={() => removeKeyword(kw)}
                        className="hover:text-red-500 ml-0.5"
                      >×</button>
                    </span>
                  ))}
                </div>
              )}
            </div>
          )}

          {/* Season dates */}
          {form.trigger_type === 'season' && (
            <div className="grid grid-cols-2 gap-4">
              <div>
                <label className="label">Active from * <span className="text-xs text-gray-400">(IST)</span></label>
                <input
                  type="datetime-local"
                  className="form-control"
                  value={form.active_from}
                  onChange={e => set('active_from', e.target.value)}
                />
              </div>
              <div>
                <label className="label">Active until * <span className="text-xs text-gray-400">(IST)</span></label>
                <input
                  type="datetime-local"
                  className="form-control"
                  value={form.active_until}
                  onChange={e => set('active_until', e.target.value)}
                />
              </div>
              <div className="col-span-2 bg-amber-50 border border-amber-200 rounded-lg p-3 text-xs text-amber-700">
                ⏰ Outside this date range, the default flow will be used instead.
                Make sure your APP_TIMEZONE is set to Asia/Kolkata in .env
              </div>
            </div>
          )}
        </div>
      </Modal>

      {/* ── Delete confirm ── */}
      <ConfirmModal
        open={!!delB}
        title="Delete flow builder?"
        message={`Delete "${delB?.name}"? All ${delB?.nodes_count || 0} nodes will also be deleted permanently.`}
        onConfirm={handleDelete}
        onCancel={() => setDelB(null)}
        confirmLabel="Delete builder"
        confirmVariant="danger"
      />

      {/* ── Import / Export modal ── */}
      {importExport && (
        <FlowImportExportModal
          mode={importExport.mode}
          builderId={importExport.builderId}
          builderName={importExport.builderName}
          onClose={() => setImportExport(null)}
          onImported={() => { setImportExport(null); load() }}
        />
      )}
    </div>
  )
}

// ── Simple three-dot menu ─────────────────────────────────────────────────────
function MoreMenu({
  onEdit, onExport, onDelete,
}: {
  onEdit:    () => void
  onExport:  () => void
  onDelete?: () => void
}) {
  const [open, setOpen] = useState(false)

  return (
    <div className="relative">
      <button
        onClick={() => setOpen(o => !o)}
        className="w-8 h-8 rounded-lg border border-gray-200 flex items-center justify-center text-gray-500 hover:bg-gray-50 text-lg"
      >
        ⋯
      </button>

      {open && (
        <>
          <div className="fixed inset-0 z-40" onClick={() => setOpen(false)} />
          <div className="absolute right-0 top-full mt-1 bg-white border border-gray-200 rounded-xl shadow-lg overflow-hidden z-50 min-w-[140px]">
            <button
              onClick={() => { onEdit(); setOpen(false) }}
              className="w-full text-left px-4 py-2.5 text-sm hover:bg-gray-50 flex items-center gap-2"
            >
              ✏️ Edit settings
            </button>
            <button
              onClick={() => { onExport(); setOpen(false) }}
              className="w-full text-left px-4 py-2.5 text-sm hover:bg-gray-50 flex items-center gap-2"
            >
              ⬇️ Export JSON
            </button>
            {onDelete && (
              <>
                <div className="border-t border-gray-100" />
                <button
                  onClick={() => { onDelete(); setOpen(false) }}
                  className="w-full text-left px-4 py-2.5 text-sm text-red-500 hover:bg-red-50 flex items-center gap-2"
                >
                  🗑️ Delete
                </button>
              </>
            )}
          </div>
        </>
      )}
    </div>
  )
}
// import { useEffect, useState, useCallback, useRef } from 'react'
// import { flowBuilderApi, flowNodeApi, surveyFormApi, templateApi } from '@/api'
// import { Button, Input, Modal, ConfirmModal, Badge, EmptyState } from '@/components/ui'
// import { fmt, getError } from '@/utils'
// import toast from 'react-hot-toast'

// const TRIGGER_TYPES = [
//   { value:'default', label:'Default',  desc:'Active as fallback when no other flow matches', icon:'🌿' },
//   { value:'keyword', label:'Keyword',  desc:'Triggered when customer sends a specific word', icon:'🔑' },
//   { value:'season',  label:'Season',   desc:'Active only between specific start and end dates', icon:'📅' },
// ]

// const DEFAULT_FORM = {
//   name:'', description:'', trigger_type:'default',
//   trigger_keywords:[] as string[], active_from:'', active_until:'',
// }

// // ── Live Preview simulator ────────────────────────────────────────────────────
// // Walks a builder's node tree client-side, like a customer would in WhatsApp.
// // Nothing here calls the real send API or writes any data — it's purely a local
// // walkthrough of what a customer would see, built from the same node/survey/
// // template data your flow already references.
// type ChatBubble = { id: string; from: 'bot' | 'you'; text?: string; kind?: 'options' | 'note' }

// function FlowLivePreview({ builderId, onClose }: { builderId: number; onClose: () => void }) {
//   const [nodes, setNodes] = useState<any[]>([])
//   const [loading, setLoading] = useState(true)
//   const [bubbles, setBubbles] = useState<ChatBubble[]>([])
//   const [currentNode, setCurrentNode] = useState<any>(null)
//   const [surveyState, setSurveyState] = useState<{ form: any; index: number; nodeId: number } | null>(null)
//   const [surveyAnswer, setSurveyAnswer] = useState('')
//   const scrollRef = useRef<HTMLDivElement>(null)

//   useEffect(() => {
//     setLoading(true)
//     flowNodeApi.list(builderId)
//       .then(r => { setNodes(r.data.nodes || []); startAt(r.data.nodes || [], null) })
//       .catch(e => toast.error(getError(e)))
//       .finally(() => setLoading(false))
//   }, [builderId]) // eslint-disable-line react-hooks/exhaustive-deps

//   useEffect(() => {
//     scrollRef.current?.scrollTo({ top: scrollRef.current.scrollHeight, behavior: 'smooth' })
//   }, [bubbles])

//   const push = (b: Omit<ChatBubble, 'id'>) => setBubbles(prev => [...prev, { ...b, id: Math.random().toString(36).slice(2) }])

//   const childrenOf = (nodeList: any[], parentId: number | null) =>
//     nodeList.filter(n => (n.parent_id ?? null) === parentId && n.is_active).sort((a, b) => (a.sort_order ?? 0) - (b.sort_order ?? 0))

//   // Enter the root of the flow (or a specific node when the customer picks an option)
//   const startAt = async (nodeList: any[], node: any) => {
//     setSurveyState(null)
//     if (!node) {
//       const roots = childrenOf(nodeList, null)
//       node = roots[0]
//       if (!node) {
//         push({ from: 'bot', text: 'Welcome! 👋 How can we help you today?' })
//         setCurrentNode(null)
//         return
//       }
//     }
//     await enterNode(nodeList, node)
//   }

//   const enterNode = async (nodeList: any[], node: any) => {
//     setCurrentNode(node)

//     if (node.is_dynamic) {
//       push({ from: 'bot', kind: 'note', text: '⚡ Dynamic node — options are fetched live from an external API at message time and can\'t be simulated here.' })
//       return
//     }

//     if (node.type === 'survey' && node.survey_form_id) {
//       try {
//         const { data } = await surveyFormApi.show(node.survey_form_id)
//         const form = data.form
//         if (form.description) push({ from: 'bot', text: form.description })
//         setSurveyState({ form, index: 0, nodeId: node.id })
//         if (form.fields?.[0]) push({ from: 'bot', text: form.fields[0].question_text })
//       } catch {
//         push({ from: 'bot', kind: 'note', text: '⚠️ Could not load the linked survey form for preview.' })
//       }
//       return
//     }

//     if (node.type === 'template' && node.wa_template_id) {
//       try {
//         const { data } = await templateApi.show(node.wa_template_id)
//         const t = data.template
//         push({ from: 'bot', text: `📨 [Template: ${t.name}]\n\n${t.header ? t.header + '\n\n' : ''}${t.body}${t.footer ? '\n\n' + t.footer : ''}` })
//       } catch {
//         push({ from: 'bot', kind: 'note', text: '⚠️ Could not load the linked template for preview.' })
//       }
//       return
//     }

//     if (Array.isArray(node.multi_messages) && node.multi_messages.length > 0) {
//       for (const m of node.multi_messages) {
//         if (m.type === 'text') push({ from: 'bot', text: m.content })
//         else push({ from: 'bot', text: `[${m.type}]${m.caption ? ' ' + m.caption : ''}` })
//       }
//     } else if (node.message) {
//       push({ from: 'bot', text: node.message })
//     }

//     const kids = childrenOf(nodes.length ? nodes : nodeList, node.id)
//     if (kids.length > 0) {
//       push({ from: 'bot', kind: 'options', text: JSON.stringify(kids.map((k: any) => ({ id: k.id, title: k.title }))) })
//     }
//   }

//   const handleOptionClick = (childId: number) => {
//     const node = nodes.find(n => n.id === childId)
//     if (!node) return
//     push({ from: 'you', text: node.title })
//     enterNode(nodes, node)
//   }

//   const handleSurveySubmit = () => {
//     if (!surveyState || !surveyAnswer.trim()) return
//     push({ from: 'you', text: surveyAnswer })
//     const nextIndex = surveyState.index + 1
//     const fields = surveyState.form.fields || []

//     if (nextIndex >= fields.length) {
//       push({ from: 'bot', text: 'Thanks! Your responses have been recorded. ✅' })
//       setSurveyState(null)
//       const node = nodes.find(n => n.id === surveyState.nodeId)
//       const kids = node ? childrenOf(nodes, node.id) : []
//       if (kids.length > 0) push({ from: 'bot', kind: 'options', text: JSON.stringify(kids.map((k: any) => ({ id: k.id, title: k.title }))) })
//     } else {
//       push({ from: 'bot', text: fields[nextIndex].question_text })
//       setSurveyState({ ...surveyState, index: nextIndex })
//     }
//     setSurveyAnswer('')
//   }

//   const handleRestart = () => { setBubbles([]); startAt(nodes, null) }

//   return (
//     <div className="flex flex-col h-[70vh]">
//       <div className="flex items-center justify-between px-1 pb-2">
//         <p className="text-xs text-gray-400">Simulated locally — no real WhatsApp messages are sent and no data is saved.</p>
//         <Button variant="secondary" onClick={handleRestart}>🔄 Restart</Button>
//       </div>

//       <div ref={scrollRef} className="flex-1 overflow-y-auto bg-[#e5ddd5] rounded-xl p-4 space-y-2">
//         {loading ? (
//           <div className="text-center text-sm text-gray-400 py-8">Loading flow...</div>
//         ) : bubbles.map(b => {
//           if (b.kind === 'options') {
//             const opts = JSON.parse(b.text || '[]') as { id: number; title: string }[]
//             return (
//               <div key={b.id} className="flex justify-start">
//                 <div className="max-w-[80%] space-y-1.5">
//                   {opts.map(o => (
//                     <button key={o.id} onClick={() => handleOptionClick(o.id)}
//                       className="block w-full text-left bg-white rounded-xl px-3 py-2 text-sm text-[#00a5f4] font-medium shadow-sm hover:bg-blue-50">
//                       {o.title}
//                     </button>
//                   ))}
//                 </div>
//               </div>
//             )
//           }
//           if (b.kind === 'note') {
//             return (
//               <div key={b.id} className="text-center text-xs text-amber-600 bg-amber-50 border border-amber-200 rounded-lg px-3 py-1.5 mx-auto max-w-[90%]">
//                 {b.text}
//               </div>
//             )
//           }
//           return (
//             <div key={b.id} className={`flex ${b.from === 'you' ? 'justify-end' : 'justify-start'}`}>
//               <div className={`max-w-[75%] rounded-xl px-3 py-2 text-sm shadow-sm whitespace-pre-wrap ${b.from === 'you' ? 'bg-green-100' : 'bg-white'}`}>
//                 {b.text}
//               </div>
//             </div>
//           )
//         })}
//       </div>

//       {surveyState ? (
//         <div className="flex gap-2 pt-2">
//           <input
//             className="flex-1 border border-gray-200 rounded-lg px-3 py-2 text-sm"
//             placeholder={surveyState.form.fields[surveyState.index]?.type === 'number' ? 'Type a number...' : 'Type your answer...'}
//             value={surveyAnswer}
//             onChange={e => setSurveyAnswer(e.target.value)}
//             onKeyDown={e => e.key === 'Enter' && handleSurveySubmit()}
//           />
//           <Button onClick={handleSurveySubmit}>Send</Button>
//         </div>
//       ) : (
//         <p className="text-xs text-gray-400 text-center pt-2">
//           {currentNode?.is_dynamic ? 'Dynamic node reached — preview ends here.' : childrenOf(nodes, currentNode?.id ?? null).length === 0 && bubbles.length > 0 ? 'End of this branch. Restart to try another path.' : 'Tap an option above to continue.'}
//         </p>
//       )}
//     </div>
//   )
// }

// export default function FlowBuildersPage() {
//   const [builders,  setBuilders]  = useState<any[]>([])
//   const [loading,   setLoading]   = useState(true)
//   const [showCreate,setShowCreate]= useState(false)
//   const [editB,     setEditB]     = useState<any>(null)
//   const [delB,      setDelB]      = useState<any>(null)
//   const [activating,setActivating]= useState<number|null>(null)
//   const [saving,    setSaving]    = useState(false)
//   const [form,      setForm]      = useState(DEFAULT_FORM)
//   const [kwInput,   setKwInput]   = useState('')
//   const [previewBuilder, setPreviewBuilder] = useState<any>(null)
//   const set = (k:string,v:any) => setForm(f=>({...f,[k]:v}))

//   const load = useCallback(() => {
//     setLoading(true)
//     flowBuilderApi.list()
//       .then(r => setBuilders(r.data.builders || []))
//       .finally(() => setLoading(false))
//   }, [])

//   useEffect(() => { load() }, [load])

//   const openCreate = () => { setEditB(null); setForm(DEFAULT_FORM); setKwInput(''); setShowCreate(true) }
//   const openEdit   = (b:any) => {
//     setEditB(b)
//     setForm({
//       name: b.name, description: b.description||'',
//       trigger_type: b.trigger_type||'default',
//       trigger_keywords: b.trigger_keywords||[],
//       active_from: b.active_from?.slice(0,16)||'',
//       active_until: b.active_until?.slice(0,16)||'',
//     })
//     setKwInput('')
//     setShowCreate(true)
//   }

//   const addKeyword = () => {
//     const kw = kwInput.trim().toLowerCase()
//     if (!kw) return
//     if (form.trigger_keywords.includes(kw)) { toast.error('Keyword already added'); return }
//     set('trigger_keywords', [...form.trigger_keywords, kw])
//     setKwInput('')
//   }

//   const removeKeyword = (kw:string) =>
//     set('trigger_keywords', form.trigger_keywords.filter((k:string) => k !== kw))

//   const handleSave = async () => {
//     if (!form.name.trim()) { toast.error('Name required'); return }
//     if (form.trigger_type === 'keyword' && form.trigger_keywords.length === 0) {
//       toast.error('Add at least one trigger keyword'); return
//     }
//     if (form.trigger_type === 'season' && (!form.active_from || !form.active_until)) {
//       toast.error('Set active from and until dates for season flow'); return
//     }
//     setSaving(true)
//     try {
//       if (editB) { await flowBuilderApi.update(editB.id, form); toast.success('Flow builder updated.') }
//       else       { await flowBuilderApi.create(form);           toast.success('Flow builder created.') }
//       setShowCreate(false); load()
//     } catch(e) { toast.error(getError(e)) }
//     finally    { setSaving(false) }
//   }

//   const handleActivate = async (id:number) => {
//     setActivating(id)
//     try {
//       await flowBuilderApi.activate(id)
//       toast.success('Flow builder activated. This is now the active flow.')
//       load()
//     } catch(e) { toast.error(getError(e)) }
//     finally    { setActivating(null) }
//   }

//    const handleDeactivate = async (id:number) => {
//     setActivating(id)
//     try {
//       await flowBuilderApi.deactivate(id)
//       toast.success('Flow builder deactivated.')
//       load()
//     } catch(e) { toast.error(getError(e)) }
//     finally    { setActivating(null) }
//   }

//   const handleDelete = async () => {
//     try {
//       await flowBuilderApi.delete(delB.id)
//       toast.success('Flow builder deleted.')
//       setDelB(null); load()
//     } catch(e) { toast.error(getError(e)) }
//   }

//   const activeBuilder = builders.find(b => b.is_active)

//   return (
//     <div className="space-y-5">
//       <div className="flex items-center justify-between">
//         <div>
//           <h1 className="page-title">Flow Builders</h1>
//           <p className="page-sub">{builders.length} builders — only 1 active at a time</p>
//         </div>
//         <Button onClick={openCreate}>+ New flow builder</Button>
//       </div>

//       {/* How it works */}
//       <div className="bg-brand-50 border border-brand-200 rounded-xl p-4 text-sm text-brand-700 space-y-1">
//         <p className="font-semibold">How flow priority works:</p>
//         <div className="grid grid-cols-3 gap-3 mt-2 text-xs">
//           {[
//             ['🔑 Keyword flow','Customer sends matching keyword → triggers that flow immediately'],
//             ['📅 Season flow','Active date range matches today → uses season flow over default'],
//             ['🌿 Default flow','No other flow matched → uses the default active flow'],
//           ].map(([t,d]) => (
//             <div key={t} className="bg-white rounded-lg p-3 border border-brand-100">
//               <p className="font-semibold mb-1">{t}</p>
//               <p className="text-brand-600">{d}</p>
//             </div>
//           ))}
//         </div>
//       </div>

//       {loading ? (
//         <div className="card p-8 text-center text-gray-400">Loading...</div>
//       ) : builders.length === 0 ? (
//         <EmptyState icon="🌿" title="No flow builders" desc="Create your first WhatsApp chatbot flow"
//           action={<Button onClick={openCreate}>Create flow builder</Button>} />
//       ) : (
//         <div className="space-y-3">
//           {builders.map(b => (
//             <div key={b.id} className={`card p-5 border-2 ${b.is_active ? 'border-green-300' : 'border-transparent'}`}>
//               <div className="flex items-start justify-between gap-4">
//                 <div className="flex items-start gap-3 flex-1">
//                   <div className={`w-10 h-10 rounded-xl flex items-center justify-center text-xl flex-shrink-0 ${
//                     b.is_active ? 'bg-green-100' : 'bg-gray-100'
//                   }`}>
//                     {TRIGGER_TYPES.find(t => t.value === b.trigger_type)?.icon || '🌿'}
//                   </div>
//                   <div className="flex-1 min-w-0">
//                     <div className="flex items-center gap-2 flex-wrap">
//                       <h3 className="font-bold text-gray-900">{b.name}</h3>
//                       {b.is_active && <Badge variant="green">● Active</Badge>}
//                       <Badge variant="blue">{b.trigger_type}</Badge>
//                     </div>
//                     {b.description && <p className="text-xs text-gray-400 mt-0.5">{b.description}</p>}

//                     {b.trigger_type === 'keyword' && (b.trigger_keywords||[]).length > 0 && (
//                       <div className="flex gap-1.5 flex-wrap mt-2">
//                         {b.trigger_keywords.map((kw:string) => (
//                           <span key={kw} className="bg-blue-50 text-blue-600 text-xs px-2 py-0.5 rounded-full border border-blue-200 font-mono">
//                             {kw}
//                           </span>
//                         ))}
//                       </div>
//                     )}

//                     {b.trigger_type === 'season' && (
//                       <p className="text-xs text-gray-500 mt-1">
//                         📅 {b.active_from?.slice(0,16)?.replace('T',' ')} → {b.active_until?.slice(0,16)?.replace('T',' ')}
//                       </p>
//                     )}

//                     <div className="flex gap-4 mt-2 text-xs text-gray-400">
//                       <span>🔥 {b.total_sessions||0} sessions</span>
//                       <span>🎯 {b.total_leads||0} leads</span>
//                       <span>🌿 {b.nodes_count||0} nodes</span>
//                       <span>Created {b.created_at?.slice(0,10)}</span>
//                     </div>
//                   </div>
//                 </div>

//                 <div className="flex gap-2 flex-wrap flex-shrink-0">
//                   {!b.is_active && (
//                     <Button
//                       variant="secondary"
//                       onClick={() => handleActivate(b.id)}
//                       loading={activating === b.id}
//                       className="text-xs"
//                     >
//                       ▶ Activate
//                     </Button>
//                   )}
//                   {b.is_active && (
//                     <Button
//                       variant="secondary"
//                       onClick={() => handleDeactivate(b.id)}
//                       loading={activating === b.id}
//                       className="text-xs"
//                     >
//                       ⏸ Deactivate
//                     </Button>
//                   )}
//                   <button onClick={() => setPreviewBuilder(b)} className="btn btn-outline text-xs">👁️ Live preview</button>
//                   <a href={`/flow?builder=${b.id}`} className="btn btn-outline text-xs">Edit nodes</a>
//                   <button onClick={() => openEdit(b)} className="text-xs text-blue-600 hover:underline px-1">Edit</button>
//                   {!b.is_active && (
//                     <button onClick={() => setDelB(b)} className="text-xs text-red-500 hover:underline px-1">Delete</button>
//                   )}
//                 </div>
//               </div>
//             </div>
//           ))}
//         </div>
//       )}

//       {/* Create / Edit Modal */}
//       <Modal
//         open={showCreate}
//         onClose={() => setShowCreate(false)}
//         title={editB ? `Edit — ${editB.name}` : 'New flow builder'}
//         size="lg"
//         footer={
//           <>
//             <Button variant="secondary" onClick={() => setShowCreate(false)}>Cancel</Button>
//             <Button onClick={handleSave} loading={saving}>
//               {editB ? 'Save changes' : 'Create flow builder'}
//             </Button>
//           </>
//         }
//       >
//         <div className="space-y-4">
//           <div className="grid grid-cols-2 gap-4">
//             <Input
//               label="Flow builder name *"
//               placeholder="Onam Special 2024"
//               value={form.name}
//               onChange={e => set('name', e.target.value)}
//               className="col-span-2"
//             />
//             <Input
//               label="Description"
//               placeholder="Seasonal flow for Onam offers"
//               value={form.description}
//               onChange={e => set('description', e.target.value)}
//               className="col-span-2"
//             />
//           </div>

//           <div>
//             <label className="label">Trigger type *</label>
//             <div className="grid grid-cols-3 gap-2">
//               {TRIGGER_TYPES.map(t => (
//                 <button
//                   key={t.value}
//                   type="button"
//                   onClick={() => set('trigger_type', t.value)}
//                   className={`p-3 rounded-xl border text-left transition-all ${
//                     form.trigger_type === t.value
//                       ? 'border-brand-500 bg-brand-50'
//                       : 'border-gray-200 hover:border-gray-300'
//                   }`}
//                 >
//                   <div className="text-xl mb-1">{t.icon}</div>
//                   <div className="text-sm font-semibold">{t.label}</div>
//                   <div className="text-xs text-gray-400 mt-0.5">{t.desc}</div>
//                 </button>
//               ))}
//             </div>
//           </div>

//           {form.trigger_type === 'keyword' && (
//             <div>
//               <label className="label">Trigger keywords *</label>
//               <p className="text-xs text-gray-400 mb-2">Customer sending any of these words will trigger this flow</p>
//               <div className="flex gap-2">
//                 <Input
//                   placeholder="e.g. onam, offer, promo"
//                   value={kwInput}
//                   onChange={e => setKwInput(e.target.value)}
//                   onKeyDown={e => e.key === 'Enter' && addKeyword()}
//                 />
//                 <Button variant="secondary" onClick={addKeyword}>Add</Button>
//               </div>
//               {form.trigger_keywords.length > 0 && (
//                 <div className="flex gap-2 flex-wrap mt-2">
//                   {form.trigger_keywords.map((kw:string) => (
//                     <span key={kw} className="inline-flex items-center gap-1 bg-blue-50 text-blue-700 text-xs px-2.5 py-1 rounded-full border border-blue-200 font-mono">
//                       {kw}
//                       <button onClick={() => removeKeyword(kw)} className="hover:text-blue-900 ml-0.5">×</button>
//                     </span>
//                   ))}
//                 </div>
//               )}
//             </div>
//           )}

//           {form.trigger_type === 'season' && (
//             <div className="grid grid-cols-2 gap-4">
//               <div>
//                 <label className="label">Active from *</label>
//                 <input
//                   type="datetime-local"
//                   className="form-control"
//                   value={form.active_from}
//                   onChange={e => set('active_from', e.target.value)}
//                 />
//               </div>
//               <div>
//                 <label className="label">Active until *</label>
//                 <input
//                   type="datetime-local"
//                   className="form-control"
//                   value={form.active_until}
//                   onChange={e => set('active_until', e.target.value)}
//                 />
//               </div>
//               <div className="col-span-2 bg-amber-50 border border-amber-200 rounded-lg p-3 text-xs text-amber-700">
//                 ⏰ Outside this date range, the default active flow will be used instead.
//               </div>
//             </div>
//           )}

//           {form.trigger_type === 'default' && (
//             <div className="bg-brand-50 border border-brand-200 rounded-lg p-3 text-xs text-brand-700">
//               🌿 This flow will be used as the fallback when no keyword or season flow matches. Only one default flow can be active at a time.
//             </div>
//           )}
//         </div>
//       </Modal>

//       {/* Live preview modal */}
//       <Modal
//         open={!!previewBuilder}
//         onClose={() => setPreviewBuilder(null)}
//         title={`Live preview — ${previewBuilder?.name}`}
//         size="lg"
//       >
//         {previewBuilder && <FlowLivePreview builderId={previewBuilder.id} onClose={() => setPreviewBuilder(null)} />}
//       </Modal>

//       <ConfirmModal
//         open={!!delB}
//         title="Delete flow builder?"
//         message={`Delete "${delB?.name}"? All ${delB?.nodes_count || 0} nodes in this builder will also be deleted. This cannot be undone.`}
//         onConfirm={handleDelete}
//         onCancel={() => setDelB(null)}
//         confirmLabel="Delete builder"
//         confirmVariant="danger"
//       />
//     </div>
//   )
// }


// *************************************************************************************************************÷
// import { useEffect, useState, useCallback } from 'react'
// import { flowBuilderApi } from '@/api'
// import { Button, Input, Modal, ConfirmModal, Badge, EmptyState } from '@/components/ui'
// import { fmt, getError } from '@/utils'
// import toast from 'react-hot-toast'

// const TRIGGER_TYPES = [
//   { value:'default', label:'Default',  desc:'Active as fallback when no other flow matches', icon:'🌿' },
//   { value:'keyword', label:'Keyword',  desc:'Triggered when customer sends a specific word', icon:'🔑' },
//   { value:'season',  label:'Season',   desc:'Active only between specific start and end dates', icon:'📅' },
// ]

// const DEFAULT_FORM = {
//   name:'', description:'', trigger_type:'default',
//   trigger_keywords:[] as string[], active_from:'', active_until:'',
// }

// export default function FlowBuildersPage() {
//   const [builders,  setBuilders]  = useState<any[]>([])
//   const [loading,   setLoading]   = useState(true)
//   const [showCreate,setShowCreate]= useState(false)
//   const [editB,     setEditB]     = useState<any>(null)
//   const [delB,      setDelB]      = useState<any>(null)
//   const [activating,setActivating]= useState<number|null>(null)
//   const [saving,    setSaving]    = useState(false)
//   const [form,      setForm]      = useState(DEFAULT_FORM)
//   const [kwInput,   setKwInput]   = useState('')
//   const set = (k:string,v:any) => setForm(f=>({...f,[k]:v}))

//   const load = useCallback(() => {
//     setLoading(true)
//     flowBuilderApi.list()
//       .then(r => setBuilders(r.data.builders || []))
//       .finally(() => setLoading(false))
//   }, [])

//   useEffect(() => { load() }, [load])

//   const openCreate = () => { setEditB(null); setForm(DEFAULT_FORM); setKwInput(''); setShowCreate(true) }
//   const openEdit   = (b:any) => {
//     setEditB(b)
//     setForm({
//       name: b.name, description: b.description||'',
//       trigger_type: b.trigger_type||'default',
//       trigger_keywords: b.trigger_keywords||[],
//       active_from: b.active_from?.slice(0,16)||'',
//       active_until: b.active_until?.slice(0,16)||'',
//     })
//     setKwInput('')
//     setShowCreate(true)
//   }

//   const addKeyword = () => {
//     const kw = kwInput.trim().toLowerCase()
//     if (!kw) return
//     if (form.trigger_keywords.includes(kw)) { toast.error('Keyword already added'); return }
//     set('trigger_keywords', [...form.trigger_keywords, kw])
//     setKwInput('')
//   }

//   const removeKeyword = (kw:string) =>
//     set('trigger_keywords', form.trigger_keywords.filter((k:string) => k !== kw))

//   const handleSave = async () => {
//     if (!form.name.trim()) { toast.error('Name required'); return }
//     if (form.trigger_type === 'keyword' && form.trigger_keywords.length === 0) {
//       toast.error('Add at least one trigger keyword'); return
//     }
//     if (form.trigger_type === 'season' && (!form.active_from || !form.active_until)) {
//       toast.error('Set active from and until dates for season flow'); return
//     }
//     setSaving(true)
//     try {
//       if (editB) { await flowBuilderApi.update(editB.id, form); toast.success('Flow builder updated.') }
//       else       { await flowBuilderApi.create(form);           toast.success('Flow builder created.') }
//       setShowCreate(false); load()
//     } catch(e) { toast.error(getError(e)) }
//     finally    { setSaving(false) }
//   }

//   const handleActivate = async (id:number) => {
//     setActivating(id)
//     try {
//       await flowBuilderApi.activate(id)
//       toast.success('Flow builder activated. This is now the active flow.')
//       load()
//     } catch(e) { toast.error(getError(e)) }
//     finally    { setActivating(null) }
//   }

//    const handleDeactivate = async (id:number) => {
//     setActivating(id)
//     try {
//       await flowBuilderApi.deactivate(id)
//       toast.success('Flow builder deactivated.')
//       load()
//     } catch(e) { toast.error(getError(e)) }
//     finally    { setActivating(null) }
//   }

//   const handleDelete = async () => {
//     try {
//       await flowBuilderApi.delete(delB.id)
//       toast.success('Flow builder deleted.')
//       setDelB(null); load()
//     } catch(e) { toast.error(getError(e)) }
//   }

//   const activeBuilder = builders.find(b => b.is_active)

//   return (
//     <div className="space-y-5">
//       <div className="flex items-center justify-between">
//         <div>
//           <h1 className="page-title">Flow Builders</h1>
//           <p className="page-sub">{builders.length} builders — only 1 active at a time</p>
//         </div>
//         <Button onClick={openCreate}>+ New flow builder</Button>
//       </div>

//       {/* How it works */}
//       <div className="bg-brand-50 border border-brand-200 rounded-xl p-4 text-sm text-brand-700 space-y-1">
//         <p className="font-semibold">How flow priority works:</p>
//         <div className="grid grid-cols-3 gap-3 mt-2 text-xs">
//           {[
//             ['🔑 Keyword flow','Customer sends matching keyword → triggers that flow immediately'],
//             ['📅 Season flow','Active date range matches today → uses season flow over default'],
//             ['🌿 Default flow','No other flow matched → uses the default active flow'],
//           ].map(([t,d]) => (
//             <div key={t} className="bg-white rounded-lg p-3 border border-brand-100">
//               <p className="font-semibold mb-1">{t}</p>
//               <p className="text-brand-600">{d}</p>
//             </div>
//           ))}
//         </div>
//       </div>

//       {/* Currently active */}
//       {/* {activeBuilder && (
//         <div className="bg-green-50 border border-green-300 rounded-xl px-4 py-3 flex items-center justify-between">
//           <div className="flex items-center gap-3">
//             <div className="w-2.5 h-2.5 rounded-full bg-green-500 animate-pulse" />
//             <div>
//               <span className="font-semibold text-green-800">Active: {activeBuilder.name}</span>
//               <span className="text-xs text-green-600 ml-2">({activeBuilder.trigger_type})</span>
//             </div>
//           </div>
//           <a href="/flow" className="text-xs text-green-700 hover:underline font-medium">Edit nodes →</a>
//         </div>
//       )} */}

//       {loading ? (
//         <div className="card p-8 text-center text-gray-400">Loading...</div>
//       ) : builders.length === 0 ? (
//         <EmptyState icon="🌿" title="No flow builders" desc="Create your first WhatsApp chatbot flow"
//           action={<Button onClick={openCreate}>Create flow builder</Button>} />
//       ) : (
//         <div className="space-y-3">
//           {builders.map(b => (
//             <div key={b.id} className={`card p-5 border-2 ${b.is_active ? 'border-green-300' : 'border-transparent'}`}>
//               <div className="flex items-start justify-between gap-4">
//                 <div className="flex items-start gap-3 flex-1">
//                   <div className={`w-10 h-10 rounded-xl flex items-center justify-center text-xl flex-shrink-0 ${
//                     b.is_active ? 'bg-green-100' : 'bg-gray-100'
//                   }`}>
//                     {TRIGGER_TYPES.find(t => t.value === b.trigger_type)?.icon || '🌿'}
//                   </div>
//                   <div className="flex-1 min-w-0">
//                     <div className="flex items-center gap-2 flex-wrap">
//                       <h3 className="font-bold text-gray-900">{b.name}</h3>
//                       {b.is_active && <Badge variant="green">● Active</Badge>}
//                       <Badge variant="blue">{b.trigger_type}</Badge>
//                     </div>
//                     {b.description && <p className="text-xs text-gray-400 mt-0.5">{b.description}</p>}

//                     {/* Keywords */}
                    
//                     {b.trigger_type === 'keyword' && (b.trigger_keywords||[]).length > 0 && (
//                       <div className="flex gap-1.5 flex-wrap mt-2">
//                         {b.trigger_keywords.map((kw:string) => (
//                           <span key={kw} className="bg-blue-50 text-blue-600 text-xs px-2 py-0.5 rounded-full border border-blue-200 font-mono">
//                             {kw}
//                           </span>
//                         ))}
//                       </div>
//                     )}

//                     {/* Season dates */}
//                     {b.trigger_type === 'season' && (
//                       <p className="text-xs text-gray-500 mt-1">
//                         📅 {b.active_from?.slice(0,16)?.replace('T',' ')} → {b.active_until?.slice(0,16)?.replace('T',' ')}
//                       </p>
//                     )}

//                     {/* Stats */}
//                     <div className="flex gap-4 mt-2 text-xs text-gray-400">
//                       <span>🔥 {b.total_sessions||0} sessions</span>
//                       <span>🎯 {b.total_leads||0} leads</span>
//                       <span>🌿 {b.nodes_count||0} nodes</span>
//                       <span>Created {b.created_at?.slice(0,10)}</span>
//                     </div>
//                   </div>
//                 </div>

//                 {/* Actions */}
//                 <div className="flex gap-2 flex-wrap flex-shrink-0">
//                   {!b.is_active && (
//                     <Button
//                       variant="secondary"
//                       onClick={() => handleActivate(b.id)}
//                       loading={activating === b.id}
//                       className="text-xs"
//                     >
//                       ▶ Activate
//                     </Button>
//                   )}
//                   {b.is_active && (
//                     <Button
//                       variant="secondary"
//                       onClick={() => handleDeactivate(b.id)}
//                       loading={activating === b.id}
//                       className="text-xs"
//                     >
//                       ⏸ Deactivate
//                     </Button>
//                   )}
//                   <a href={`/flow?builder=${b.id}`} className="btn btn-outline text-xs">Edit nodes</a>
//                   <button onClick={() => openEdit(b)} className="text-xs text-blue-600 hover:underline px-1">Edit</button>
//                   {!b.is_active && (
//                     <button onClick={() => setDelB(b)} className="text-xs text-red-500 hover:underline px-1">Delete</button>
//                   )}
//                 </div>
//               </div>
//             </div>
//           ))}
//         </div>
//       )}

//       {/* Create / Edit Modal */}
//       <Modal
//         open={showCreate}
//         onClose={() => setShowCreate(false)}
//         title={editB ? `Edit — ${editB.name}` : 'New flow builder'}
//         size="lg"
//         footer={
//           <>
//             <Button variant="secondary" onClick={() => setShowCreate(false)}>Cancel</Button>
//             <Button onClick={handleSave} loading={saving}>
//               {editB ? 'Save changes' : 'Create flow builder'}
//             </Button>
//           </>
//         }
//       >
//         <div className="space-y-4">
//           <div className="grid grid-cols-2 gap-4">
//             <Input
//               label="Flow builder name *"
//               placeholder="Onam Special 2024"
//               value={form.name}
//               onChange={e => set('name', e.target.value)}
//               className="col-span-2"
//             />
//             <Input
//               label="Description"
//               placeholder="Seasonal flow for Onam offers"
//               value={form.description}
//               onChange={e => set('description', e.target.value)}
//               className="col-span-2"
//             />
//           </div>

//           {/* Trigger type */}
//           <div>
//             <label className="label">Trigger type *</label>
//             <div className="grid grid-cols-3 gap-2">
//               {TRIGGER_TYPES.map(t => (
//                 <button
//                   key={t.value}
//                   type="button"
//                   onClick={() => set('trigger_type', t.value)}
//                   className={`p-3 rounded-xl border text-left transition-all ${
//                     form.trigger_type === t.value
//                       ? 'border-brand-500 bg-brand-50'
//                       : 'border-gray-200 hover:border-gray-300'
//                   }`}
//                 >
//                   <div className="text-xl mb-1">{t.icon}</div>
//                   <div className="text-sm font-semibold">{t.label}</div>
//                   <div className="text-xs text-gray-400 mt-0.5">{t.desc}</div>
//                 </button>
//               ))}
//             </div>
//           </div>

//           {/* Keywords — shown for keyword type */}
//           {form.trigger_type === 'keyword' && (
//             <div>
//               <label className="label">Trigger keywords *</label>
//               <p className="text-xs text-gray-400 mb-2">Customer sending any of these words will trigger this flow</p>
//               <div className="flex gap-2">
//                 <Input
//                   placeholder="e.g. onam, offer, promo"
//                   value={kwInput}
//                   onChange={e => setKwInput(e.target.value)}
//                   onKeyDown={e => e.key === 'Enter' && addKeyword()}
//                 />
//                 <Button variant="secondary" onClick={addKeyword}>Add</Button>
//               </div>
//               {form.trigger_keywords.length > 0 && (
//                 <div className="flex gap-2 flex-wrap mt-2">
//                   {form.trigger_keywords.map((kw:string) => (
//                     <span key={kw} className="inline-flex items-center gap-1 bg-blue-50 text-blue-700 text-xs px-2.5 py-1 rounded-full border border-blue-200 font-mono">
//                       {kw}
//                       <button onClick={() => removeKeyword(kw)} className="hover:text-blue-900 ml-0.5">×</button>
//                     </span>
//                   ))}
//                 </div>
//               )}
//             </div>
//           )}

//           {/* Season dates — shown for season type */}
//           {form.trigger_type === 'season' && (
//             <div className="grid grid-cols-2 gap-4">
//               <div>
//                 <label className="label">Active from *</label>
//                 <input
//                   type="datetime-local"
//                   className="form-control"
//                   value={form.active_from}
//                   onChange={e => set('active_from', e.target.value)}
//                 />
//               </div>
//               <div>
//                 <label className="label">Active until *</label>
//                 <input
//                   type="datetime-local"
//                   className="form-control"
//                   value={form.active_until}
//                   onChange={e => set('active_until', e.target.value)}
//                 />
//               </div>
//               <div className="col-span-2 bg-amber-50 border border-amber-200 rounded-lg p-3 text-xs text-amber-700">
//                 ⏰ Outside this date range, the default active flow will be used instead.
//               </div>
//             </div>
//           )}

//           {/* Info */}
//           {form.trigger_type === 'default' && (
//             <div className="bg-brand-50 border border-brand-200 rounded-lg p-3 text-xs text-brand-700">
//               🌿 This flow will be used as the fallback when no keyword or season flow matches. Only one default flow can be active at a time.
//             </div>
//           )}
//         </div>
//       </Modal>

//       <ConfirmModal
//         open={!!delB}
//         title="Delete flow builder?"
//         message={`Delete "${delB?.name}"? All ${delB?.nodes_count || 0} nodes in this builder will also be deleted. This cannot be undone.`}
//         onConfirm={handleDelete}
//         onCancel={() => setDelB(null)}
//         confirmLabel="Delete builder"
//         confirmVariant="danger"
//       />
//     </div>
//   )
// }