import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { ComposedChart, Bar, Line, BarChart, XAxis, YAxis, CartesianGrid, Tooltip, ResponsiveContainer, Legend } from 'recharts'
import { api } from '@/api/client'
import { Spinner } from '@/components/ui'

// Finance Home: the money picture — income, expenses, profit, cash & bank, receivables, payables, GST — then what needs action and the charts / tables behind it.
// Receivables and payables are the open invoices / bills, the same totals as the Receivable and Payable pages.
type Bucket = { key: string; label: string; amount: number }
type Home = {
  period: string; from: string; to: string
  kpis: { cash: number; bank: number; receivable: number; receivable_overdue: number; open_invoices: number; receivable_advances: number; payable: number; payable_overdue: number; open_bills: number
    income: number; expense: number; profit: number; gst_payable: number; change: { income: number | null; expense: number | null; profit: number | null } }
  needs: { key: string; text: string; to: string; tone: 'amber' | 'red' }[]
  gst_due: { return: string; date: string; days: number } | null
  chart: { month: string; income: number; expense: number }[]
  cash_flow: { month: string; in: number; out: number }[]
  ageing: Bucket[]; ageing_payable: Bucket[]
  expenses_by_category: { name: string; amount: number }[]
  top_customers: { name: string; due: number; overdue: number; invoices: number }[]
  top_suppliers: { name: string; due: number; overdue: number; invoices: number }[]
  latest_vouchers: { id: number; type: string; number: string; date: string; total: number; party: string | null; narration: string | null }[]
  accounts: { id: number; name: string; kind: 'cash' | 'bank'; balance: number; last_reconciled: string | null }[]
  can_payroll: boolean
  payroll: { period: string; status: string; net: number; paid_on: string | null } | null
  petty_cash: { balance: number; float_limit: number; low: boolean; replenish_needed: number } | null
}
const inr = (n: number | null | undefined) => '₹' + Math.round(n ?? 0).toLocaleString('en-IN')
const PERIODS = [['month', 'This month'], ['last_month', 'Last month'], ['quarter', 'Quarter'], ['fy', 'This FY'], ['custom', 'Custom']] as const
const BUCKET_COLORS: Record<string, string> = { current: '#16a34a', d1_30: '#facc15', d31_60: '#f59e0b', d61_90: '#ea580c', d90p: '#dc2626' }
const day = (iso: string) => new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short' })
const Card = ({ title, children, action }: { title: string; children: React.ReactNode; action?: React.ReactNode }) => (
  <div className="bg-white border border-gray-200 rounded-xl p-4"><div className="flex items-center justify-between mb-3"><h3 className="text-sm font-semibold text-gray-800">{title}</h3>{action}</div>{children}</div>)
const Change = ({ pct, lowerIsBetter }: { pct: number | null | undefined; lowerIsBetter?: boolean }) => {
  if (pct == null) return null
  const good = lowerIsBetter ? pct <= 0 : pct >= 0
  return <span className={`text-xs font-medium ${pct === 0 ? 'text-gray-500' : good ? 'text-green-600' : 'text-red-600'}`}>{pct >= 0 ? '▲' : '▼'} {Math.abs(pct)}% <span className="text-gray-400 font-normal">vs previous</span></span>
}
const Kpi = ({ label, value, tone = 'text-gray-900', children, to }: { label: string; value: string; tone?: string; children?: React.ReactNode; to?: () => void }) => (
  <button onClick={to} disabled={!to} className="bg-white border border-gray-200 rounded-xl p-4 text-left enabled:hover:border-indigo-200"><p className="text-xs text-gray-500">{label}</p><p className={`text-2xl font-semibold mt-1 ${tone}`}>{value}</p><div className="mt-0.5 text-xs text-gray-400 space-y-0.5">{children}</div></button>)
const Top = ({ rows, empty }: { rows: Home['top_customers']; empty: string }) => rows.length === 0 ? <p className="text-sm text-gray-500">{empty}</p> : (
  <table className="w-full text-xs"><thead className="text-gray-500"><tr><th className="text-left font-medium">Name</th><th className="text-right font-medium">Due</th><th className="text-right font-medium">Overdue</th></tr></thead>
    <tbody>{rows.map(c => <tr key={c.name} className="border-t border-gray-50"><td className="py-1.5">{c.name} <span className="text-gray-400">· {c.invoices}</span></td><td className="text-right">{inr(c.due)}</td><td className={`text-right ${c.overdue ? 'text-red-600' : 'text-gray-300'}`}>{c.overdue ? inr(c.overdue) : '—'}</td></tr>)}</tbody></table>)

export default function AccountsHome() {
  const nav = useNavigate()
  const [period, setPeriod] = useState('month')
  const [range, setRange] = useState({ from: '', to: '' })
  const [d, setD] = useState<Home | null>(null)
  const [err, setErr] = useState(false)
  useEffect(() => {
    if (period === 'custom' && (!range.from || !range.to)) return
    let off = false; setErr(false)
    api.get('/accounts/home', { params: { period, ...(period === 'custom' ? range : {}) } }).then(r => { if (!off) setD(r.data) }).catch(() => { if (!off) setErr(true) })
    return () => { off = true }
  }, [period, range])

  if (err) return <div className="p-8 text-sm text-gray-500">Couldn't load Finance Home — it needs accounts access.</div>
  if (!d) return <div className="flex justify-center py-20"><Spinner /></div>
  const k = d.kpis, mon = (m: string) => new Date(m + '-01').toLocaleDateString(undefined, { month: 'short', year: '2-digit' })
  const series = d.chart.map(c => ({ ...c, label: mon(c.month), profit: Math.round((c.income - c.expense) * 100) / 100 }))
  const flow = d.cash_flow.map(c => ({ ...c, label: mon(c.month) }))
  const ageing = [{ name: 'Receivable', ...Object.fromEntries(d.ageing.map(a => [a.key, a.amount])) }, { name: 'Payable', ...Object.fromEntries(d.ageing_payable.map(a => [a.key, a.amount])) }]
  const maxCat = Math.max(1, ...d.expenses_by_category.map(c => c.amount))
  const loss = k.profit < 0

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center gap-2">
        <h1 className="text-lg font-semibold text-gray-900 mr-2">Finance Home</h1>
        <div className="flex rounded-lg border border-gray-200 overflow-hidden text-xs">{PERIODS.map(([v, l]) => <button key={v} onClick={() => setPeriod(v)} className={`px-3 py-1.5 ${period === v ? 'bg-indigo-600 text-white' : 'bg-white text-gray-600 hover:bg-gray-50'}`}>{l}</button>)}</div>
        {period === 'custom' && <><input type="date" value={range.from} onChange={e => setRange(r => ({ ...r, from: e.target.value }))} className="text-sm border border-gray-200 rounded-lg px-2 py-1" /><span className="text-gray-400">–</span><input type="date" value={range.to} onChange={e => setRange(r => ({ ...r, to: e.target.value }))} className="text-sm border border-gray-200 rounded-lg px-2 py-1" /></>}
        <span className="text-xs text-gray-400">{day(d.from)} – {new Date(d.to).toLocaleDateString(undefined, { day: 'numeric', month: 'short', year: 'numeric' })}</span>
      </div>

      <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
        <Kpi label="💰 Income" value={inr(k.income)} tone="text-green-600" to={() => nav('/accounts/reports')}><Change pct={k.change.income} /></Kpi>
        <Kpi label="💸 Expenses" value={inr(k.expense)} tone="text-red-600" to={() => nav('/accounts/reports')}><Change pct={k.change.expense} lowerIsBetter /></Kpi>
        <Kpi label={loss ? '📉 Net loss' : '📈 Net profit'} value={inr(Math.abs(k.profit))} tone={loss ? 'text-red-600' : 'text-green-600'} to={() => nav('/accounts/reports')}><Change pct={k.change.profit} /></Kpi>
        <Kpi label="🏦 Cash + bank" value={inr(k.cash + k.bank)} to={() => nav('/accounts/bank-import')}><span>cash {inr(k.cash)} · bank {inr(k.bank)}</span></Kpi>
        <Kpi label="📥 Receivables" value={inr(k.receivable)} tone="text-blue-600" to={() => nav('/accounts/payments/receivable')}>
          <span>{k.open_invoices} open invoices</span>{k.receivable_overdue > 0 && <span className="block text-red-600 font-medium">{inr(k.receivable_overdue)} overdue</span>}{k.receivable_advances > 0 && <span className="block">{inr(k.receivable_advances)} advances received</span>}</Kpi>
        <Kpi label="📤 Payables" value={inr(k.payable)} tone="text-orange-600" to={() => nav('/accounts/payments/payable')}>
          <span>{k.open_bills} open bills</span>{k.payable_overdue > 0 && <span className="block text-red-600 font-medium">{inr(k.payable_overdue)} overdue</span>}</Kpi>
        <Kpi label="🏛️ GST payable" value={inr(k.gst_payable)} to={() => nav('/accounts/gst')}><span>{d.gst_due ? `${d.gst_due.return} due ${day(d.gst_due.date)}` : 'output − input credit'}</span></Kpi>
      </div>

      <div className="grid lg:grid-cols-5 gap-3">
        <div className="lg:col-span-2">
          <Card title="Needs action">
            {d.needs.length === 0 ? <p className="text-sm text-green-700">✓ Nothing needs action.</p> : (
              <ul className="space-y-1.5">{d.needs.map(n => <li key={n.key}><button onClick={() => nav(n.to)} className="w-full flex items-center gap-2 text-left text-sm text-gray-700 hover:text-indigo-700"><span className={`w-2 h-2 rounded-full shrink-0 ${n.tone === 'red' ? 'bg-red-500' : 'bg-amber-400'}`} /><span className="flex-1">{n.text}</span><span className="text-gray-300">›</span></button></li>)}</ul>)}
          </Card>
        </div>
        <div className="lg:col-span-3">
          <Card title="Income vs expense">
            {series.length === 0 ? <p className="text-sm text-gray-500 py-12 text-center">No income or expense booked in this period.</p> : (
              <ResponsiveContainer width="100%" height={220}>
                <ComposedChart data={series}><CartesianGrid strokeDasharray="3 3" vertical={false} /><XAxis dataKey="label" tick={{ fontSize: 11 }} /><YAxis tick={{ fontSize: 10 }} tickFormatter={(v: number) => Math.abs(v) >= 1000 ? `${Math.round(v / 1000)}k` : String(v)} /><Tooltip formatter={(v: number) => inr(v)} /><Legend wrapperStyle={{ fontSize: 11 }} />
                  <Bar dataKey="income" fill="#16a34a" name="Income" /><Bar dataKey="expense" fill="#f87171" name="Expense" /><Line dataKey="profit" stroke="#4f46e5" strokeWidth={2} dot={false} name="Profit" /></ComposedChart>
              </ResponsiveContainer>)}
          </Card>
        </div>
      </div>

      <div className="grid lg:grid-cols-2 gap-3">
        <Card title="Cash flow — money in vs out">
          {flow.length === 0 ? <p className="text-sm text-gray-500 py-12 text-center">No cash or bank movement in this period.</p> : (
            <ResponsiveContainer width="100%" height={200}>
              <BarChart data={flow}><CartesianGrid strokeDasharray="3 3" vertical={false} /><XAxis dataKey="label" tick={{ fontSize: 11 }} /><YAxis tick={{ fontSize: 10 }} tickFormatter={(v: number) => v >= 1000 ? `${Math.round(v / 1000)}k` : String(v)} /><Tooltip formatter={(v: number) => inr(v)} /><Legend wrapperStyle={{ fontSize: 11 }} />
                <Bar dataKey="in" fill="#0ea5e9" name="Money in" /><Bar dataKey="out" fill="#f97316" name="Money out" /></BarChart>
            </ResponsiveContainer>)}
        </Card>
        <Card title="Receivable and payable ageing">
          {[...d.ageing, ...d.ageing_payable].every(a => a.amount === 0) ? <p className="text-sm text-gray-500 py-12 text-center">No open invoices or bills.</p> : (
            <ResponsiveContainer width="100%" height={200}>
              <BarChart data={ageing} layout="vertical"><CartesianGrid strokeDasharray="3 3" horizontal={false} /><XAxis type="number" tick={{ fontSize: 10 }} tickFormatter={(v: number) => v >= 1000 ? `${Math.round(v / 1000)}k` : String(v)} /><YAxis type="category" dataKey="name" tick={{ fontSize: 11 }} width={70} /><Tooltip formatter={(v: number) => inr(v)} /><Legend wrapperStyle={{ fontSize: 11 }} />
                {d.ageing.map(a => <Bar key={a.key} dataKey={a.key} stackId="a" name={a.label} fill={BUCKET_COLORS[a.key]} />)}</BarChart>
            </ResponsiveContainer>)}
        </Card>
      </div>

      <div className="grid lg:grid-cols-3 gap-3">
        <Card title="Expense breakdown">
          {d.expenses_by_category.length === 0 ? <p className="text-sm text-gray-500">No expenses in this period.</p> : (
            <div className="space-y-2">{d.expenses_by_category.map(c => <div key={c.name} className="text-xs"><div className="flex justify-between"><span className="text-gray-700">{c.name}</span><span className="text-gray-500">{inr(c.amount)}</span></div><div className="h-1.5 bg-gray-100 rounded mt-1"><div className="h-1.5 rounded bg-red-400" style={{ width: `${c.amount / maxCat * 100}%` }} /></div></div>)}</div>)}
        </Card>
        <Card title="Top 5 customers by amount due" action={<button onClick={() => nav('/accounts/payments/receivable-ageing')} className="text-xs text-indigo-600 hover:underline">Ageing →</button>}><Top rows={d.top_customers} empty="Nobody owes you anything." /></Card>
        <Card title="Top 5 suppliers to pay" action={<button onClick={() => nav('/accounts/payments/payable-ageing')} className="text-xs text-indigo-600 hover:underline">Ageing →</button>}><Top rows={d.top_suppliers} empty="You owe no supplier anything." /></Card>
      </div>

      <div className="grid lg:grid-cols-3 gap-3">
        <div className="lg:col-span-2">
          <Card title="Latest vouchers" action={<button onClick={() => nav('/accounts/vouchers')} className="text-xs text-indigo-600 hover:underline">All vouchers →</button>}>
            {d.latest_vouchers.length === 0 ? <p className="text-sm text-gray-500">No vouchers yet.</p> : (
              <table className="w-full text-xs"><tbody>{d.latest_vouchers.map(v => <tr key={v.id} onClick={() => nav('/accounts/vouchers')} className="border-t border-gray-50 first:border-0 cursor-pointer hover:bg-gray-50"><td className="py-1.5 text-gray-400 whitespace-nowrap">{day(v.date)}</td><td className="px-2"><span className="px-1.5 py-0.5 rounded bg-gray-100 text-gray-600 capitalize">{v.type.replace('_', ' ')}</span> {v.number}</td><td className="text-gray-600 truncate max-w-[180px]">{v.party ?? v.narration ?? ''}</td><td className="text-right">{inr(v.total)}</td></tr>)}</tbody></table>)}
          </Card>
        </div>
        <div className="space-y-3">
          <Card title="Bank & cash accounts">
            {d.accounts.length === 0 ? <p className="text-sm text-gray-500">No bank or cash accounts.</p> : <ul className="space-y-1.5">{d.accounts.map(a => <li key={a.id} className="flex justify-between text-xs"><span className="text-gray-700">{a.kind === 'bank' ? '🏦' : '💵'} {a.name}{a.kind === 'bank' && <span className="block text-[10px] text-gray-400">{a.last_reconciled ? `reconciled to ${day(a.last_reconciled)}` : 'never reconciled'}</span>}</span><span className="font-medium text-gray-900">{inr(a.balance)}</span></li>)}</ul>}
          </Card>
          {d.can_payroll && <Card title="Payroll" action={<button onClick={() => nav('/accounts/payroll/runs')} className="text-xs text-indigo-600 hover:underline">Payroll →</button>}>
            {!d.payroll ? <p className="text-sm text-gray-500">No payroll run yet.</p> : (
              <div className="text-sm"><p className="text-gray-900 font-medium">{new Date(d.payroll.period + '-01').toLocaleDateString(undefined, { month: 'long', year: 'numeric' })} · {inr(d.payroll.net)}</p>
                <p className={`text-xs mt-0.5 ${['posted', 'paid'].includes(d.payroll.status) ? 'text-green-700' : 'text-amber-700'}`}>{d.payroll.status === 'paid' ? 'Posted and paid' : d.payroll.status === 'posted' ? 'Posted to the books — not paid yet' : `Not posted to the books yet (${d.payroll.status})`}</p></div>)}

          </Card>}
          {d.petty_cash && <Card title="Petty cash" action={<button onClick={() => nav('/accounts/petty-cash')} className="text-xs text-indigo-600 hover:underline">Petty cash →</button>}><p className="text-sm text-gray-900 font-medium">{inr(d.petty_cash.balance)} in hand{d.petty_cash.float_limit > 0 ? ` of ${inr(d.petty_cash.float_limit)} float` : ''}</p>{d.petty_cash.low && <p className="text-xs text-amber-700 mt-0.5">Running low — top up {inr(d.petty_cash.replenish_needed)}</p>}</Card>}
        </div>
      </div>

      <div className="flex flex-wrap gap-2">
        {([['/accounts/sales/invoices', '🧾 New invoice'], ['/accounts/vouchers', '➕ New voucher'], ['/accounts/payments/receivable', '📥 Record receipt'], ['/accounts/bank-import', '🏦 Import bank statement'], ['/accounts/reports', '📑 Reports'], ['/accounts/gst', '🏛️ GST']] as const).map(([to, l]) => (
          <button key={l} onClick={() => nav(to)} className="px-3 py-2 rounded-lg bg-white border border-gray-200 text-sm text-gray-700 hover:bg-gray-50">{l}</button>))}
      </div>
    </div>
  )
}
