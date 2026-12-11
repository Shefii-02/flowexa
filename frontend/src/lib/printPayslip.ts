type Line = { label: string; amount: number }
export type PayslipData = {
  company?: string; name?: string; period: string
  present_days: number; paid_leave_days: number; unpaid_leave_days: number; absent_days: number; worked_hours: number; overtime_hours: number
  base_pay: number; overtime_pay: number; incentive_pay: number; allowances: number; deductions: number; gross_pay: number; net_pay: number
  adjustments?: Line[] | null
}
const rs = (n: number) => '₹' + (Number(n) || 0).toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 })
const esc = (s: string) => s.replace(/[&<>"]/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]!))

/** Opens a clean, print-ready payslip — "Save as PDF" in the print dialog downloads it. */
export function printPayslip(p: PayslipData) {
  const month = new Date(`${p.period}-01T00:00:00`).toLocaleDateString('en-IN', { month: 'long', year: 'numeric' })
  const row = (l: string, v: string) => `<tr><td>${esc(l)}</td><td class="r">${v}</td></tr>`
  const adj = (p.adjustments ?? []).map(a => row(a.label, rs(a.amount))).join('')
  const w = window.open('', '_blank', 'width=760,height=900')
  if (!w) return
  w.document.write(`<!doctype html><title>Payslip ${esc(month)}</title><style>body{font:14px system-ui,sans-serif;margin:32px;color:#111}h1{font-size:20px;margin:0}table{width:100%;border-collapse:collapse;margin-top:16px}td{padding:6px 8px;border-bottom:1px solid #e5e7eb}.r{text-align:right}.t td{font-weight:700;border-top:2px solid #111}.m{color:#6b7280}</style>
<h1>${esc(p.company ?? 'Payslip')}</h1><p class="m">Payslip for ${esc(month)}${p.name ? ' · ' + esc(p.name) : ''}</p>
<table>${row('Days present', String(p.present_days))}${row('Paid leave / unpaid leave / absent', `${p.paid_leave_days} / ${p.unpaid_leave_days} / ${p.absent_days}`)}${row('Hours worked / overtime', `${p.worked_hours} / ${p.overtime_hours}`)}</table>
<table>${row('Base pay', rs(p.base_pay))}${row('Overtime', rs(p.overtime_pay))}${row('Incentives', rs(p.incentive_pay))}${row('Allowances', rs(p.allowances))}${adj}<tr class="t"><td>Gross pay</td><td class="r">${rs(p.gross_pay)}</td></tr>${row('Deductions (PF / ESI / PT / loans / other)', '− ' + rs(p.deductions))}<tr class="t"><td>Net pay</td><td class="r">${rs(p.net_pay)}</td></tr></table>
<script>window.onload=()=>window.print()</script>`)
  w.document.close()
}
