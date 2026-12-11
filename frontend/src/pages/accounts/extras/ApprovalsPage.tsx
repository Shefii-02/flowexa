import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import AccountsPageFrame from '../components/AccountsPageFrame'
import { inr } from '../shared'
import { day, Empty } from './shared'

type Row = { id: number; type: string; number: string; date: string; total: number; party: string | null; made_by: string | null }

/** Vouchers at or above the approval threshold, made by someone who can't approve, wait here for a second person. Rejecting cancels the voucher. */
function ApprovalsView() {
  const [rows, setRows] = useState<Row[] | null>(null); const [can, setCan] = useState(false); const [limit, setLimit] = useState(0)
  const load = useCallback(() => { api.get('/accounts/approvals').then(r => { setRows(r.data.data); setCan(r.data.can_approve); setLimit(r.data.threshold) }).catch(() => setRows([])) }, [])
  useEffect(() => { load() }, [load])
  const act = async (r: Row, a: 'approve' | 'reject') => {
    if (a === 'reject' && !window.confirm(`Reject and cancel ${r.number}? Its postings come out of the books.`)) return
    try { const x = await api.post(`/accounts/vouchers/${r.id}/${a}`); toast.success(x.data.message); load() } catch (e: any) { toast.error(e?.response?.data?.message ?? 'Could not do that.') }
  }
  return (
    <div className="space-y-4">
      <p className="text-sm text-gray-500">{limit > 0 ? <>Vouchers of <b>{inr(limit)}</b> or more need approval. You can’t approve your own.</> : <>No approval threshold is set — vouchers are never held. Set one in <a href="/accounts/settings" className="text-indigo-600 underline">Accounting settings</a>.</>}</p>
      <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto">
        <table className="w-full text-sm"><thead className="text-xs text-gray-500 border-b border-gray-100"><tr>{['Voucher', 'Date', 'Party', 'Amount', 'Made by', ''].map(h => <th key={h} className="text-left font-medium px-3 py-2">{h}</th>)}</tr></thead>
          <tbody>{rows === null && <tr><td colSpan={6}><div className="flex justify-center py-8"><Spinner /></div></td></tr>}{rows?.length === 0 && <tr><td colSpan={6}><Empty>Nothing is waiting for approval.</Empty></td></tr>}
            {rows?.map(r => <tr key={r.id} className="border-b border-gray-50"><td className="px-3 py-2"><span className="text-[11px] px-1.5 py-0.5 rounded bg-gray-100 text-gray-600 capitalize mr-1.5">{r.type.replace('_', ' ')}</span>{r.number}</td><td className="px-3">{day(r.date)}</td><td className="px-3">{r.party ?? '—'}</td><td className="px-3 font-medium">{inr(r.total)}</td><td className="px-3 text-xs text-gray-500">{r.made_by ?? '—'}</td>
              <td className="px-3 text-right whitespace-nowrap">{can ? <><button onClick={() => act(r, 'approve')} className="text-xs px-2.5 py-1 rounded bg-green-600 text-white">Approve</button><button onClick={() => act(r, 'reject')} className="ml-2 text-xs text-red-600 hover:underline">Reject</button></> : <span className="text-xs text-gray-400">needs an approver</span>}</td></tr>)}</tbody></table>
      </div>
    </div>
  )
}
export default function ApprovalsPage() { return <AccountsPageFrame path="approvals"><ApprovalsView /></AccountsPageFrame> }
