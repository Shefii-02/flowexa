import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'
import AccountsPageFrame from '../components/AccountsPageFrame'
import { inr } from '../shared'

type Check = { rows: { id: number; name: string; group: string; debit: number; credit: number }[]; total_debit: number; total_credit: number; difference: number; balanced: boolean }

/** Opening balances with a balance check. Debits must equal credits; if they don't, one click parks the gap in an "Opening Balance Difference" equity account so the books balance from day one. */
function OpeningView() {
  const [c, setC] = useState<Check | null>(null)
  const [busy, setBusy] = useState(false)
  const load = useCallback(() => { api.get('/accounts/opening-balances').then(r => setC(r.data)).catch(() => toast.error('Could not load the opening balances.')) }, [])
  useEffect(() => { load() }, [load])
  const fix = async () => {
    if (!window.confirm(`Post ${inr(Math.abs(c!.difference))} to “Opening Balance Difference”? The books will balance; you can clear it later once you find the real figure.`)) return
    setBusy(true)
    try { const r = await api.post('/accounts/opening-balances/post-difference'); toast.success(r.data.message); setC(r.data.check) } catch { toast.error('Could not post the difference.') } finally { setBusy(false) }
  }
  if (!c) return <div className="flex justify-center py-16"><Spinner /></div>
  return (
    <div className="space-y-4">
      <div className={`rounded-xl border px-4 py-3 text-sm ${c.balanced ? 'bg-green-50 border-green-200 text-green-700' : 'bg-red-50 border-red-200 text-red-700'}`}>
        {c.balanced ? '✓ The opening balances tally — debits equal credits.' : <>Debits and credits differ by <b>{inr(Math.abs(c.difference))}</b> ({c.difference > 0 ? 'more debits than credits' : 'more credits than debits'}). The Balance Sheet and Trial Balance stay out of balance until this is fixed.</>}
        {!c.balanced && <button onClick={fix} disabled={busy} className="ml-3 px-3 py-1 rounded-lg bg-red-600 text-white text-xs disabled:opacity-50">Post the difference</button>}
      </div>
      <div className="grid grid-cols-3 gap-3 text-center">
        {[['Total debit', c.total_debit], ['Total credit', c.total_credit], ['Difference', Math.abs(c.difference)]].map(([l, v]) => <div key={l as string} className="bg-white border border-gray-200 rounded-xl p-3"><p className="text-xs text-gray-500">{l}</p><p className="text-lg font-semibold text-gray-900">{inr(v as number)}</p></div>)}
      </div>
      <div className="bg-white border border-gray-200 rounded-xl overflow-x-auto">
        <table className="w-full text-sm"><thead className="text-xs text-gray-500 border-b border-gray-100"><tr><th className="text-left font-medium px-3 py-2">Ledger</th><th className="text-left font-medium">Group</th><th className="text-right font-medium">Debit</th><th className="text-right font-medium px-3">Credit</th></tr></thead>
          <tbody>{c.rows.length === 0 && <tr><td colSpan={4} className="px-3 py-6 text-center text-gray-400">No opening balances entered.</td></tr>}
            {c.rows.map(r => <tr key={r.id} className="border-b border-gray-50"><td className="px-3 py-1.5">{r.name}</td><td className="text-gray-500 text-xs">{r.group}</td><td className="text-right">{r.debit ? inr(r.debit) : ''}</td><td className="text-right px-3">{r.credit ? inr(r.credit) : ''}</td></tr>)}</tbody></table>
      </div>
      <p className="text-xs text-gray-400">Opening balances are set on each ledger under Chart of accounts. After fixing a ledger's figure, return here — the difference updates.</p>
    </div>
  )
}
export default function OpeningBalancesPage() { return <AccountsPageFrame path="opening-balances"><OpeningView /></AccountsPageFrame> }
