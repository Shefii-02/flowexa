import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { accountsLeadSalesApi, leadVerificationApi, type LeadSaleRow } from '@/api'
import { usePermission } from '@/store'
import { Button, EmptyState, Spinner } from '@/components/ui'
import { confirmDialog } from '@/lib/confirmDialog'
import { getError } from '@/utils'
import AccountsPageFrame from '../components/AccountsPageFrame'

const inr = (n: number) => `₹${Number(n || 0).toLocaleString('en-IN', { maximumFractionDigits: 0 })}`
const day = (d?: string | null) => d ? new Date(d).toLocaleDateString('en-IN', { day: '2-digit', month: 'short', year: 'numeric' }) : '—'

/** Accounts → Admission confirmations: every converted lead still waiting to be confirmed, with what the customer has paid so far. Confirming needs the "verify leads" permission. */
export default function AdmissionConfirmationsPage() {
  const canVerify = usePermission('leads.verify')
  const [rows, setRows] = useState<LeadSaleRow[]>([])
  const [loading, setLoading] = useState(true)
  const [picked, setPicked] = useState<Set<number>>(new Set())
  const [busy, setBusy] = useState(false)
  const load = useCallback(() => {
    setLoading(true)
    accountsLeadSalesApi.report({ from: '2000-01-01', to: new Date().toISOString().slice(0, 10), status: 'pending' }).then((r) => { setRows(r.data.data); setPicked(new Set()) }).catch((e) => toast.error(getError(e))).finally(() => setLoading(false))
  }, [])
  useEffect(() => { load() }, [load])
  const all = rows.length > 0 && rows.every((r) => picked.has(r.lead_id))
  const toggle = (id: number) => setPicked((p) => { const n = new Set(p); n.has(id) ? n.delete(id) : n.add(id); return n })

  const approve = async () => {
    if (picked.size === 0 || !(await confirmDialog(`Confirm ${picked.size} admission(s)? They then count toward targets and incentives.`))) return
    setBusy(true)
    try { await leadVerificationApi.approve({ lead_ids: [...picked] }); toast.success('Confirmed.'); load() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const reject = async () => {
    if (picked.size === 0) return
    const reason = window.prompt('Why are these not confirmed? (the leads go back to their earlier stage)')
    if (!reason?.trim()) return
    setBusy(true)
    try { await leadVerificationApi.reject({ lead_ids: [...picked], reason: reason.trim() }); toast.success('Sent back.'); load() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  return (
    <AccountsPageFrame path="confirmations">
      <div className="space-y-3">
        <div className="flex flex-wrap items-center gap-3 text-sm">
          <span className="text-gray-500">{rows.length} waiting</span>
          {canVerify && rows.length > 0 && <>
            <label className="inline-flex items-center gap-2"><input type="checkbox" checked={all} onChange={() => setPicked(all ? new Set() : new Set(rows.map((r) => r.lead_id)))} /> Select all</label>
            <Button size="sm" onClick={approve} loading={busy} disabled={picked.size === 0}>Confirm {picked.size || ''}</Button>
            <Button size="sm" variant="secondary" onClick={reject} disabled={picked.size === 0 || busy}>Send back</Button>
          </>}
          {!canVerify && <span className="text-xs text-gray-400">You can see what is waiting; confirming needs the “verify leads” permission.</span>}
          <Link to="/accounts/lead-sales" className="ml-auto text-brand-600 hover:underline">Lead sales report →</Link>
        </div>
        {loading ? <div className="flex justify-center py-12"><Spinner /></div> : rows.length === 0 ? <EmptyState icon="✅" title="Nothing is waiting for confirmation" /> : (
          <div className="card overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-gray-50 text-left text-xs text-gray-500"><tr>{canVerify && <th className="w-8 p-3" />}<th className="p-3">Customer</th><th className="p-3">Product</th><th className="p-3">Staff</th><th className="p-3">Enrolled</th><th className="p-3 text-right">Deal</th><th className="p-3">Payment</th><th className="p-3 text-right">Collected</th><th className="p-3 text-right">Owed</th></tr></thead>
              <tbody className="divide-y divide-gray-100">
                {rows.map((r) => (
                  <tr key={r.lead_id} className={picked.has(r.lead_id) ? 'bg-indigo-50/50' : ''}>
                    {canVerify && <td className="p-3"><input type="checkbox" checked={picked.has(r.lead_id)} onChange={() => toggle(r.lead_id)} /></td>}
                    <td className="p-3"><Link to={`/crm/leads/${r.lead_id}`} className="font-medium text-gray-900 hover:underline">{r.customer ?? '—'}</Link><div className="text-xs text-gray-400">{r.phone ?? ''}</div></td>
                    <td className="p-3 text-xs text-gray-600">{r.product ?? <span className="text-red-500">no product set</span>}</td>
                    <td className="p-3 text-xs text-gray-600">{r.staff ?? '—'}</td>
                    <td className="p-3 text-xs text-gray-500">{day(r.enrolled_at)}</td>
                    <td className="p-3 text-right">{inr(r.deal_value)}</td>
                    <td className="p-3 text-xs">{r.mode === 'installment' ? 'Installments' : 'Full'}</td>
                    <td className="p-3 text-right text-green-700">{inr(r.collected)}</td>
                    <td className="p-3 text-right">{r.balance > 0 ? <b>{inr(r.balance)}</b> : '—'}</td>
                  </tr>))}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </AccountsPageFrame>
  )
}
