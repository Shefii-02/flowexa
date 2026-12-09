import { useEffect, useState } from 'react'
import { accountsApi } from '@/api'
import { Button, EmptyState, Skeleton } from '@/components/ui'
import { getError } from '@/utils'
import toast from 'react-hot-toast'
import { inr, MONTHS, RangePicker, Stat, SubTabs, useCanManage, useRange } from '../shared'
import AccountsPageFrame from '../components/AccountsPageFrame'

/** Budget vs actual report for any period. */
function Report() {
  const [range, setRange] = useRange()
  const [d, setD] = useState<any>(null)
  useEffect(() => { setD(null); accountsApi.budgetReport(range).then(r => setD(r.data)).catch(e => toast.error(getError(e))) }, [range])
  const sec = (nature: string, title: string) => {
    const rows = (d?.rows ?? []).filter((r: any) => r.nature === nature)
    if (!rows.length) return null
    return (
      <div className="card overflow-x-auto"><div className="card-header"><h3 className="text-sm font-semibold">{title}</h3></div>
        <table className="table"><thead><tr><th>Account</th><th className="text-right">Budget</th><th className="text-right">Actual</th><th className="text-right">Variance</th><th className="text-right">%</th><th>Used</th></tr></thead>
          <tbody>{rows.map((r: any) => {
            const used = r.budget > 0 ? Math.min(100, r.actual / r.budget * 100) : 0
            return (
              <tr key={r.ledger_id}><td>{r.name}{r.unbudgeted && <span className="ml-2 text-[11px] text-amber-600">no budget</span>}</td>
                <td className="text-right">{inr(r.budget)}</td><td className="text-right">{inr(r.actual)}</td>
                <td className={`text-right font-medium ${r.variance === 0 ? '' : r.favourable ? 'text-green-600' : 'text-red-600'}`}>{r.variance > 0 ? '+' : ''}{inr(r.variance)}</td>
                <td className="text-right text-xs">{r.variance_pct == null ? '—' : `${r.variance_pct}%`}</td>
                <td className="w-32"><div className="h-1.5 rounded bg-gray-100"><div className={`h-full rounded ${r.nature === 'expense' && r.actual > r.budget ? 'bg-red-500' : 'bg-brand-500'}`} style={{ width: `${used}%` }} /></div></td></tr>)
          })}</tbody></table></div>)
  }
  const t = d?.totals
  return (
    <div className="space-y-3">
      <RangePicker range={range} onChange={setRange} />
      {!d ? <Skeleton className="h-40 w-full" /> : d.rows.length === 0 ? <EmptyState icon="🎯" title="No budget or activity in this period" /> : <>
        <div className="grid grid-cols-2 md:grid-cols-3 gap-3">
          <Stat label="Income: actual vs budget" value={inr(t.income.actual)} sub={`budget ${inr(t.income.budget)}`} />
          <Stat label="Expenses: actual vs budget" value={inr(t.expense.actual)} sub={`budget ${inr(t.expense.budget)}`} tone={t.expense.budget > 0 && t.expense.actual > t.expense.budget ? 'text-red-600' : ''} />
          <Stat label="Net: actual vs budget" value={inr(t.net.actual)} sub={`budget ${inr(t.net.budget)}`} tone={t.net.actual >= t.net.budget ? 'text-green-600' : 'text-red-600'} />
        </div>
        {sec('income', 'Income')}{sec('expense', 'Expenses')}
        <p className="text-[11px] text-gray-400">A month's budget counts when the month starts inside the period. Green = better than budget (more income, less spend), red = worse.</p>
      </>}
    </div>
  )
}

/** The 12-month budget grid for a financial year. */
function Setup() {
  const canManage = useCanManage()
  const [fy, setFy] = useState<string>('')   // FY start date; '' = current
  const [d, setD] = useState<any>(null)
  const [rows, setRows] = useState<Record<number, string[]>>({})
  const [saving, setSaving] = useState(false)
  const [q, setQ] = useState('')
  useEffect(() => {
    setD(null)
    accountsApi.budgets(fy ? { from: fy } : {}).then(r => {
      setD(r.data); setRows(Object.fromEntries(r.data.rows.map((x: any) => [x.ledger_id, x.amounts.map((a: number) => (a ? String(a) : ''))])))
      if (!fy) setFy(r.data.from)
    }).catch(e => toast.error(getError(e)))
  }, [fy])
  const set = (id: number, i: number, v: string) => setRows(r => ({ ...r, [id]: r[id].map((x, j) => (j === i ? v : x)) }))
  const fill = (id: number) => setRows(r => ({ ...r, [id]: r[id].map(() => r[id].find(x => x) ?? '') }))   // first filled month → every month
  const save = async () => {
    setSaving(true)
    try {
      await accountsApi.saveBudgets({ from: d.from, rows: d.rows.map((x: any) => ({ ledger_id: x.ledger_id, amounts: rows[x.ledger_id].map(v => Number(v) || 0) })) })
      toast.success('Budget saved')
    } catch (e) { toast.error(getError(e)) } finally { setSaving(false) }
  }
  const shift = (n: number) => { const y = Number(d.from.slice(0, 4)) + n; setFy(`${y}${d.from.slice(4)}`) }
  if (!d) return <Skeleton className="h-40 w-full" />
  const mlabels = d.months.map((m: string) => MONTHS[Number(m.slice(5, 7)) - 1])
  const list = d.rows.filter((r: any) => !q || r.name.toLowerCase().includes(q.toLowerCase()))
  const total = (id: number) => (rows[id] ?? []).reduce((s, v) => s + (Number(v) || 0), 0)
  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center gap-3">
        <Button variant="secondary" size="sm" onClick={() => shift(-1)}>‹</Button>
        <b className="text-sm">FY {d.from.slice(0, 4)}–{String(Number(d.from.slice(0, 4)) + 1).slice(2)} <span className="text-gray-400 font-normal">({mlabels[0]} → {mlabels[11]})</span></b>
        <Button variant="secondary" size="sm" onClick={() => shift(1)}>›</Button>
        <input className="input w-48" placeholder="Search account…" value={q} onChange={e => setQ(e.target.value)} />
        {canManage && <Button onClick={save} loading={saving}>Save budget</Button>}
      </div>
      <p className="text-xs text-gray-500">Enter the planned amount per month for each income and expense account (leave blank for none). “Fill year” copies the first month to all twelve.</p>
      <div className="card overflow-x-auto"><table className="table text-xs">
        <thead><tr><th className="min-w-[160px]">Account</th>{mlabels.map((m: string, i: number) => <th key={i} className="text-right">{m}</th>)}<th className="text-right">Year</th><th /></tr></thead>
        <tbody>{list.map((r: any, idx: number) => (
          <tr key={r.ledger_id}>
            <td className="whitespace-nowrap">{(idx === 0 || list[idx - 1].nature !== r.nature) && <div className="text-[10px] uppercase text-gray-400">{r.nature === 'income' ? 'Income' : 'Expense'}</div>}{r.name}</td>
            {rows[r.ledger_id]?.map((v, i) => <td key={i}><input type="number" min={0} disabled={!canManage} className="w-20 border border-gray-200 rounded px-1 py-0.5 text-right" value={v} onChange={e => set(r.ledger_id, i, e.target.value)} /></td>)}
            <td className="text-right font-medium">{inr(total(r.ledger_id))}</td>
            <td>{canManage && <button className="text-brand-600 hover:underline" onClick={() => fill(r.ledger_id)}>Fill year</button>}</td>
          </tr>))}</tbody></table></div>
    </div>
  )
}

/** /accounts/budgets */
export default function BudgetsPage() {
  const [tab, setTab] = useState('report')
  return (
    <AccountsPageFrame path="budgets">
      <SubTabs value={tab} onChange={setTab} tabs={[['report', 'Budget vs actual'], ['setup', 'Set budget']]} />
      {tab === 'report' ? <Report /> : <Setup />}
    </AccountsPageFrame>
  )
}
