// Sales Tracker settings (company admin): build templates from preset columns, an industry pack and custom fields; set each month's template and targets.
import { useCallback, useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { salesTrackerApi, type TrackerColumn, type TrackerTemplate } from '@/api'
import { Badge, Button, ConfirmModal, Spinner } from '@/components/ui'
import { usePermission } from '@/store'
import { cn, getError } from '@/utils'
import MonthlyTargetsTab from './MonthlyTargetsTab'

type Row = TrackerColumn & { included: boolean }
type Custom = { id: number; label: string; type: string; total: string }
type Catalogue = { presets: TrackerColumn[]; industries: Record<string, { label: string; columns: TrackerColumn[] }> }

const CUSTOM_TYPES = ['text', 'number', 'money', 'date', 'phone']
const TOTALS = [['none', 'No total'], ['sum', 'Sum'], ['count', 'Count'], ['avg', 'Average']] as const

/** The editable list: presets + the chosen industry's extras, the template's columns first (in its order), the rest unticked after them. */
function buildRows(cat: Catalogue, industry: string, tpl: TrackerTemplate | null): Row[] {
  const pool = [...cat.presets, ...(industry ? cat.industries[industry]?.columns ?? [] : [])]
  if (!tpl) return pool.map((c) => ({ ...c, included: c.preset }))
  const byKey = new Map(pool.map((c) => [c.key, c]))
  const inTpl = tpl.columns.filter((c) => byKey.has(c.key)).map((c) => ({ ...byKey.get(c.key)!, ...c, included: true }))
  const have = new Set(inTpl.map((c) => c.key))
  return [...inTpl, ...pool.filter((c) => !have.has(c.key)).map((c) => ({ ...c, included: false }))]
}

function TemplatesTab({ canManage }: { canManage: boolean }) {
  const [cat, setCat] = useState<Catalogue | null>(null)
  const [templates, setTemplates] = useState<TrackerTemplate[]>([])
  const [sel, setSel] = useState<number | 'new'>('new')
  const [name, setName] = useState('')
  const [industry, setIndustry] = useState('')
  const [rows, setRows] = useState<Row[]>([])
  const [custom, setCustom] = useState<Custom[]>([])
  const [busy, setBusy] = useState(false)
  const [del, setDel] = useState<TrackerTemplate | null>(null)
  const [google, setGoogle] = useState<{ available: boolean; reason: string | null; enabled: boolean; email: string | null } | null>(null)

  const load = useCallback(async () => {
    try {
      const [c, t] = await Promise.all([salesTrackerApi.catalogue(), salesTrackerApi.templates()])
      setCat(c.data); setTemplates(t.data.templates)
      if (canManage) salesTrackerApi.google().then((g) => setGoogle(g.data)).catch(() => {})
    } catch (e) { toast.error(getError(e)) }
  }, [canManage])
  useEffect(() => { void load() }, [load])

  const open = useCallback((id: number | 'new', c: Catalogue, list: TrackerTemplate[]) => {
    const tpl = id === 'new' ? null : list.find((t) => t.id === id) ?? null
    setSel(id); setName(tpl?.name ?? ''); const ind = tpl?.industry ?? ''; setIndustry(ind)
    setRows(buildRows(c, ind, tpl))
    setCustom((tpl?.columns ?? []).filter((x) => !x.preset && x.key.startsWith('cf_')).map((x, i) => ({ id: i, label: x.label, type: x.type, total: x.total })))
  }, [])
  useEffect(() => { if (cat && templates.length && sel === 'new' && !name && rows.length === 0) open(templates.find((t) => t.is_default)?.id ?? 'new', cat, templates); if (cat && !templates.length && rows.length === 0) open('new', cat, []) }, [cat, templates]) // eslint-disable-line react-hooks/exhaustive-deps

  const changeIndustry = (ind: string) => {
    if (!cat) return
    setIndustry(ind)
    setRows((cur) => {
      const kept = cur.filter((r) => r.preset)
      const extras = (ind ? cat.industries[ind]?.columns ?? [] : []).map((c) => ({ ...c, included: true }))
      return [...kept, ...extras]
    })
  }
  const patch = (key: string, p: Partial<Row>) => setRows((r) => r.map((x) => (x.key === key ? { ...x, ...p } : x)))
  const move = (i: number, by: number) => setRows((r) => { const n = [...r]; const j = i + by; if (j < 0 || j >= n.length) return r; [n[i], n[j]] = [n[j], n[i]]; return n })
  const included = useMemo(() => rows.filter((r) => r.included), [rows])

  const save = async () => {
    if (!name.trim()) { toast.error('Give the template a name'); return }
    const body = {
      name: name.trim(), industry: industry || null,
      columns: included.map((r) => ({ key: r.key, label: r.label, total: r.total, dup_key: r.dup_key })),
      custom: custom.filter((c) => c.label.trim()).map((c) => ({ label: c.label.trim(), type: c.type, total: c.total })),
    }
    setBusy(true)
    try {
      const r = sel === 'new' ? await salesTrackerApi.createTemplate(body) : await salesTrackerApi.updateTemplate(sel, body)
      toast.success(sel === 'new' ? 'Template created' : 'Template saved — it applies to months that have not started yet')
      const t = await salesTrackerApi.templates(); setTemplates(t.data.templates)
      if (cat) open(r.data.template.id, cat, t.data.templates)
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  if (!cat) return <div className="flex justify-center py-10"><Spinner /></div>
  const cell = 'input !py-1 !px-2 text-sm'
  return (
    <div className="grid gap-5 lg:grid-cols-[250px_1fr]">
      <div className="space-y-2 self-start">
        <div className="card divide-y divide-gray-100">
          {templates.map((t) => (
            <button key={t.id} onClick={() => open(t.id, cat, templates)} className={cn('flex w-full items-center justify-between gap-2 px-3 py-2.5 text-left text-sm', sel === t.id ? 'bg-brand-50' : 'hover:bg-gray-50')}>
              <span className="min-w-0"><span className="block truncate font-medium text-gray-900">{t.name}</span><span className="block text-xs text-gray-500">{t.industry ? cat.industries[t.industry]?.label : 'General'} · {t.columns.length} columns</span></span>
              {t.is_default && <Badge variant="green">Default</Badge>}
            </button>))}
        </div>
        <Button variant="secondary" className="w-full" onClick={() => open('new', cat, [])}>+ New template</Button>

        {canManage && google && (
          <div className="card space-y-1 p-3 text-sm">
            <p className="font-medium text-gray-800">📗 Google Sheets sync</p>
            <label className={cn('flex items-center gap-2', !google.available && 'text-gray-400')}>
              <input type="checkbox" disabled={!google.available && !google.enabled} checked={google.enabled}
                onChange={(e) => void salesTrackerApi.saveGoogle(e.target.checked).then(() => { toast.success(e.target.checked ? 'Sync on — new and changed entries are copied to a spreadsheet per month' : 'Sync off'); return load() }).catch((er) => toast.error(getError(er)))} />
              Copy every entry to Google Sheets</label>
            <p className="text-[11px] text-gray-500">{google.available ? `One spreadsheet per month in ${google.email ?? 'your Google account'}. One-way: edits made in Google are overwritten.` : google.reason}</p>
          </div>)}
      </div>

      <div className="card space-y-4 p-4">
        <div className="flex flex-wrap items-end gap-3">
          <label className="min-w-[14rem] flex-1 text-xs font-medium text-gray-600">Template name<input className="input mt-1 block w-full" value={name} onChange={(e) => setName(e.target.value)} placeholder="e.g. Admissions desk" /></label>
          <label className="text-xs font-medium text-gray-600">Industry (adds extra columns)
            <select className="select mt-1 block" value={industry} onChange={(e) => changeIndustry(e.target.value)}><option value="">General</option>{Object.entries(cat.industries).map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}</select></label>
        </div>

        <div>
          <p className="mb-1 text-sm font-semibold text-gray-800">Columns <span className="font-normal text-gray-400">({included.length} selected — tick to include, use ↑↓ to reorder)</span></p>
          <div className="overflow-x-auto rounded-xl border border-gray-200">
            <table className="min-w-full text-sm">
              <thead className="bg-gray-50 text-[11px] uppercase tracking-wide text-gray-500"><tr><th className="px-2 py-2" /><th className="px-2 py-2 text-left">Column</th><th className="px-2 py-2 text-left">Heading</th><th className="px-2 py-2 text-left">Footer total</th><th className="px-2 py-2">Decides duplicate</th><th /></tr></thead>
              <tbody>
                {rows.map((r, i) => (
                  <tr key={r.key} className={cn('border-t border-gray-100', !r.included && 'bg-gray-50/70 text-gray-400')}>
                    <td className="px-2 py-1.5"><input type="checkbox" checked={r.included} onChange={(e) => patch(r.key, { included: e.target.checked })} aria-label={`Include ${r.label}`} /></td>
                    <td className="px-2 py-1.5 whitespace-nowrap">{r.label}{r.computed && <span className="ml-1 text-[10px] text-gray-400">auto</span>}{!r.preset && <span className="ml-1 text-[10px] text-indigo-500">extra</span>}</td>
                    <td className="px-2 py-1.5"><input className={cell} value={r.label} disabled={!r.included} onChange={(e) => patch(r.key, { label: e.target.value })} /></td>
                    <td className="px-2 py-1.5"><select className={cn('select !w-auto !py-1 text-sm')} disabled={!r.included} value={r.total} onChange={(e) => patch(r.key, { total: e.target.value as Row['total'] })}>{TOTALS.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select></td>
                    <td className="px-2 py-1.5 text-center"><input type="checkbox" disabled={!r.included || r.computed} checked={r.dup_key && r.included} onChange={(e) => patch(r.key, { dup_key: e.target.checked })} aria-label={`${r.label} decides duplicate`} /></td>
                    <td className="px-2 py-1.5 whitespace-nowrap text-xs"><button className="px-1 text-gray-400 hover:text-gray-700" onClick={() => move(i, -1)} aria-label="Move up">↑</button><button className="px-1 text-gray-400 hover:text-gray-700" onClick={() => move(i, 1)} aria-label="Move down">↓</button></td>
                  </tr>))}
              </tbody>
            </table>
          </div>
          <p className="mt-1 text-[11px] text-gray-500">A sale is a duplicate when every ticked “decides duplicate” column matches another row in the same month — even if a different staff member entered it. Default: customer name + product + original cost.</p>
        </div>

        <div>
          <p className="mb-1 text-sm font-semibold text-gray-800">Custom fields</p>
          {custom.map((c) => (
            <div key={c.id} className="mb-2 flex flex-wrap items-center gap-2">
              <input className={cn(cell, 'w-48')} placeholder="Field name, e.g. Referral bonus" value={c.label} onChange={(e) => setCustom((x) => x.map((y) => y.id === c.id ? { ...y, label: e.target.value } : y))} />
              <select className="select !w-auto !py-1 text-sm" value={c.type} onChange={(e) => setCustom((x) => x.map((y) => y.id === c.id ? { ...y, type: e.target.value } : y))}>{CUSTOM_TYPES.map((t) => <option key={t}>{t}</option>)}</select>
              <select className="select !w-auto !py-1 text-sm" value={c.total} onChange={(e) => setCustom((x) => x.map((y) => y.id === c.id ? { ...y, total: e.target.value } : y))}>{TOTALS.map(([k, l]) => <option key={k} value={k}>{l}</option>)}</select>
              <button className="text-xs text-gray-400 hover:text-red-600" onClick={() => setCustom((x) => x.filter((y) => y.id !== c.id))}>Remove</button>
            </div>))}
          <Button size="sm" variant="secondary" onClick={() => setCustom((x) => [...x, { id: Date.now(), label: '', type: 'text', total: 'none' }])}>+ Add custom field</Button>
          <p className="mt-1 text-[11px] text-gray-500">Custom fields are added after the columns above.</p>
        </div>

        <div className="flex flex-wrap items-center gap-2 border-t border-gray-100 pt-3">
          <Button loading={busy} onClick={save}>{sel === 'new' ? 'Create template' : 'Save template'}</Button>
          {sel !== 'new' && templates.find((t) => t.id === sel) && !templates.find((t) => t.id === sel)!.is_default && <>
            <Button variant="secondary" disabled={busy} onClick={() => void salesTrackerApi.makeDefault(sel).then(() => { toast.success('Now the default template'); return load() }).catch((e) => toast.error(getError(e)))}>Make default</Button>
            <Button variant="ghost" disabled={busy} onClick={() => setDel(templates.find((t) => t.id === sel) ?? null)}>Delete</Button></>}
          <span className="text-[11px] text-gray-400">Months that already started keep their own layout.</span>
        </div>
      </div>

      <ConfirmModal open={!!del} title="Delete this template?" message="Months already using it keep their layout, but a template used by a month can not be deleted." confirmLabel="Delete" danger
        onConfirm={() => del && void salesTrackerApi.deleteTemplate(del.id).then(() => { toast.success('Template deleted'); setDel(null); setSel('new'); setRows([]); return load() }).catch((e) => { toast.error(getError(e)); setDel(null) })} onCancel={() => setDel(null)} />
    </div>
  )
}

export default function TemplateSettingsPage() {
  const canTemplates = usePermission('sales_tracker.templates')
  const canManage = usePermission('sales_tracker.manage')
  const [tab, setTab] = useState<'templates' | 'targets'>('templates')
  if (!canTemplates) return <div className="card p-6 text-sm text-gray-500">You do not have permission to manage Sales Tracker templates.</div>
  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div><h1 className="text-xl font-bold text-gray-900">Sales Tracker settings</h1><p className="text-sm text-gray-500">Design the sheet your sales team fills, and set each month’s targets.</p></div>
        <Link to="/sales-tracker" className="rounded-xl border border-gray-200 bg-white px-3 py-1.5 text-sm text-gray-700 hover:bg-gray-50">← Back to the tracker</Link>
      </div>
      <div className="flex gap-1 border-b border-gray-200">
        {([['templates', 'Templates'], ['targets', 'Monthly Sales Target']] as const).map(([k, l]) => (
          <button key={k} onClick={() => setTab(k)} className={cn('-mb-px border-b-2 px-3 py-2 text-sm', tab === k ? 'border-brand-600 font-medium text-brand-700' : 'border-transparent text-gray-500 hover:text-gray-800')}>{l}</button>))}
      </div>
      {tab === 'templates' ? <TemplatesTab canManage={canManage} /> : <MonthlyTargetsTab canManage={canManage} />}
    </div>
  )
}
