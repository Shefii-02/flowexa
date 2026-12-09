import { useCallback, useEffect, useRef, useState } from 'react'
import { confirmDialog } from '@/lib/confirmDialog'
import toast from 'react-hot-toast'
import { expenseClaimApi } from '@/api'
import { Button, EmptyState, Modal, Spinner } from '@/components/ui'
import { fmt, getError, todayLocal } from '@/utils'

type Claim = {
  id: number; user?: { name: string }; reviewer?: { name: string } | null; ledger?: { name: string } | null; claim_date: string; title: string; category: string | null
  amount: number; approved_amount: number | null; description: string | null; status: string; review_note: string | null; receipt_count: number; paid_at: string | null
}
const TONE: Record<string, string> = { pending: 'bg-amber-100 text-amber-700', approved: 'bg-blue-100 text-blue-700', rejected: 'bg-red-100 text-red-700', paid: 'bg-green-100 text-green-700', cancelled: 'bg-gray-100 text-gray-500' }
const LABEL: Record<string, string> = { pending: 'Waiting for approval', approved: 'Approved — in next payroll', rejected: 'Rejected', paid: 'Reimbursed', cancelled: 'Withdrawn' }
const inr = (n: number) => `₹${Number(n).toLocaleString('en-IN', { maximumFractionDigits: 2 })}`
const today = () => todayLocal()

/** Expense claims: file one with receipts; managers approve (and pick the expense account); approved claims are paid with the next payroll. */
export default function ExpenseClaimsPage() {
  const [scope, setScope] = useState<'mine' | 'all'>(() => new URLSearchParams(window.location.search).get('scope') === 'all' ? 'all' : 'mine')
  const [status, setStatus] = useState('')
  const [data, setData] = useState<any>(null)
  const [loading, setLoading] = useState(true)
  const [form, setForm] = useState<any>(null)
  const [files, setFiles] = useState<File[]>([])
  const [busy, setBusy] = useState(false)
  const [review, setReview] = useState<{ c: Claim; decision: 'approved' | 'rejected'; amount: string; ledger: string; note: string } | null>(null)
  const fileRef = useRef<HTMLInputElement>(null)

  const load = useCallback(() => {
    setLoading(true)
    expenseClaimApi.list({ scope, status: status || undefined }).then(r => setData(r.data)).catch(e => toast.error(getError(e))).finally(() => setLoading(false))
  }, [scope, status])
  useEffect(() => { load() }, [load])

  const submit = async () => {
    if (!form.title.trim() || !(Number(form.amount) > 0)) { toast.error('Add a title and an amount.'); return }
    if (files.length === 0) { toast.error('Attach at least one receipt.'); return }
    const f = new FormData()
    f.append('claim_date', form.claim_date); f.append('title', form.title.trim()); f.append('amount', form.amount)
    if (form.category) f.append('category', form.category)
    if (form.description) f.append('description', form.description)
    files.forEach(x => f.append('receipts[]', x))
    setBusy(true)
    try { const { data } = await expenseClaimApi.create(f); toast.success(data.message); setForm(null); setFiles([]); load() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const viewReceipt = async (id: number, n: number) => {
    try { const r = await expenseClaimApi.receiptBlob(id, n); window.open(URL.createObjectURL(r.data), '_blank') } catch (e) { toast.error(getError(e)) }
  }
  const decide = async () => {
    if (!review) return
    setBusy(true)
    try {
      const { data: res } = await expenseClaimApi.review(review.c.id, { decision: review.decision, note: review.note || undefined,
        ...(review.decision === 'approved' ? { approved_amount: Number(review.amount) || undefined, expense_ledger_id: review.ledger ? Number(review.ledger) : null } : {}) })
      toast.success(res.message); setReview(null); load()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const openReview = (c: Claim, decision: 'approved' | 'rejected') => {
    const misc = (data?.ledgers ?? []).find((l: any) => /miscellaneous/i.test(l.name))
    setReview({ c, decision, amount: String(c.amount), ledger: misc ? String(misc.id) : '', note: '' })
  }

  const rows: Claim[] = data?.data ?? []
  return (
    <div className="space-y-4">
      <div className="flex items-center justify-between flex-wrap gap-3">
        <div><h1 className="text-xl font-bold text-gray-900">Expense claims</h1>
          <p className="text-sm text-gray-500">Spent your own money for work? Attach the receipt — once approved it is added to your next pay.</p></div>
        <Button onClick={() => { setForm({ claim_date: today(), title: '', category: '', amount: '', description: '' }); setFiles([]) }}>+ New claim</Button>
      </div>

      <div className="flex flex-wrap items-center gap-3">
        {data?.can_review && (
          <div className="inline-flex rounded-lg border border-gray-200 overflow-hidden text-sm">
            {([['mine', 'My claims'], ['all', `Everyone's${data?.pending && scope === 'all' ? ` (${data.pending} waiting)` : ''}`]] as const).map(([k, l]) => (
              <button key={k} onClick={() => setScope(k)} className={`px-3 py-1.5 ${scope === k ? 'bg-brand-600 text-white' : 'bg-white text-gray-600'}`}>{l}</button>))}
          </div>)}
        <select className="input w-44" value={status} onChange={e => setStatus(e.target.value)}>
          <option value="">All statuses</option><option value="pending">Waiting</option><option value="approved">Approved</option><option value="paid">Reimbursed</option><option value="rejected">Rejected</option>
        </select>
        {data && data.to_reimburse > 0 && <span className="text-sm text-blue-700">{inr(data.to_reimburse)} approved, waiting for payroll</span>}
      </div>

      {loading ? <div className="flex justify-center py-12"><Spinner /></div> : rows.length === 0 ? <EmptyState icon="🧾" title="No expense claims" /> : (
        <div className="space-y-3">{rows.map(c => (
          <div key={c.id} className="card p-4 flex flex-wrap items-start justify-between gap-3">
            <div className="min-w-0 space-y-1">
              <div className="font-medium text-gray-900">{c.title} <span className={`ml-2 text-xs px-2 py-0.5 rounded-full ${TONE[c.status]}`}>{LABEL[c.status]}</span></div>
              <div className="text-sm text-gray-600">{scope === 'all' && c.user ? `${c.user.name} · ` : ''}{fmt.date(c.claim_date)}{c.category ? ` · ${c.category}` : ''} · <b>{inr(c.amount)}</b>
                {c.approved_amount != null && c.approved_amount !== c.amount && <span className="text-blue-700"> (approved {inr(c.approved_amount)})</span>}</div>
              {c.description && <div className="text-sm text-gray-500">{c.description}</div>}
              {c.review_note && <div className="text-xs text-gray-500">{c.reviewer?.name}: “{c.review_note}”</div>}
              {c.ledger && <div className="text-xs text-gray-400">Booked to {c.ledger.name}</div>}
              <div className="flex gap-2 flex-wrap">{Array.from({ length: c.receipt_count }, (_, n) => <button key={n} className="text-xs text-brand-600 hover:underline" onClick={() => viewReceipt(c.id, n)}>📎 Receipt {n + 1}</button>)}</div>
            </div>
            <div className="flex gap-2 shrink-0">
              {c.status === 'pending' && scope === 'all' && data?.can_review && <><Button size="sm" onClick={() => openReview(c, 'approved')}>Approve</Button><Button size="sm" variant="danger" onClick={() => openReview(c, 'rejected')}>Reject</Button></>}
              {c.status === 'pending' && scope === 'mine' && <Button size="sm" variant="secondary" onClick={async () => { if ((await confirmDialog('Withdraw this claim? Its receipts are deleted.'))) { try { await expenseClaimApi.cancel(c.id); load() } catch (e) { toast.error(getError(e)) } } }}>Withdraw</Button>}
            </div>
          </div>))}
        </div>
      )}

      <Modal open={!!form} onClose={() => setForm(null)} title="New expense claim" size="md">
        {form && (
          <div className="space-y-3">
            <div className="grid grid-cols-2 gap-3">
              <label className="block text-sm text-gray-600">Date of expense<input type="date" className="input w-full mt-1" max={today()} value={form.claim_date} onChange={e => setForm({ ...form, claim_date: e.target.value })} /></label>
              <label className="block text-sm text-gray-600">Amount (₹)<input type="number" min={0} step="0.01" className="input w-full mt-1" value={form.amount} onChange={e => setForm({ ...form, amount: e.target.value })} /></label>
            </div>
            <label className="block text-sm text-gray-600">What was it for?<input className="input w-full mt-1" maxLength={150} placeholder="e.g. Taxi to client meeting" value={form.title} onChange={e => setForm({ ...form, title: e.target.value })} /></label>
            <label className="block text-sm text-gray-600">Category<select className="input w-full mt-1" value={form.category} onChange={e => setForm({ ...form, category: e.target.value })}><option value="">—</option>{(data?.categories ?? []).map((c: string) => <option key={c}>{c}</option>)}</select></label>
            <label className="block text-sm text-gray-600">Notes (optional)<textarea className="input w-full mt-1" rows={2} maxLength={2000} value={form.description} onChange={e => setForm({ ...form, description: e.target.value })} /></label>
            <div>
              <input ref={fileRef} type="file" multiple accept="image/*,.pdf" className="hidden" onChange={e => { setFiles(f => [...f, ...Array.from(e.target.files ?? [])].slice(0, 5)); if (fileRef.current) fileRef.current.value = '' }} />
              <Button variant="secondary" size="sm" onClick={() => fileRef.current?.click()}>📎 Add receipt (photo or PDF)</Button>
              <div className="mt-2 space-y-1">{files.map((f, i) => <div key={i} className="text-xs text-gray-600 flex justify-between"><span className="truncate">{f.name}</span><button className="text-red-500" onClick={() => setFiles(x => x.filter((_, j) => j !== i))}>remove</button></div>)}</div>
              <p className="text-[11px] text-gray-400 mt-1">Up to 5 files, 5 MB each.</p>
            </div>
            <div className="flex justify-end gap-2"><Button variant="secondary" onClick={() => setForm(null)}>Cancel</Button><Button onClick={submit} loading={busy}>Submit claim</Button></div>
          </div>
        )}
      </Modal>

      <Modal open={!!review} onClose={() => setReview(null)} title={review?.decision === 'approved' ? 'Approve claim' : 'Reject claim'} size="sm">
        {review && (
          <div className="space-y-3">
            <p className="text-sm text-gray-600">{review.c.user?.name} · {review.c.title} · {inr(review.c.amount)}</p>
            {review.decision === 'approved' && <>
              <label className="block text-sm text-gray-600">Amount to reimburse<input type="number" step="0.01" max={review.c.amount} className="input w-full mt-1" value={review.amount} onChange={e => setReview({ ...review, amount: e.target.value })} /></label>
              <label className="block text-sm text-gray-600">Expense account (Accounts)<select className="input w-full mt-1" value={review.ledger} onChange={e => setReview({ ...review, ledger: e.target.value })}>
                <option value="">Don't split — keep in salaries</option>{(data?.ledgers ?? []).map((l: any) => <option key={l.id} value={l.id}>{l.name}</option>)}</select></label>
            </>}
            <textarea className="input w-full" rows={2} maxLength={255} placeholder={review.decision === 'rejected' ? 'Why is it rejected? (required)' : 'Note (optional)'} value={review.note} onChange={e => setReview({ ...review, note: e.target.value })} />
            <div className="flex justify-end gap-2"><Button variant="secondary" onClick={() => setReview(null)}>Cancel</Button><Button onClick={decide} loading={busy}>{review.decision === 'approved' ? 'Approve' : 'Reject'}</Button></div>
          </div>
        )}
      </Modal>
    </div>
  )
}
