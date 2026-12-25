// src/pages/baileys-buttons/SurveysPage.tsx — survey forms asked in chat, one question per message, from the Baileys button number
import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { baileysButtonsApi, type BbQuestion, type BbSurvey } from '@/api'
import { Link } from 'react-router-dom'
import { Badge, Button, ConfirmModal, EmptyState, Input, Modal, Select, TableSkeleton, Textarea } from '@/components/ui'
import { getError } from '@/utils'
import NumberSelector from './NumberSelector'
import SurveyResponsesModal from './SurveyResponsesModal'
import { useBbNumber } from './useBbNumber'

const slug = (s: string) => s.toLowerCase().replace(/[^a-z0-9]+/g, '_').replace(/^_|_$/g, '').slice(0, 40)
const blankQuestion = (): BbQuestion & { _opts: string } => ({ key: '', text: '', type: 'text', required: true, options: [], _opts: '' })
type EditQuestion = BbQuestion & { _opts: string }
type Draft = { id?: number; name: string; kw: string; thank_you: string; questions: EditQuestion[] }

export default function SurveysPage() {
  const { numbers, current, setCurrentId, loading: loadingNumbers } = useBbNumber()
  const numberId = current?.id
  const [rows, setRows] = useState<BbSurvey[]>([])
  const [loading, setLoading] = useState(true)
  const [draft, setDraft] = useState<Draft | null>(null)
  const [busy, setBusy] = useState(false)
  const [del, setDel] = useState<BbSurvey | null>(null)
  const [responses, setResponses] = useState<BbSurvey | null>(null)

  const load = useCallback(() => {
    if (!numberId) { setRows([]); setLoading(false); return Promise.resolve() }
    setLoading(true)
    return baileysButtonsApi.surveys.list({ number_id: numberId }).then(r => setRows(r.data.surveys)).catch(e => toast.error(getError(e))).finally(() => setLoading(false))
  }, [numberId])
  useEffect(() => { void load() }, [load])

  const openNew = () => setDraft({ name: '', kw: '', thank_you: 'Thank you!', questions: [blankQuestion()] })
  const openEdit = async (s: BbSurvey) => {
    try {
      const full = (await baileysButtonsApi.surveys.get(s.id)).data.survey
      setDraft({ id: s.id, name: full.name, kw: (full.trigger_keywords ?? []).join(', '), thank_you: full.thank_you ?? '',
        questions: (full.questions ?? []).map(q => ({ ...q, _opts: (q.options ?? []).join(', ') })) })
    } catch (e) { toast.error(getError(e)) }
  }

  const setQ = (i: number, patch: Partial<EditQuestion>) => setDraft(d => d && ({ ...d, questions: d.questions.map((q, n) => n === i ? { ...q, ...patch } : q) }))

  const save = async () => {
    if (!draft || !numberId || !draft.name.trim()) { toast.error('Give the survey a name'); return }
    const used = new Set<string>()
    const questions: BbQuestion[] = draft.questions.map((q, i) => {
      let key = q.key || slug(q.text) || `q${i + 1}`
      while (used.has(key)) key += '_'
      used.add(key)
      return { key, text: q.text, type: q.type, required: q.required ?? true, options: q.type === 'choice' ? q._opts.split(',').map(o => o.trim()).filter(Boolean) : undefined }
    })
    if (questions.some(q => !q.text.trim())) { toast.error('Every question needs text'); return }
    setBusy(true)
    try {
      const body = { number_id: numberId, name: draft.name.trim(), trigger_keywords: draft.kw.split(',').map(k => k.trim()).filter(Boolean), thank_you: draft.thank_you, questions }
      if (draft.id) { const { number_id: _n, ...rest } = body; await baileysButtonsApi.surveys.update(draft.id, rest) } else await baileysButtonsApi.surveys.create(body)
      toast.success('Saved.'); setDraft(null); void load()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  const toggle = async (s: BbSurvey) => {
    try { await (s.status === 'active' ? baileysButtonsApi.surveys.deactivate(s.id) : baileysButtonsApi.surveys.activate(s.id)); void load() }
    catch (e) { toast.error(getError(e)) }
  }
  const remove = async () => {
    if (!del) return
    try { await baileysButtonsApi.surveys.remove(del.id); toast.success('Deleted.'); setDel(null); void load() } catch (e) { toast.error(getError(e)) }
  }

  if (!loadingNumbers && numbers.length === 0) {
    return <div className="card"><EmptyState icon="📱" title="Link a number first" desc="Surveys are asked from a connected WhatsApp number." action={<Link to="/wa-chat/flow-button/number"><Button>Go to Button Number</Button></Link>} /></div>
  }

  return (
    <div className="space-y-5">
      <div className="flex items-start justify-between gap-4 flex-wrap">
        <div>
          <h1 className="page-title">Survey Forms — Button Number</h1>
          <p className="page-sub">Asked in the chat one question at a time, from your connected WhatsApp number. Separate from the WA Cloud survey forms.</p>
        </div>
        <div className="flex items-end gap-2">
          <NumberSelector numbers={numbers} value={current?.id ?? null} onChange={setCurrentId} />
          <Button disabled={!numberId} onClick={openNew}>+ New survey</Button>
        </div>
      </div>

      <div className="card"><div className="table-wrapper">
        {loading ? <TableSkeleton rows={4} cols={5} /> : rows.length === 0 ? (
          <EmptyState icon="📝" title="No surveys yet" desc="Create a survey and a keyword that starts it." action={<Button onClick={openNew}>+ New survey</Button>} />
        ) : (
          <table className="table">
            <thead><tr><th>Survey</th><th>Keywords</th><th>Questions</th><th>Responses</th><th>Status</th><th className="text-right">Actions</th></tr></thead>
            <tbody>{rows.map(s => (
              <tr key={s.id}>
                <td className="font-medium text-sm">{s.name}</td>
                <td className="text-xs text-gray-500">{s.trigger_keywords?.join(', ') || '—'}</td>
                <td className="text-sm">{s.questions_count ?? 0}</td>
                <td className="text-sm">{s.responses_count ?? 0}</td>
                <td><Badge variant={s.status === 'active' ? 'green' : 'gray'}>{s.status === 'active' ? 'Active' : 'Draft'}</Badge></td>
                <td className="text-right whitespace-nowrap space-x-2">
                  <Button size="sm" variant="secondary" onClick={() => setResponses(s)}>Responses</Button>
                  <Button size="sm" variant="secondary" onClick={() => toggle(s)}>{s.status === 'active' ? 'Deactivate' : 'Activate'}</Button>
                  <Button size="sm" variant="secondary" onClick={() => openEdit(s)}>Edit</Button>
                  <Button size="sm" variant="secondary" onClick={() => setDel(s)}>Delete</Button>
                </td>
              </tr>))}
            </tbody>
          </table>
        )}
      </div></div>

      <Modal open={!!draft} onClose={() => setDraft(null)} title={draft?.id ? 'Edit survey' : 'New survey'} size="xl"
        footer={<><Button variant="secondary" onClick={() => setDraft(null)}>Cancel</Button><Button onClick={save} loading={busy}>Save</Button></>}>
        {draft && (
          <div className="space-y-4">
            <Input label="Survey name *" value={draft.name} onChange={e => setDraft({ ...draft, name: e.target.value })} />
            <Input label="Trigger keywords" value={draft.kw} placeholder="survey, feedback" onChange={e => setDraft({ ...draft, kw: e.target.value })} />
            <Textarea label="Thank-you message" rows={2} value={draft.thank_you} onChange={e => setDraft({ ...draft, thank_you: e.target.value })} />
            <div className="space-y-3">
              <p className="label">Questions</p>
              {draft.questions.map((q, i) => (
                <div key={i} className="border border-gray-100 rounded-lg p-3 space-y-2">
                  <div className="flex gap-2 items-end">
                    <div className="flex-1"><Input label={`Question ${i + 1}`} value={q.text} onChange={e => setQ(i, { text: e.target.value })} /></div>
                    <div className="w-32"><Select label="Answer" value={q.type} onChange={e => setQ(i, { type: e.target.value as BbQuestion['type'] })}
                      options={[{ value: 'text', label: 'Text' }, { value: 'number', label: 'Number' }, { value: 'choice', label: 'Choice' }]} /></div>
                    <Button size="sm" variant="secondary" disabled={draft.questions.length === 1} onClick={() => setDraft({ ...draft, questions: draft.questions.filter((_, n) => n !== i) })}>✕</Button>
                  </div>
                  {q.type === 'choice' && <Input label="Options (comma separated, 2–10)" value={q._opts} placeholder="Basic, Pro" onChange={e => setQ(i, { _opts: e.target.value })} />}
                  <label className="flex items-center gap-2 text-xs text-gray-500"><input type="checkbox" checked={q.required ?? true} onChange={e => setQ(i, { required: e.target.checked })} /> Required (optional questions can be skipped by typing "skip")</label>
                </div>
              ))}
              <Button size="sm" variant="secondary" onClick={() => setDraft({ ...draft, questions: [...draft.questions, blankQuestion()] })}>+ Add question</Button>
            </div>
          </div>
        )}
      </Modal>

      {responses && <SurveyResponsesModal survey={responses} onClose={() => setResponses(null)} />}
      <ConfirmModal open={!!del} title="Delete survey" message={<>Delete <b>{del?.name}</b> and all its responses?</>} confirmLabel="Delete" onConfirm={remove} onCancel={() => setDel(null)} />
    </div>
  )
}
