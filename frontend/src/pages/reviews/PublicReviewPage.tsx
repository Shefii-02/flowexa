// /review/:token — the customer's page. No login; the link works once. Pre-filled with their name, the course and the staff member.
import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import axios from 'axios'
import api from '@/api/client'
import type { ReviewQuestion } from '@/api'
import StarRating from '@/components/reviews/StarRating'

// A plain client: this page has no signed-in user, so it must not carry the app's login token or its redirect-on-401 handling.
const pub = axios.create({ baseURL: api.defaults.baseURL })
type Info = { customer_name: string | null; course: string | null; staff_name: string | null; questions: ReviewQuestion[] }

export default function PublicReviewPage() {
  const { token = '' } = useParams()
  const [state, setState] = useState<'loading' | 'form' | 'done' | 'gone'>('loading')
  const [info, setInfo] = useState<Info | null>(null)
  const [answers, setAnswers] = useState<Record<string, string | number>>({})
  const [errors, setErrors] = useState<Record<string, string>>({})
  const [sending, setSending] = useState(false)
  const [fail, setFail] = useState('')

  useEffect(() => {
    pub.get<Info>(`/public/review/${encodeURIComponent(token)}`).then((r) => { setInfo(r.data); setState('form') }).catch(() => setState('gone'))
  }, [token])

  const set = (k: string, v: string | number) => { setAnswers((a) => ({ ...a, [k]: v })); setErrors((e) => ({ ...e, [`answers.${k}`]: '' })) }
  const submit = async () => {
    setSending(true); setFail(''); setErrors({})
    try { await pub.post(`/public/review/${encodeURIComponent(token)}`, { answers }); setState('done') }
    catch (e: any) {
      if (e?.response?.status === 410) { setState('gone'); return }
      const errs = e?.response?.data?.errors as Record<string, string[]> | undefined
      if (errs) setErrors(Object.fromEntries(Object.entries(errs).map(([k, v]) => [k, v[0]])))
      else setFail('Something went wrong. Please try again.')
    } finally { setSending(false) }
  }

  const shell = (children: React.ReactNode) => (
    <div className="min-h-screen bg-gray-50 px-4 py-8"><div className="mx-auto w-full max-w-lg">{children}</div></div>
  )
  if (state === 'loading') return shell(<p className="py-20 text-center text-sm text-gray-500">Loading…</p>)
  if (state === 'gone') return shell(<div className="card p-8 text-center"><p className="text-3xl">🔒</p><h1 className="mt-2 text-lg font-semibold text-gray-900">This link is no longer valid</h1><p className="mt-1 text-sm text-gray-500">It may have been used already or has expired. Thank you!</p></div>)
  if (state === 'done') return shell(<div className="card p-8 text-center"><p className="text-4xl">🙏</p><h1 className="mt-2 text-lg font-semibold text-gray-900">Thank you for your review!</h1><p className="mt-1 text-sm text-gray-500">Your feedback helps us serve you better.</p></div>)

  return shell(
    <div className="card space-y-5 p-5 sm:p-6">
      <div>
        <h1 className="text-xl font-bold text-gray-900">Hi {info?.customer_name || 'there'} 👋</h1>
        <p className="mt-1 text-sm text-gray-600">
          {info?.course ? <>Thank you for joining <b>{info.course}</b>. </> : null}
          {info?.staff_name ? <><b>{info.staff_name}</b> looked after you — </> : null}please tell us how it went. It takes about a minute.
        </p>
      </div>
      {info?.questions.map((q) => {
        const err = errors[`answers.${q.key}`]
        const v = answers[q.key]
        return (
          <div key={q.key}>
            <label className="text-sm font-medium text-gray-900">{q.label}{q.required && <span className="text-red-500"> *</span>}</label>
            <div className="mt-1.5">
              {q.type === 'rating' && (
                <div>
                  <StarRating value={typeof v === 'number' ? v : null} onChange={(n) => set(q.key, n)} scale={q.scale ?? 5} size="lg" label={q.label} />
                  {(q.low_label || q.high_label) && <div className="mt-0.5 flex justify-between text-xs text-gray-400"><span>{q.low_label}</span><span>{q.high_label}</span></div>}
                </div>)}
              {q.type === 'yes_no' && <div className="flex gap-2">{['Yes', 'No'].map((o) => <button key={o} type="button" onClick={() => set(q.key, o)} className={`rounded-lg border px-5 py-2 text-sm ${v === o ? 'border-brand-600 bg-brand-600 text-white' : 'border-gray-300 text-gray-700'}`}>{o}</button>)}</div>}
              {q.type === 'choice' && <div className="flex flex-wrap gap-2">{q.options?.map((o) => <button key={o} type="button" onClick={() => set(q.key, o)} className={`rounded-lg border px-3 py-2 text-sm ${v === o ? 'border-brand-600 bg-brand-600 text-white' : 'border-gray-300 text-gray-700'}`}>{o}</button>)}</div>}
              {q.type === 'text' && <input className="input" maxLength={200} value={String(v ?? '')} onChange={(e) => set(q.key, e.target.value)} />}
              {q.type === 'long_text' && <textarea className="textarea" rows={4} maxLength={2000} value={String(v ?? '')} onChange={(e) => set(q.key, e.target.value)} />}
            </div>
            {err && <p className="mt-1 text-xs text-red-600">{err}</p>}
          </div>)
      })}
      {fail && <p className="text-sm text-red-600">{fail}</p>}
      <button type="button" disabled={sending} onClick={submit} className="btn btn-primary w-full">{sending ? 'Sending…' : 'Submit review'}</button>
    </div>)
}
