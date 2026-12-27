// /superadmin/app-layout — what ONE company shows in its mobile app and on its web menu, set per workspace. (This used to be the company admin's
// Settings → Mobile App tab; it now lives here, so the platform decides what each company's teams see.)
import { useCallback, useEffect, useMemo, useState } from 'react'
import { companyAppLayoutApi, superadminApi, type AppLayout, type AppLayoutConfig } from '@/api'
import { Badge, Button, Input, Spinner } from '@/components/ui'
import { getError } from '@/utils'
import toast from 'react-hot-toast'

type Co = { id: number; name: string }

function Switch({ on, onChange, label }: { on: boolean; onChange: (v: boolean) => void; label: string }) {
  return (
    <label className="flex cursor-pointer items-center justify-between gap-3 border-b border-gray-100 py-2.5 last:border-0">
      <span className="text-sm text-gray-800">{label}</span>
      <input type="checkbox" checked={on} onChange={(e) => onChange(e.target.checked)} className="h-4 w-4 accent-indigo-600" />
    </label>
  )
}

export default function CompanyAppLayoutPage() {
  const [search, setSearch] = useState('')
  const [results, setResults] = useState<Co[]>([])
  const [company, setCompany] = useState<Co | null>(null)
  const [cfg, setCfg] = useState<AppLayoutConfig | null>(null)
  const [loading, setLoading] = useState(false)
  const [target, setTarget] = useState('')
  const [draft, setDraft] = useState<AppLayout | null>(null)
  const [saving, setSaving] = useState(false)

  useEffect(() => {
    const t = setTimeout(() => {
      superadminApi.companies({ search: search || undefined, per_page: 8 }).then((r) => {
        const rows = Array.isArray(r.data) ? r.data : r.data?.data ?? r.data?.companies ?? []
        setResults(rows.map((c: any) => ({ id: c.id, name: c.name })))
      }).catch(() => setResults([]))
    }, 250)
    return () => clearTimeout(t)
  }, [search])

  const load = useCallback(async (c: Co) => {
    setLoading(true)
    try { const r = (await companyAppLayoutApi.get(c.id)).data; setCfg(r); setTarget((t) => t || r.targets.find((x) => x.key === 'sales')?.key || r.targets[0].key) }
    catch (e) { toast.error(getError(e)) } finally { setLoading(false) }
  }, [])
  const pick = (c: Co) => { setCompany(c); setCfg(null); setTarget(''); void load(c) }

  const cur = cfg?.targets.find((t) => t.key === target)
  useEffect(() => { if (cur) setDraft(JSON.parse(JSON.stringify(cur.layout))) }, [cur?.key, cfg]) // eslint-disable-line react-hooks/exhaustive-deps
  const dirty = !!cur && !!draft && JSON.stringify(draft) !== JSON.stringify(cur.layout)

  const groups = useMemo(() => {
    const m = new Map<string, AppLayoutConfig['catalogue']>()
    cfg?.catalogue.forEach((c) => m.set(c.group, [...(m.get(c.group) ?? []), c]))
    return [...m.entries()]
  }, [cfg])

  const patch = (p: Partial<AppLayout>) => setDraft((d) => (d ? { ...d, ...p } : d))
  const save = async () => {
    if (!company || !cur || !draft) return
    setSaving(true)
    try { setCfg((await companyAppLayoutApi.save(company.id, cur.key, draft)).data); toast.success('Saved. This company sees the change the next time its people open the app or reload.') }
    catch (e) { toast.error(getError(e)) } finally { setSaving(false) }
  }
  const reset = async () => {
    if (!company || !cur) return
    setSaving(true)
    try { setCfg((await companyAppLayoutApi.reset(company.id, cur.key)).data); toast.success('Back to showing everything') }
    catch (e) { toast.error(getError(e)) } finally { setSaving(false) }
  }

  return (
    <div className="space-y-5">
      <div>
        <h1 className="text-xl font-bold text-gray-900">Company App Layout</h1>
        <p className="text-sm text-gray-500">Choose, per company and per workspace, which mobile tabs, profile items, Explore tiles and web menu sections are shown. Company admins can no longer change this themselves. A person in several workspaces sees what any of them shows.</p>
      </div>

      <div className="card space-y-3 p-4">
        <Input label="Find a company" placeholder="Company name" value={search} onChange={(e) => setSearch(e.target.value)} />
        <div className="flex flex-wrap gap-2">
          {results.map((c) => <button key={c.id} onClick={() => pick(c)} className={`rounded-full border px-3 py-1 text-sm ${company?.id === c.id ? 'border-brand-600 bg-brand-600 text-white' : 'border-gray-200 text-gray-700 hover:bg-gray-50'}`}>{c.name}</button>)}
          {results.length === 0 && <span className="text-sm text-gray-400">No company found.</span>}
        </div>
      </div>

      {company && loading && <div className="flex justify-center py-10"><Spinner size="lg" /></div>}

      {cfg && cur && draft && (
        <div className="grid gap-5 lg:grid-cols-[240px_1fr]">
          <div className="card divide-y divide-gray-100 self-start">
            <p className="px-3 py-2 text-xs font-semibold uppercase tracking-wide text-gray-400">{cfg.company.name}</p>
            {cfg.targets.map((t) => (
              <button key={t.key} onClick={() => setTarget(t.key)} className={`flex w-full items-center gap-2 px-3 py-2.5 text-left text-sm ${t.key === target ? 'bg-brand-50 font-medium text-brand-700' : 'text-gray-700 hover:bg-gray-50'}`}>
                <span className="w-5 text-center">{t.icon ?? '👥'}</span><span className="flex-1">{t.label}</span>{t.is_custom && <Badge variant="purple">Set</Badge>}
              </button>))}
          </div>

          <div className="space-y-4">
            <div className="card flex flex-wrap items-center justify-between gap-2 p-4">
              <div>
                <p className="text-base font-semibold text-gray-900">{cur.label}</p>
                <p className="text-xs text-gray-500">{cur.kind === 'default' ? 'Used for people whose workspaces have no layout of their own.' : `What people in the ${cur.label} workspace see. Not set = everything shown.`}</p>
              </div>
              <div className="flex gap-2">
                {cur.is_custom && <Button variant="ghost" onClick={reset} disabled={saving}>Reset</Button>}
                <Button onClick={save} loading={saving} disabled={!dirty}>Save</Button>
              </div>
            </div>

            <div className="card p-5">
              <h2 className="text-sm font-semibold text-gray-900">Web menu sections</h2>
              <p className="mb-2 text-xs text-gray-500">Untick a section to hide it from the menu. Access is not changed — only the menu entry.</p>
              <div className="grid grid-cols-1 gap-x-8 md:grid-cols-2">
                {cfg.web_sections.map((s) => <Switch key={s.id} label={s.label} on={!draft.hidden_sections.includes(s.id)} onChange={(v) => patch({ hidden_sections: v ? draft.hidden_sections.filter((h) => h !== s.id) : [...draft.hidden_sections, s.id] })} />)}
              </div>
            </div>

            <div className="card p-5">
              <h2 className="text-sm font-semibold text-gray-900">Mobile bottom tabs</h2>
              <p className="mb-2 text-xs text-gray-500">Home and Profile are always shown.</p>
              {Object.entries(cfg.tab_labels).map(([k, label]) => <Switch key={k} label={label} on={draft.tabs[k] !== false} onChange={(v) => patch({ tabs: { ...draft.tabs, [k]: v } })} />)}
            </div>

            <div className="card p-5">
              <h2 className="text-sm font-semibold text-gray-900">Mobile profile menu</h2>
              <p className="mb-2 text-xs text-gray-500">Log out is always available.</p>
              {Object.entries(cfg.profile_item_labels).map(([k, label]) => <Switch key={k} label={label} on={draft.profile_items[k] !== false} onChange={(v) => patch({ profile_items: { ...draft.profile_items, [k]: v } })} />)}
            </div>

            <div className="card p-5">
              <h2 className="text-sm font-semibold text-gray-900">Mobile Explore tiles</h2>
              <p className="mb-3 text-xs text-gray-500">Untick a tile to hide it from the Explore screen. The web app is not affected.</p>
              <div className="grid grid-cols-1 gap-x-8 md:grid-cols-2">
                {groups.map(([group, items]) => (
                  <div key={group} className="mb-4">
                    <div className="mb-1 text-[11px] font-semibold uppercase tracking-wide text-gray-400">{group}</div>
                    {items.map((c) => <Switch key={c.id} label={c.title} on={!draft.hidden_modules.includes(c.id)} onChange={(v) => patch({ hidden_modules: v ? draft.hidden_modules.filter((h) => h !== c.id) : [...draft.hidden_modules, c.id] })} />)}
                  </div>))}
              </div>
            </div>
          </div>
        </div>)}
    </div>
  )
}
