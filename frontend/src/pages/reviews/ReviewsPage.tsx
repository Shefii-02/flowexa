// /reviews — staff: the reviews about them and their average. Admin: all reviews, the staff leaderboard, and closed leads that never got a review.
import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { reviewApi, type ReviewRow, type ReviewStaffRow, type ReviewPending } from '@/api'
import { Badge, Button, Drawer, EmptyState, Pagination, Select, TableSkeleton } from '@/components/ui'
import StarRating from '@/components/reviews/StarRating'
import { useAppSelector } from '@/store'
import { getError } from '@/utils'
import toast from 'react-hot-toast'

type Tab = 'all' | 'staff' | 'pending'
const fmtDate = (s?: string | null) => (s ? new Date(s).toLocaleDateString() : '—')

export default function ReviewsPage() {
  const user = useAppSelector((s) => s.auth.user) as any
  const role = user?.role?.name as string | undefined
  const isAdmin = ['owner', 'admin', 'superadmin', 'superadmin_staff'].includes(role ?? '')
  const [tab, setTab] = useState<Tab>('all')
  const [rows, setRows] = useState<ReviewRow[]>([])
  const [meta, setMeta] = useState({ current_page: 1, last_page: 1, total: 0, per_page: 20 })
  const [stats, setStats] = useState<{ count: number; avg_rating: number | null }>({ count: 0, avg_rating: null })
  const [staff, setStaff] = useState<ReviewStaffRow[]>([])
  const [pending, setPending] = useState<ReviewPending[]>([])
  const [loading, setLoading] = useState(true)
  const [page, setPage] = useState(1)
  const [staffId, setStaffId] = useState('')
  const [low, setLow] = useState(false)
  const [sel, setSel] = useState<ReviewRow | null>(null)

  const load = useCallback(async () => {
    setLoading(true)
    try {
      if (tab === 'all') { const r = await reviewApi.list({ page, staff_id: staffId || undefined, rating_max: low ? 2 : undefined }); setRows(r.data.reviews.data); setMeta(r.data.reviews); setStats(r.data.stats) }
      if (tab === 'staff') setStaff((await reviewApi.summary()).data.staff)
      if (tab === 'pending') setPending((await reviewApi.notReviewed()).data.leads)
    } catch (e) { toast.error(getError(e)) } finally { setLoading(false) }
  }, [tab, page, staffId, low])
  useEffect(() => { void load() }, [load])
  useEffect(() => { if (isAdmin && staff.length === 0) reviewApi.summary().then((r) => setStaff(r.data.staff)).catch(() => {}) }, [isAdmin]) // eslint-disable-line react-hooks/exhaustive-deps

  const TabBtn = ({ k, l }: { k: Tab; l: string }) => <button onClick={() => { setTab(k); setPage(1) }} className={`-mb-px border-b-2 px-3 py-2 text-sm ${tab === k ? 'border-brand-600 font-medium text-brand-700' : 'border-transparent text-gray-500 hover:text-gray-800'}`}>{l}</button>

  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-xl font-bold text-gray-900">{isAdmin ? 'Customer Reviews' : 'My Reviews'}</h1>
          <p className="text-sm text-gray-500">{isAdmin ? 'What customers said after they enrolled — every staff member.' : 'What customers said about you after they enrolled.'}</p>
        </div>
        {isAdmin && <Link to="/reviews/form" className="btn btn-secondary">⚙️ Review form</Link>}
      </div>

      {tab === 'all' && (
        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
          <div className="card p-3"><p className="text-2xl font-bold text-gray-900">{stats.count}</p><p className="text-xs text-gray-500">Reviews</p></div>
          <div className="card p-3"><p className="flex items-center gap-2 text-2xl font-bold text-gray-900">{stats.avg_rating ?? '—'} <StarRating value={stats.avg_rating} size="sm" /></p><p className="text-xs text-gray-500">Average rating</p></div>
        </div>)}

      {isAdmin && <div className="flex gap-1 border-b border-gray-200"><TabBtn k="all" l="All reviews" /><TabBtn k="staff" l="By staff" /><TabBtn k="pending" l="Not reviewed yet" /></div>}

      {tab === 'all' && isAdmin && (
        <div className="flex flex-wrap items-end gap-3">
          <div className="w-52"><Select value={staffId} onChange={(e) => { setStaffId(e.target.value); setPage(1) }} options={[{ value: '', label: 'All staff' }, ...staff.map((s) => ({ value: s.staff_id, label: s.name }))]} /></div>
          <label className="flex items-center gap-1.5 pb-2 text-sm text-gray-600"><input type="checkbox" checked={low} onChange={(e) => { setLow(e.target.checked); setPage(1) }} /> Low ratings only (2★ or less)</label>
        </div>)}

      {loading ? <TableSkeleton rows={6} cols={5} /> : tab === 'all' ? (
        rows.length === 0 ? <EmptyState title="No reviews yet" desc={isAdmin ? 'Reviews appear here once customers submit the link their counsellor shared.' : 'When a customer reviews you, it appears here.'} /> : (
          <div className="card overflow-x-auto">
            <table className="w-full text-sm">
              <thead><tr className="border-b border-gray-100 text-left text-xs text-gray-500"><th className="p-3">Customer</th><th className="p-3">Course</th>{isAdmin && <th className="p-3">Staff</th>}<th className="p-3">Rating</th><th className="p-3">Comment</th><th className="p-3">Date</th></tr></thead>
              <tbody>{rows.map((r) => (
                <tr key={r.id} className="cursor-pointer border-b border-gray-50 hover:bg-gray-50" onClick={() => setSel(r)}>
                  <td className="p-3 font-medium text-gray-900">{r.customer_name ?? '—'}</td><td className="p-3 text-gray-600">{r.course ?? '—'}</td>{isAdmin && <td className="p-3 text-gray-600">{r.staff ?? '—'}</td>}
                  <td className="whitespace-nowrap p-3"><StarRating value={r.overall_rating} size="sm" /> <span className="text-xs text-gray-500">{r.overall_rating ?? ''}</span></td>
                  <td className="max-w-xs truncate p-3 text-gray-600">{r.comment ?? ''}</td><td className="whitespace-nowrap p-3 text-xs text-gray-500">{fmtDate(r.submitted_at)}</td>
                </tr>))}</tbody>
            </table>
          </div>)
      ) : tab === 'staff' ? (
        staff.length === 0 ? <EmptyState title="No review links sent yet" /> : (
          <div className="card overflow-x-auto"><table className="w-full text-sm">
            <thead><tr className="border-b border-gray-100 text-left text-xs text-gray-500"><th className="p-3">Staff</th><th className="p-3">Avg rating</th><th className="p-3">Links sent</th><th className="p-3">Reviewed</th><th className="p-3">Response rate</th><th className="p-3">Low (≤2★)</th></tr></thead>
            <tbody>{staff.map((s) => (
              <tr key={s.staff_id} className="border-b border-gray-50">
                <td className="p-3 font-medium text-gray-900">{s.name}</td>
                <td className="whitespace-nowrap p-3">{s.avg_rating != null ? <><StarRating value={s.avg_rating} size="sm" /> <span className="text-xs text-gray-500">{s.avg_rating}</span></> : '—'}</td>
                <td className="p-3">{s.sent}</td><td className="p-3">{s.submitted}</td><td className="p-3">{s.response_rate}%</td>
                <td className="p-3">{s.low_count > 0 ? <Badge variant="red">{s.low_count}</Badge> : 0}</td>
              </tr>))}</tbody></table></div>)
      ) : (
        pending.length === 0 ? <EmptyState title="Everyone enrolled has reviewed 🎉" /> : (
          <div className="card divide-y divide-gray-100">{pending.map((p) => (
            <div key={p.lead_id} className="flex flex-wrap items-center justify-between gap-2 px-4 py-3">
              <div><p className="text-sm font-medium text-gray-900">{p.customer_name ?? `Lead #${p.lead_id}`}</p><p className="text-xs text-gray-500">{p.staff ?? 'No staff'} · enrolled {fmtDate(p.enrolled_at)}</p></div>
              <div className="flex items-center gap-2">
                <Badge variant={p.request_status ? 'yellow' : 'gray'}>{p.request_status ? `Link ${p.request_status}` : 'No link sent'}</Badge>
                <Link to={`/crm/leads/${p.lead_id}`} className="btn btn-secondary btn-sm">Open lead</Link>
              </div>
            </div>))}</div>)
      )}
      {tab === 'all' && <Pagination page={meta.current_page} lastPage={meta.last_page} total={meta.total} perPage={meta.per_page} onChange={setPage} />}

      <Drawer open={!!sel} onClose={() => setSel(null)} title={sel ? `${sel.customer_name ?? 'Customer'} — ${sel.course ?? ''}` : ''} footer={<Button variant="secondary" onClick={() => setSel(null)}>Close</Button>}>
        {sel && (
          <div className="space-y-4">
            <p className="text-sm text-gray-500">For <b>{sel.staff ?? '—'}</b> · {fmtDate(sel.submitted_at)}</p>
            {sel.answers.map((a, i) => (
              <div key={i}><p className="text-xs text-gray-500">{a.label}</p>
                {a.type === 'rating' && typeof a.answer === 'number' ? <StarRating value={a.answer} scale={a.scale ?? 5} size="sm" /> : <p className="whitespace-pre-wrap text-sm text-gray-900">{a.answer ?? <span className="text-gray-300">—</span>}</p>}
              </div>))}
          </div>)}
      </Drawer>
    </div>
  )
}
