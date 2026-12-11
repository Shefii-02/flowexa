/** Downloads rows as a CSV file (opens in Excel). `rows` is an array of arrays, first row = headers. */
export function exportCsv(filename: string, rows: (string | number | null | undefined)[][]) {
  const esc = (v: unknown) => { const s = v == null ? '' : String(v); return /[",\n]/.test(s) ? `"${s.replace(/"/g, '""')}"` : s }
  const blob = new Blob(['﻿' + rows.map(r => r.map(esc).join(',')).join('\n')], { type: 'text/csv;charset=utf-8' })
  const a = document.createElement('a')
  a.href = URL.createObjectURL(blob); a.download = filename.endsWith('.csv') ? filename : `${filename}.csv`
  document.body.appendChild(a); a.click(); a.remove(); setTimeout(() => URL.revokeObjectURL(a.href), 1000)
}

/** Downloads rows as a real .xlsx (bold header, numbers kept as numbers). `rows[0]` is the header; a last row starting with "Total" is bold too. */
export async function exportXlsx(filename: string, rows: (string | number | null | undefined)[][], sheet = 'Sheet1') {
  const { default: writeXlsxFile } = await import('write-excel-file/browser')
  const lastTotal = String(rows[rows.length - 1]?.[0] ?? '') === 'Total'
  const data = rows.map((r, i) => r.map(v => {
    const bold = i === 0 || (lastTotal && i === rows.length - 1) ? { fontWeight: 'bold' as const } : {}
    if (v === null || v === undefined || v === '') return bold.fontWeight ? { value: '', ...bold } : null
    return typeof v === 'number' ? { value: v, type: Number, ...bold } : { value: String(v), ...bold }
  }))
  await writeXlsxFile(data as any, { sheet }).toFile(filename.endsWith('.xlsx') ? filename : `${filename}.xlsx`)
}

