// WA Chat → Automations → Lead Questions: the AI agent's qualification questions as one editable table —
// who each is asked to (all / new / existing customer), for which enquiry (admission, technical support …), how the answer is checked.
import { useCallback, useEffect, useState } from 'react'
import { Loader2, Plus, Trash2 } from 'lucide-react'
import { toast } from 'react-hot-toast'
import api from '@/api/client'
import { getError } from '@/utils'
import { SUGGESTED_QUESTIONS, type Question } from '@/pages/wa-agent/playbook/suggestedQuestions'

type Playbook = { id: number; agent_name: string | null; template_key: string | null; session_id: string | null; qualification_questions: Question[] | null }
const cell = 'w-full px-2 py-1.5 text-xs border border-gray-200 rounded-md focus:outline-none focus:ring-1 focus:ring-brand-300 bg-white'

export default function LeadQuestionsTab() {
  const [books, setBooks] = useState<Playbook[] | null>(null)
  const [id, setId] = useState<number | null>(null)
  const [rows, setRows] = useState<Question[]>([])
  const [saving, setSaving] = useState(false)
  const [filter, setFilter] = useState<'all' | 'new' | 'existing'>('all')

  const pick = (b: Playbook | undefined) => { setId(b?.id ?? null); setRows(b?.qualification_questions ?? []) }
  const load = useCallback(() => {
    api.get('/wa-agent/playbook').then(r => { const list: Playbook[] = r.data.playbooks ?? []; setBooks(list); pick(list.find(b => b.id === id) ?? list[0]) })
      .catch(e => { toast.error(getError(e)); setBooks([]) })
  }, [id])
  useEffect(() => { load() }, [])   // eslint-disable-line react-hooks/exhaustive-deps

  if (!books) return <div className="flex justify-center py-16"><Loader2 size={24} className="animate-spin text-gray-400" /></div>
  if (books.length === 0) return <p className="text-sm text-gray-500 py-10 text-center">No AI agent yet — create one under AI Agent → Agents &amp; Playbook, then its questions appear here.</p>

  const setRow = (i: number, p: Partial<Question>) => setRows(r => r.map((x, n) => n === i ? { ...x, ...p } : x))
  const addSet = (items: Question[]) => setRows(r => [...r, ...items.filter(n => !r.some(x => x.key === n.key && (x.intent ?? 'all') === n.intent && (x.for ?? 'all') === n.for))])
  const save = async () => {
    if (!id) return
    setSaving(true)
    try {
      await api.patch(`/wa-agent/playbook/${id}`, { qualification_questions: rows.filter(q => q.key.trim() && q.question.trim()).map(q => ({ ...q, key: q.key.trim() })) })
      toast.success('Questions saved.'); load()
    } catch (e) { toast.error(getError(e)) } finally { setSaving(false) }
  }
  const shown = rows.map((q, i) => ({ q, i })).filter(({ q }) => filter === 'all' || (q.for ?? 'all') === filter || (q.for ?? 'all') === 'all')

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center gap-2">
        {books.length > 1 && (
          <select className={`${cell} !w-auto`} value={id ?? ''} onChange={e => pick(books.find(b => b.id === Number(e.target.value)))}>
            {books.map(b => <option key={b.id} value={b.id}>{b.agent_name || b.template_key || `Agent #${b.id}`}{b.session_id ? ` · ${b.session_id}` : ' · all sessions'}</option>)}
          </select>
        )}
        <select className={`${cell} !w-auto`} value={filter} onChange={e => setFilter(e.target.value as typeof filter)}>
          <option value="all">Show all customers</option><option value="new">New customers</option><option value="existing">Existing customers</option>
        </select>
        <span className="text-[11px] text-gray-500 ml-auto">Add suggested:</span>
        {SUGGESTED_QUESTIONS.map(s => <button key={s.label} onClick={() => addSet(s.items)} className="text-[11px] px-2 py-1 rounded-full border border-indigo-200 text-indigo-700 hover:bg-indigo-50">+ {s.label}</button>)}
      </div>

      <div className="overflow-x-auto border border-gray-200 rounded-xl bg-white">
        <table className="min-w-[980px] w-full text-left">
          <thead className="bg-gray-50 text-[11px] uppercase text-gray-500">
            <tr>{['#', 'Field key', 'Question', 'Type', 'Options', 'Asked to', 'Enquiry type', 'Check answer', 'If not valid say', 'Req', ''].map(h => <th key={h} className="px-2 py-2 font-medium">{h}</th>)}</tr>
          </thead>
          <tbody className="divide-y divide-gray-100 align-top">
            {shown.map(({ q, i }, n) => (
              <tr key={i}>
                <td className="px-2 py-2 text-xs text-gray-400">{n + 1}</td>
                <td className="px-2 py-2 w-32"><input className={cell} value={q.key} placeholder="field_key" onChange={e => setRow(i, { key: e.target.value })} /></td>
                <td className="px-2 py-2 min-w-[220px]"><textarea rows={2} className={cell} value={q.question} onChange={e => setRow(i, { question: e.target.value })} /></td>
                <td className="px-2 py-2 w-24"><select className={cell} value={q.type ?? 'text'} onChange={e => setRow(i, { type: e.target.value as Question['type'] })}><option value="text">text</option><option value="choice">choice</option><option value="number">number</option></select></td>
                <td className="px-2 py-2 w-36">{q.type === 'choice' ? <input className={cell} placeholder="A, B, C" value={(q.options ?? []).join(', ')} onChange={e => setRow(i, { options: e.target.value.split(',').map(s => s.trim()).filter(Boolean) })} /> : <span className="text-xs text-gray-300">—</span>}</td>
                <td className="px-2 py-2 w-32"><select className={cell} value={q.for ?? 'all'} onChange={e => setRow(i, { for: e.target.value as Question['for'] })}><option value="all">All</option><option value="new">New</option><option value="existing">Existing</option></select></td>
                <td className="px-2 py-2 w-36"><input className={cell} placeholder="all" value={q.intent && q.intent !== 'all' ? q.intent : ''} onChange={e => setRow(i, { intent: e.target.value.toLowerCase().replace(/[^a-z0-9_]+/g, '_') || 'all' })} list="enquiry-types" /></td>
                <td className="px-2 py-2 w-28"><select className={cell} value={q.validate ?? 'none'} onChange={e => setRow(i, { validate: e.target.value as Question['validate'] })}>{['none', 'phone', 'email', 'number', 'name', 'date'].map(v => <option key={v} value={v}>{v === 'none' ? 'AI judges' : v}</option>)}</select></td>
                <td className="px-2 py-2 min-w-[160px]"><input className={cell} placeholder="e.g. Please send a 10-digit number" value={q.invalid_reply ?? ''} onChange={e => setRow(i, { invalid_reply: e.target.value })} /></td>
                <td className="px-2 py-2"><input type="checkbox" checked={q.required ?? true} onChange={e => setRow(i, { required: e.target.checked })} /></td>
                <td className="px-2 py-2"><button onClick={() => setRows(r => r.filter((_, x) => x !== i))} className="text-gray-300 hover:text-red-500"><Trash2 size={14} /></button></td>
              </tr>
            ))}
            {shown.length === 0 && <tr><td colSpan={11} className="px-3 py-8 text-center text-xs text-gray-400">No questions — the agent answers from the knowledge base only. Add one or use a suggested set.</td></tr>}
          </tbody>
        </table>
        <datalist id="enquiry-types"><option value="admission" /><option value="technical_support" /><option value="fees" /><option value="complaint" /></datalist>
      </div>

      <div className="flex items-center justify-between">
        <button onClick={() => setRows(r => [...r, { key: '', question: '', type: 'text', required: true, for: 'all', intent: 'all', validate: 'none' }])} className="inline-flex items-center gap-1 text-xs font-medium text-indigo-600 hover:text-indigo-700"><Plus size={12} /> Add question</button>
        <button onClick={save} disabled={saving} className="px-4 py-2 rounded-lg bg-brand-600 text-white text-sm font-medium hover:bg-brand-700 disabled:opacity-60">{saving ? 'Saving…' : 'Save questions'}</button>
      </div>
    </div>
  )
}
