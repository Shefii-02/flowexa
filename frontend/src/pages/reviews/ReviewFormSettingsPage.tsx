// /reviews/form — the admin's review form: questions, star scales, the message staff send, how long a link lives.
import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { reviewApi, type ReviewQuestion } from '@/api'
import { Button, Input, Spinner } from '@/components/ui'
import StarRating from '@/components/reviews/StarRating'
import { getError } from '@/utils'
import toast from 'react-hot-toast'

const TYPES: { value: ReviewQuestion['type']; label: string }[] = [
  { value: 'rating', label: '★ Star rating' }, { value: 'yes_no', label: 'Yes / No' }, { value: 'choice', label: 'Choose one' }, { value: 'text', label: 'Short answer' }, { value: 'long_text', label: 'Long answer' },
]
const CHIPS = ['{customer}', '{staff}', '{course}']
const newKey = (qs: ReviewQuestion[]) => { let i = qs.length + 1; while (qs.some((q) => q.key === `q${i}`)) i++; return `q${i}` }

export default function ReviewFormSettingsPage() {
  const [qs, setQs] = useState<ReviewQuestion[]>([])
  const [msg, setMsg] = useState('')
  const [days, setDays] = useState(14)
  const [version, setVersion] = useState(0)
  const [loading, setLoading] = useState(true)
  const [saving, setSaving] = useState(false)
  const [errors, setErrors] = useState<Record<string, string>>({})

  useEffect(() => {
    reviewApi.form().then((r) => { setQs(r.data.form.questions); setMsg(r.data.form.message_template); setDays(r.data.form.expiry_days); setVersion(r.data.form.version) })
      .catch((e) => toast.error(getError(e))).finally(() => setLoading(false))
  }, [])

  const patch = (i: number, p: Partial<ReviewQuestion>) => setQs((a) => a.map((q, j) => (j === i ? { ...q, ...p } : q)))
  const move = (i: number, d: -1 | 1) => setQs((a) => { const b = [...a]; const j = i + d; if (j < 0 || j >= b.length) return a; [b[i], b[j]] = [b[j], b[i]]; return b })
  const setType = (i: number, type: ReviewQuestion['type']) => patch(i, { type, scale: type === 'rating' ? 5 : undefined, options: type === 'choice' ? ['Option 1', 'Option 2'] : undefined })

  const save = async () => {
    setSaving(true); setErrors({})
    try {
      const r = await reviewApi.saveForm({ questions: qs, message_template: msg, expiry_days: days })
      setVersion(r.data.version); toast.success('Review form saved')
    } catch (e: any) {
      const errs = e?.response?.data?.errors as Record<string, string[]> | undefined
      if (errs) { setErrors(Object.fromEntries(Object.entries(errs).map(([k, v]) => [k, v[0]]))); toast.error('Please fix the highlighted fields') } else toast.error(getError(e))
    } finally { setSaving(false) }
  }

  if (loading) return <div className="flex justify-center py-12"><Spinner size="lg" /></div>
  const preview = msg.replace('{customer}', 'Asha').replace('{staff}', 'Ravi').replace('{course}', 'IELTS Batch') + ' https://…/review/…'

  return (
    <div className="mx-auto max-w-3xl space-y-5">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div>
          <Link to="/reviews" className="text-xs text-brand-600 hover:underline">← Reviews</Link>
          <h1 className="text-xl font-bold text-gray-900">Review form</h1>
          <p className="text-sm text-gray-500">What customers are asked after they enrol. Links already sent keep the questions they were sent with.{version > 0 && ` Saved version ${version}.`}</p>
        </div>
        <Button onClick={save} loading={saving}>Save form</Button>
      </div>

      <div className="space-y-3">
        {qs.map((q, i) => (
          <div key={q.key} className="card space-y-3 p-4">
            <div className="flex flex-wrap items-center gap-2">
              <span className="text-xs font-semibold text-gray-400">#{i + 1}</span>
              <select className="select w-40" value={q.type} onChange={(e) => setType(i, e.target.value as ReviewQuestion['type'])}>{TYPES.map((t) => <option key={t.value} value={t.value}>{t.label}</option>)}</select>
              <label className="flex items-center gap-1.5 text-sm text-gray-600"><input type="checkbox" checked={q.required} onChange={(e) => patch(i, { required: e.target.checked })} /> Required</label>
              <div className="ml-auto flex gap-1">
                <button className="rounded border border-gray-200 px-2 text-sm text-gray-500 hover:bg-gray-50 disabled:opacity-30" disabled={i === 0} onClick={() => move(i, -1)} aria-label="Move up">↑</button>
                <button className="rounded border border-gray-200 px-2 text-sm text-gray-500 hover:bg-gray-50 disabled:opacity-30" disabled={i === qs.length - 1} onClick={() => move(i, 1)} aria-label="Move down">↓</button>
                <button className="rounded border border-red-200 px-2 text-sm text-red-500 hover:bg-red-50" onClick={() => setQs((a) => a.filter((_, j) => j !== i))} aria-label="Delete question">✕</button>
              </div>
            </div>
            <Input label="Question" value={q.label} onChange={(e) => patch(i, { label: e.target.value })} error={errors[`questions.${i}.label`]} />
            {q.type === 'rating' && (
              <div className="space-y-2">
                <div className="flex flex-wrap items-end gap-3">
                  <div><label className="label">Stars</label><select className="select w-28" value={q.scale ?? 5} onChange={(e) => patch(i, { scale: Number(e.target.value) as 5 | 10 })}><option value={5}>5 stars</option><option value={10}>10 stars</option></select></div>
                  <div className="flex-1"><Input label="Lowest label" placeholder="Poor" value={q.low_label ?? ''} onChange={(e) => patch(i, { low_label: e.target.value })} /></div>
                  <div className="flex-1"><Input label="Highest label" placeholder="Excellent" value={q.high_label ?? ''} onChange={(e) => patch(i, { high_label: e.target.value })} /></div>
                </div>
                <StarRating value={Math.ceil((q.scale ?? 5) * 0.8)} scale={q.scale ?? 5} size="sm" />
              </div>)}
            {q.type === 'choice' && (
              <div>
                <label className="label">Choices (one per line)</label>
                <textarea className="textarea" rows={3} value={(q.options ?? []).join('\n')} onChange={(e) => patch(i, { options: e.target.value.split('\n') })} />
                {errors[`questions.${i}.options`] && <p className="mt-1 text-xs text-red-600">{errors[`questions.${i}.options`]}</p>}
              </div>)}
          </div>))}
        {errors.questions && <p className="text-sm text-red-600">{errors.questions}</p>}
        <Button variant="secondary" onClick={() => setQs((a) => [...a, { key: newKey(a), type: 'rating', label: '', required: false, scale: 5 }])}>+ Add question</Button>
      </div>

      <div className="card space-y-3 p-4">
        <h2 className="text-sm font-semibold text-gray-900">Message staff send with the link</h2>
        <textarea className="textarea" rows={4} value={msg} onChange={(e) => setMsg(e.target.value)} />
        {errors.message_template && <p className="text-xs text-red-600">{errors.message_template}</p>}
        <div className="flex flex-wrap items-center gap-2 text-xs text-gray-500">Insert:
          {CHIPS.map((c) => <button key={c} type="button" className="rounded-full bg-gray-100 px-2 py-0.5 font-mono text-gray-700 hover:bg-gray-200" onClick={() => setMsg((m) => `${m} ${c}`.trim())}>{c}</button>)}
        </div>
        <p className="rounded-lg bg-green-50 px-3 py-2 text-sm text-green-900">💬 {preview}</p>
        <div className="w-48"><Input label="Link works for (days)" type="number" min={1} max={90} value={days} onChange={(e) => setDays(Number(e.target.value))} error={errors.expiry_days} /></div>
      </div>
    </div>
  )
}
