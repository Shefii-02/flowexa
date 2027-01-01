// Attendance → Work from home: pick several dates on a calendar, send them for approval, see the monthly allowance and your requests.
import { useCallback, useEffect, useMemo, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { todayLocal } from '@/utils'

type Summary = { limit: number | null; used: number; remaining: number | null; month: string }
type Day = { date: string; status: 'pending' | 'approved' }
type Req = { id: number; status: 'pending' | 'approved' | 'rejected' | 'cancelled'; reason: string | null; review_note: string | null; dates: { date: string; status: string }[]; reviewer?: { name: string } | null }

const WEEK = ['S', 'M', 'T', 'W', 'T', 'F', 'S']
const pad = (n: number) => String(n).padStart(2, '0')
const key = (y: number, m: number, d: number) => `${y}-${pad(m + 1)}-${pad(d)}`
const monthKey = (y: number, m: number) => `${y}-${pad(m + 1)}`
const label = (d: string) => new Date(`${d}T00:00:00`).toLocaleDateString('en-IN', { day: 'numeric', month: 'short' })
const monthName = (y: number, m: number) => new Date(y, m, 1).toLocaleDateString('en-IN', { month: 'long', year: 'numeric' })
const STATUS: Record<string, string> = { pending: 'bg-amber-50 text-amber-700', approved: 'bg-green-50 text-green-700', rejected: 'bg-red-50 text-red-700', cancelled: 'bg-gray-100 text-gray-500' }
const errText = (e: any) => e?.response?.data?.errors?.dates?.[0] ?? e?.response?.data?.message ?? 'Something went wrong'

export default function WfhTab() {
  const now = new Date()
  const [cur, setCur] = useState({ y: now.getFullYear(), m: now.getMonth() })
  const [picked, setPicked] = useState<string[]>([])
  const [reason, setReason] = useState('')
  const [summary, setSummary] = useState<Summary | null>(null)
  const [days, setDays] = useState<Record<string, Day['status']>>({})
  const [reqs, setReqs] = useState<Req[]>([])
  const [busy, setBusy] = useState(false)
  const [problem, setProblem] = useState('')
  const today = todayLocal()

  const loadMonth = useCallback(() => {
    api.get('/hr/wfh/summary', { params: { month: monthKey(cur.y, cur.m) } })
      .then((r) => { setSummary(r.data.summary); setDays(Object.fromEntries((r.data.days as Day[]).map((d) => [d.date, d.status]))) }).catch(() => {})
  }, [cur])
  const loadReqs = useCallback(() => { api.get('/hr/wfh').then((r) => setReqs(r.data?.data ?? [])).catch(() => {}) }, [])
  useEffect(() => { loadMonth() }, [loadMonth])
  useEffect(() => { loadReqs() }, [loadReqs])

  const cells = useMemo(() => {
    const first = new Date(cur.y, cur.m, 1).getDay()
    const n = new Date(cur.y, cur.m + 1, 0).getDate()
    return [...Array(first).fill(null), ...Array.from({ length: n }, (_, i) => i + 1)] as (number | null)[]
  }, [cur])

  const toggle = (d: string) => { setProblem(''); setPicked((p) => (p.includes(d) ? p.filter((x) => x !== d) : [...p, d].sort())) }
  const shift = (by: number) => { const d = new Date(cur.y, cur.m + by, 1); setCur({ y: d.getFullYear(), m: d.getMonth() }) }

  // how many of the picked days land in each month, against what is left — so the person knows before sending
  const pickedThisMonth = picked.filter((d) => d.startsWith(monthKey(cur.y, cur.m))).length
  const overLimit = summary?.remaining != null && pickedThisMonth > summary.remaining
  const notOffered = summary?.limit === 0

  const send = async () => {
    setBusy(true); setProblem('')
    try {
      await api.post('/hr/wfh', { dates: picked, reason: reason.trim() || undefined })
      toast.success('Sent for approval'); setPicked([]); setReason(''); loadMonth(); loadReqs()
    } catch (e) { setProblem(errText(e)) } finally { setBusy(false) }
  }
  const cancel = async (id: number) => {
    try { await api.post(`/hr/wfh/${id}/cancel`); toast.success('Request cancelled'); loadMonth(); loadReqs() } catch (e) { toast.error(errText(e)) }
  }

  const pct = summary?.limit ? Math.min(100, (summary.used / summary.limit) * 100) : 0
  return (
    <div className="mt-4 grid gap-5 lg:grid-cols-[minmax(0,420px)_1fr]" data-testid="wfh-tab">
      <div className="space-y-4">
        <div className="rounded-2xl border border-gray-200 bg-white p-4">
          <div className="flex items-baseline justify-between">
            <p className="text-sm font-semibold text-gray-800">🏠 {monthName(cur.y, cur.m)}</p>
            <p className="text-xs text-gray-500">
              {summary == null ? '…' : notOffered ? 'Work from home is not offered' : summary.limit == null ? `${summary.used} day(s) taken · no monthly limit` : `${summary.used} of ${summary.limit} days used · ${summary.remaining} left`}
            </p>
          </div>
          {summary?.limit ? <div className="mt-2 h-2 overflow-hidden rounded-full bg-gray-100"><div className={`h-full rounded-full ${pct >= 100 ? 'bg-red-500' : 'bg-indigo-500'}`} style={{ width: `${pct}%` }} /></div> : null}
        </div>

        <div className="rounded-2xl border border-gray-200 bg-white p-4">
          <div className="mb-3 flex items-center justify-between">
            <button onClick={() => shift(-1)} className="rounded-lg px-3 py-1 text-lg text-gray-500 hover:bg-gray-100" aria-label="Previous month">‹</button>
            <span className="text-sm font-semibold text-gray-800">{monthName(cur.y, cur.m)}</span>
            <button onClick={() => shift(1)} className="rounded-lg px-3 py-1 text-lg text-gray-500 hover:bg-gray-100" aria-label="Next month">›</button>
          </div>
          <div className="grid grid-cols-7 gap-1 text-center text-[11px] font-medium text-gray-400">{WEEK.map((w, i) => <div key={i}>{w}</div>)}</div>
          <div className="mt-1 grid grid-cols-7 gap-1">
            {cells.map((d, i) => {
              if (!d) return <div key={`b${i}`} />
              const k = key(cur.y, cur.m, d), past = k < today, sel = picked.includes(k), st = days[k]
              const cls = sel ? 'bg-indigo-600 text-white shadow' : st === 'approved' ? 'bg-green-100 text-green-700' : st === 'pending' ? 'bg-amber-100 text-amber-700'
                : past ? 'text-gray-300' : 'text-gray-700 hover:bg-indigo-50'
              return (
                <button key={k} type="button" disabled={past || !!st || notOffered} onClick={() => toggle(k)} title={st ? (st === 'approved' ? 'Approved' : 'Waiting for approval') : undefined}
                  className={`aspect-square rounded-lg text-sm font-medium transition disabled:cursor-not-allowed ${cls} ${k === today && !sel ? 'ring-1 ring-indigo-300' : ''}`}>{d}</button>)
            })}
          </div>
          <div className="mt-3 flex flex-wrap gap-3 text-[11px] text-gray-500">
            <span><i className="mr-1 inline-block h-2.5 w-2.5 rounded bg-indigo-600" />Selected</span>
            <span><i className="mr-1 inline-block h-2.5 w-2.5 rounded bg-amber-200" />Waiting</span>
            <span><i className="mr-1 inline-block h-2.5 w-2.5 rounded bg-green-200" />Approved</span>
          </div>
        </div>

        <div className="rounded-2xl border border-gray-200 bg-white p-4 space-y-3">
          <p className="text-sm font-semibold text-gray-800">Send for approval</p>
          {picked.length === 0 ? <p className="text-xs text-gray-400">Tap the dates you want to work from home — you can pick several, across months.</p> : (
            <div className="flex flex-wrap gap-1.5">{picked.map((d) => (
              <button key={d} onClick={() => toggle(d)} className="rounded-full bg-indigo-50 px-2.5 py-1 text-xs font-medium text-indigo-700 hover:bg-indigo-100" title="Remove">{label(d)} ✕</button>))}</div>)}
          <textarea className="w-full rounded-lg border border-gray-300 px-3 py-2 text-sm" rows={2} maxLength={500} placeholder="Reason (optional)" value={reason} onChange={(e) => setReason(e.target.value)} />
          {overLimit && <p className="rounded-lg bg-amber-50 px-3 py-2 text-xs text-amber-800">You picked {pickedThisMonth} days in {monthName(cur.y, cur.m)} but only {summary?.remaining} {summary?.remaining === 1 ? 'is' : 'are'} left this month.</p>}
          {problem && <p className="rounded-lg bg-red-50 px-3 py-2 text-xs text-red-700" role="alert">{problem}</p>}
          <button onClick={send} disabled={busy || picked.length === 0 || notOffered} className="w-full rounded-xl bg-indigo-600 px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-indigo-700 disabled:opacity-50">
            {busy ? 'Sending…' : picked.length ? `Send ${picked.length} day${picked.length > 1 ? 's' : ''} for approval` : 'Send for approval'}</button>
        </div>
      </div>

      <div className="space-y-3">
        <p className="text-sm font-semibold text-gray-800">My requests</p>
        {reqs.length === 0 && <div className="rounded-2xl border border-dashed border-gray-200 p-8 text-center text-sm text-gray-400">No work-from-home requests yet.</div>}
        {reqs.map((r) => {
          const first = r.dates[0]?.date
          const canCancel = r.status === 'pending' || (r.status === 'approved' && first && first > today)
          return (
            <div key={r.id} className="rounded-2xl border border-gray-200 bg-white p-4">
              <div className="flex items-start justify-between gap-3">
                <div className="flex flex-wrap gap-1.5">{r.dates.map((d) => <span key={d.date} className="rounded-md bg-gray-100 px-2 py-0.5 text-xs text-gray-700">{label(d.date)}</span>)}</div>
                <span className={`shrink-0 rounded-full px-2.5 py-0.5 text-[11px] font-semibold capitalize ${STATUS[r.status]}`}>{r.status}</span>
              </div>
              {r.reason && <p className="mt-2 text-xs text-gray-500">“{r.reason}”</p>}
              {r.review_note && <p className="mt-1 text-xs text-gray-500">{r.reviewer?.name ?? 'HR'}: {r.review_note}</p>}
              {canCancel && <button onClick={() => cancel(r.id)} className="mt-2 text-xs text-red-600 hover:underline">Cancel request</button>}
            </div>)
        })}
      </div>
    </div>
  )
}
