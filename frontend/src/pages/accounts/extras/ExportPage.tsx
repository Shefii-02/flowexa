import { useState } from 'react'
import toast from 'react-hot-toast'
import { api } from '@/api/client'
import { downloadBlob } from '@/utils'
import AccountsPageFrame from '../components/AccountsPageFrame'
import { cls, today } from './shared'

/** Export the vouchers of a period: an Excel workbook, or a Tally import file (XML). */
function ExportView() {
  const [from, setFrom] = useState(`${new Date().getFullYear() - (new Date().getMonth() < 3 ? 1 : 0)}-04-01`); const [to, setTo] = useState(today()); const [busy, setBusy] = useState('')
  const go = async (format: 'xlsx' | 'tally') => {
    setBusy(format)
    try { const r = await api.get('/accounts/export/vouchers', { params: { from, to, format }, responseType: 'blob' }); downloadBlob(new Blob([r.data]), format === 'tally' ? `tally-vouchers-${from}-to-${to}.xml` : `vouchers-${from}-to-${to}.xlsx`) } catch { toast.error('Export failed.') } finally { setBusy('') }
  }
  return (
    <div className="space-y-4 max-w-xl">
      <div className="bg-white border border-gray-200 rounded-xl p-4 space-y-3">
        <div className="flex gap-3"><label className="text-xs text-gray-500">From<input type="date" className={`block ${cls}`} value={from} onChange={e => setFrom(e.target.value)} /></label><label className="text-xs text-gray-500">To<input type="date" className={`block ${cls}`} value={to} onChange={e => setTo(e.target.value)} /></label></div>
        <div className="flex gap-2"><button onClick={() => go('xlsx')} disabled={!!busy} className="px-4 py-2 rounded-lg bg-indigo-600 text-white text-sm disabled:opacity-50">{busy === 'xlsx' ? 'Preparing…' : '⬇ Excel workbook'}</button><button onClick={() => go('tally')} disabled={!!busy} className="px-4 py-2 rounded-lg border border-gray-200 text-sm disabled:opacity-50">{busy === 'tally' ? 'Preparing…' : '⬇ Tally import (XML)'}</button></div>
        <p className="text-xs text-gray-400">Excel: one sheet of vouchers and one of their ledger entries. Tally: each voucher with its ledger entries — the ledgers must already exist in Tally under the same names (create or import them first).</p>
      </div>
    </div>
  )
}
export default function ExportPage() { return <AccountsPageFrame path="export"><ExportView /></AccountsPageFrame> }
