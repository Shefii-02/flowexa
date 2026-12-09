import { useCallback, useEffect, useRef, useState } from 'react'
import { accountsApi } from '@/api'
import { Button, EmptyState, Modal, Select, TableSkeleton } from '@/components/ui'
import { getError } from '@/utils'
import toast from 'react-hot-toast'
import { inr, SubTabs, useCanManage } from '../shared'
import AccountsPageFrame from '../components/AccountsPageFrame'

const TONE: Record<string, string> = { matched: 'bg-green-100 text-green-700', suggested: 'bg-blue-100 text-blue-700', unmatched: 'bg-amber-100 text-amber-700', ignored: 'bg-gray-100 text-gray-500' }

/** Import a bank statement (CSV), see which lines match the books, accept the matches — cleared entries feed the bank reconciliation report. */
function BankImportView() {
  const canManage = useCanManage()
  const [banks, setBanks] = useState<any[]>([])
  const [ledgerId, setLedgerId] = useState('')
  const [tab, setTab] = useState('suggested')
  const [data, setData] = useState<{ counts: Record<string, number>; lines: any[] } | null>(null)
  const [busy, setBusy] = useState(false)
  const [picking, setPicking] = useState<any>(null)   // statement line being matched by hand
  const [cands, setCands] = useState<any[]>([])
  const file = useRef<HTMLInputElement>(null)

  useEffect(() => { accountsApi.ledgers().then(r => { const b = r.data.ledgers.filter((l: any) => l.group === 'bank'); setBanks(b); if (b[0]) setLedgerId(String(b[0].id)) }).catch(() => {}) }, [])
  const load = useCallback(() => {
    if (!ledgerId) return
    accountsApi.bankLines({ ledger_id: ledgerId, status: tab }).then(r => setData(r.data)).catch(e => toast.error(getError(e)))
  }, [ledgerId, tab])
  useEffect(() => { setData(null); load() }, [load])

  const run = async (fn: () => Promise<any>) => {
    setBusy(true)
    try { const r = await fn(); if (r?.data?.message) toast.success(r.data.message); load() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const upload = (f?: File | null) => { if (f) run(() => accountsApi.bankImport(Number(ledgerId), f)).finally(() => { if (file.current) file.current.value = '' }) }
  const openPick = async (l: any) => { setPicking(l); setCands([]); try { setCands((await accountsApi.bankCandidates(Number(ledgerId))).data.data) } catch (e) { toast.error(getError(e)) } }
  // only entries of the same amount and direction can clear a line
  const fits = (l: any, e: any) => Math.abs((l.debit > 0 ? e.credit : e.debit) - (l.debit > 0 ? l.debit : l.credit)) < 0.01
  const c = data?.counts ?? {}

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-end gap-3">
        <div className="w-64"><Select label="Bank account" value={ledgerId} onChange={e => setLedgerId(e.target.value)} options={banks.map(b => ({ value: String(b.id), label: b.name }))} /></div>
        {canManage && <>
          <input ref={file} type="file" accept=".csv,.txt" className="hidden" onChange={e => upload(e.target.files?.[0])} />
          <Button onClick={() => file.current?.click()} loading={busy} disabled={!ledgerId}>⬆ Import statement (CSV)</Button>
          <Button variant="secondary" onClick={() => run(() => accountsApi.bankSuggest(Number(ledgerId)))} disabled={!ledgerId || busy}>Find matches again</Button>
          {(c.suggested ?? 0) > 0 && <Button variant="secondary" onClick={() => run(() => accountsApi.bankAccept(Number(ledgerId)))} disabled={busy}>✓ Accept all {c.suggested} suggestions</Button>}
        </>}
      </div>
      <p className="text-xs text-gray-500">Export the statement from net banking as CSV. It needs a header row with Date, Narration/Description, Debit/Withdrawal and Credit/Deposit (or one Amount column). Accepting a match marks the book entry as cleared on the bank's date — see Reports → Bank reconciliation.</p>
      <SubTabs value={tab} onChange={setTab} tabs={[['suggested', `Suggested (${c.suggested ?? 0})`], ['unmatched', `Unmatched (${c.unmatched ?? 0})`], ['matched', `Matched (${c.matched ?? 0})`], ['ignored', `Ignored (${c.ignored ?? 0})`]]} />

      {!data ? <TableSkeleton rows={5} cols={6} /> : data.lines.length === 0 ? <EmptyState icon="🏦" title={tab === 'suggested' ? 'No suggestions' : `No ${tab} lines`} /> : (
        <div className="card overflow-x-auto"><table className="table">
          <thead><tr><th>Date</th><th>Statement</th><th className="text-right">Out</th><th className="text-right">In</th><th>Book entry</th><th /></tr></thead>
          <tbody>{data.lines.map(l => (
            <tr key={l.id}>
              <td className="whitespace-nowrap">{l.line_date}</td>
              <td className="max-w-xs"><div className="truncate" title={l.description}>{l.description || '—'}</div>{l.reference && <div className="text-xs text-gray-400 font-mono">{l.reference}</div>}</td>
              <td className="text-right">{l.debit ? inr(l.debit) : ''}</td><td className="text-right">{l.credit ? inr(l.credit) : ''}</td>
              <td className="text-xs">{l.entry ? <><span className={`px-1.5 py-0.5 rounded-full ${TONE[l.status]}`}>{l.status}</span> <span className="font-medium">{l.entry.number}</span> · {l.entry.date}{l.entry.narration ? <div className="text-gray-400 truncate max-w-[200px]">{l.entry.narration}</div> : null}</> : <span className={`px-1.5 py-0.5 rounded-full ${TONE[l.status]}`}>{l.status}</span>}</td>
              <td className="text-right whitespace-nowrap">{canManage && <>
                {l.status === 'suggested' && <Button size="sm" onClick={() => run(() => accountsApi.bankAccept(Number(ledgerId), [l.id]))}>Accept</Button>}{' '}
                {(l.status === 'suggested' || l.status === 'matched') && <Button size="sm" variant="secondary" onClick={() => run(() => accountsApi.bankUnmatch(l.id))}>Un-match</Button>}
                {l.status === 'unmatched' && <><Button size="sm" onClick={() => openPick(l)}>Match…</Button>{' '}<Button size="sm" variant="secondary" onClick={() => run(() => accountsApi.bankIgnore(l.id))}>Ignore</Button></>}
                {l.status === 'ignored' && <Button size="sm" variant="secondary" onClick={() => run(() => accountsApi.bankIgnore(l.id, false))}>Restore</Button>}
              </>}</td>
            </tr>))}</tbody></table></div>
      )}

      <Modal open={!!picking} onClose={() => setPicking(null)} title="Match to a book entry" size="lg">
        {picking && (
          <div className="space-y-2">
            <p className="text-sm text-gray-600">{picking.line_date} · {picking.description} · <b>{picking.debit ? `out ${inr(picking.debit)}` : `in ${inr(picking.credit)}`}</b></p>
            <div className="max-h-80 overflow-y-auto divide-y divide-gray-100 border border-gray-200 rounded-lg">
              {cands.filter(e => fits(picking, e)).length === 0 ? <p className="p-4 text-sm text-gray-400">No uncleared entry of the same amount. Record the transaction in Vouchers first, then “Find matches again”.</p> :
                cands.filter(e => fits(picking, e)).map(e => (
                  <div key={e.id} className="p-3 flex items-center justify-between gap-3 text-sm">
                    <div><div className="font-medium">{e.number} <span className="text-gray-400 font-normal">· {e.type} · {e.date}</span></div><div className="text-xs text-gray-400">{e.narration || e.reference_no || ''}</div></div>
                    <Button size="sm" onClick={async () => { await run(() => accountsApi.bankMatch(picking.id, e.id)); setPicking(null) }}>Match</Button>
                  </div>))}
            </div>
          </div>
        )}
      </Modal>
    </div>
  )
}

/** /accounts/bank-import */
export default function BankImportPage() {
  return <AccountsPageFrame path="bank-import"><BankImportView /></AccountsPageFrame>
}
