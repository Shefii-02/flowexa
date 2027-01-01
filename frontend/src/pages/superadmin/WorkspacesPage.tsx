// /superadmin/workspaces — what each workspace (access section) gives, and the default roles every company starts with. Permissions are grouped by the
// service they belong to; a workspace edit reaches every company at once, a role edit reaches companies when "Apply to all companies" is pressed.
import { useCallback, useEffect, useMemo, useState } from 'react'
import { workspaceAdminApi, type DefaultRole, type PermissionGroup, type WorkspaceSection } from '@/api'
import { Badge, Button, ConfirmModal, Spinner } from '@/components/ui'
import { getError } from '@/utils'
import toast from 'react-hot-toast'

type Tab = 'workspaces' | 'roles'
type Item = { id: string; title: string; icon?: string; sub?: string; custom: boolean; all?: boolean; permissions: string[]; off: boolean; canToggle: boolean }

export default function WorkspacesPage() {
  const [tab, setTab] = useState<Tab>('workspaces')
  const [sections, setSections] = useState<WorkspaceSection[]>([])
  const [roles, setRoles] = useState<DefaultRole[]>([])
  const [catalogue, setCatalogue] = useState<PermissionGroup[]>([])
  const [companies, setCompanies] = useState(0)
  const [loading, setLoading] = useState(true)
  const [sel, setSel] = useState<string>('')
  const [picked, setPicked] = useState<Set<string>>(new Set())
  const [saving, setSaving] = useState(false)
  const [confirmApply, setConfirmApply] = useState(false)
  const [applying, setApplying] = useState(false)
  const [open, setOpen] = useState<Record<string, boolean>>({})

  const load = useCallback(async () => {
    try {
      const r = (await workspaceAdminApi.get()).data
      setSections(r.sections); setRoles(r.roles); setCatalogue(r.catalogue); setCompanies(r.companies)
    } catch (e) { toast.error(getError(e)) } finally { setLoading(false) }
  }, [])
  useEffect(() => { void load() }, [load])

  const items: Item[] = useMemo(() => tab === 'workspaces'
    ? sections.map((s) => ({ id: s.key, title: s.label, icon: s.icon, sub: s.description, custom: s.is_custom, all: s.all_permissions, permissions: s.permissions, off: s.hidden, canToggle: s.can_hide }))
    : roles.map((r) => ({ id: r.name, title: r.name, sub: r.description, custom: r.is_custom, permissions: r.permissions, off: !r.enabled, canToggle: r.can_disable })), [tab, sections, roles])
  const current = items.find((i) => i.id === sel) ?? items[0]

  useEffect(() => { if (current) { setSel(current.id); setPicked(new Set(current.permissions)) } }, [tab, current?.id, sections, roles]) // eslint-disable-line react-hooks/exhaustive-deps

  const dirty = !!current && (picked.size !== current.permissions.length || current.permissions.some((p) => !picked.has(p)))
  const toggle = (k: string) => setPicked((p) => { const n = new Set(p); n.has(k) ? n.delete(k) : n.add(k); return n })
  const toggleGroup = (g: PermissionGroup) => setPicked((p) => { const n = new Set(p); const all = g.permissions.every((x) => n.has(x.key)); g.permissions.forEach((x) => (all ? n.delete(x.key) : n.add(x.key))); return n })

  const save = async () => {
    if (!current) return
    setSaving(true)
    try {
      const list = [...picked]
      tab === 'workspaces' ? await workspaceAdminApi.saveSection(current.id, list) : await workspaceAdminApi.saveRole(current.id, list)
      toast.success(tab === 'workspaces' ? 'Saved — every company gets this now.' : 'Saved. Press “Apply to all companies” to update existing companies.')
      await load()
    } catch (e) { toast.error(getError(e)) } finally { setSaving(false) }
  }
  // Workspaces: show / hide for every company. Default roles: create / don't create for new companies.
  const flip = async (i: Item) => {
    try {
      if (tab === 'workspaces') await workspaceAdminApi.setSectionHidden(i.id, !i.off); else await workspaceAdminApi.setRoleEnabled(i.id, i.off)
      toast.success(tab === 'workspaces' ? (i.off ? `${i.title} is shown to companies again` : `${i.title} is hidden from all companies`) : (i.off ? `${i.title} will be created for new companies` : `${i.title} will not be created for new companies`))
      await load()
    } catch (e) { toast.error(getError(e)) }
  }
  const reset = async () => {
    if (!current) return
    setSaving(true)
    try { tab === 'workspaces' ? await workspaceAdminApi.resetSection(current.id) : await workspaceAdminApi.resetRole(current.id); toast.success('Back to the built-in list'); await load() }
    catch (e) { toast.error(getError(e)) } finally { setSaving(false) }
  }
  const apply = async () => {
    setApplying(true)
    try { const r = await workspaceAdminApi.applyRoles(); toast.success(`Default roles refreshed in ${r.data.companies} companies`); setConfirmApply(false) }
    catch (e) { toast.error(getError(e)) } finally { setApplying(false) }
  }

  if (loading) return <div className="flex justify-center py-12"><Spinner size="lg" /></div>
  return (
    <div className="space-y-5">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h1 className="text-xl font-bold text-gray-900">Workspaces & Roles</h1>
          <p className="text-sm text-gray-500">Choose what each workspace gives, and what the default roles can do. A company only ever gets the permissions of the services in its plan — whatever is ticked here beyond that stays off for it.</p>
        </div>
        {tab === 'roles' && <Button variant="secondary" onClick={() => setConfirmApply(true)}>Apply to all companies ({companies})</Button>}
      </div>

      <div className="flex gap-1 border-b border-gray-200">
        {([['workspaces', 'Workspaces'], ['roles', 'Default roles']] as const).map(([k, l]) => (
          <button key={k} onClick={() => setTab(k)} className={`-mb-px border-b-2 px-3 py-2 text-sm ${tab === k ? 'border-brand-600 font-medium text-brand-700' : 'border-transparent text-gray-500 hover:text-gray-800'}`}>{l}</button>))}
      </div>

      <div className="grid gap-5 lg:grid-cols-[260px_1fr]">
        <div className="card divide-y divide-gray-100 self-start">
          {items.map((i) => (
            <button key={i.id} onClick={() => setSel(i.id)} className={`flex w-full items-start gap-2 px-3 py-2.5 text-left ${current?.id === i.id ? 'bg-brand-50' : 'hover:bg-gray-50'} ${i.off ? 'opacity-60' : ''}`}>
              <span className="text-lg leading-none">{i.icon ?? '👤'}</span>
              <span className="min-w-0 flex-1"><span className="block text-sm font-medium text-gray-900">{i.title}</span><span className="block truncate text-xs text-gray-500">{i.sub}</span></span>
              {i.off && <Badge variant="gray">{tab === 'workspaces' ? 'Hidden' : 'Off'}</Badge>}
              {i.custom && <Badge variant="purple">Edited</Badge>}
            </button>))}
        </div>

        {current && (
          <div className="card p-4">
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
              <div><p className="text-base font-semibold text-gray-900">{current.title}</p><p className="text-xs text-gray-500">{picked.size} permissions ticked</p>
                <label className={`mt-2 flex items-center gap-2 text-sm ${current.canToggle ? 'cursor-pointer text-gray-800' : 'text-gray-400'}`}>
                  <input type="checkbox" disabled={!current.canToggle} checked={!current.off} onChange={() => void flip(current)} />
                  {tab === 'workspaces' ? 'Show this workspace to companies' : 'Create this role when a company is created'}</label>
                <p className="ml-6 text-[11px] text-gray-400">{!current.canToggle ? (tab === 'workspaces' ? 'Company Admin is always shown.' : 'Admin is always created — a company needs an admin role.')
                  : tab === 'workspaces' ? 'Hidden: no company can switch to it, and default roles stop picking it as their main section.'
                  : 'Off: only affects new companies. Roles a company already has are not removed, and “Apply to all companies” skips it.'}</p></div>
              {!current.all && (
                <div className="flex gap-2">
                  {current.custom && <Button variant="ghost" onClick={reset} disabled={saving}>Reset to built-in</Button>}
                  <Button onClick={save} loading={saving} disabled={!dirty}>Save</Button>
                </div>)}
            </div>
            {current.all ? <p className="rounded-lg bg-gray-50 p-3 text-sm text-gray-600">Company Admin always has every permission of the services in the company’s plan. It can’t be edited.</p> : (
              <div className="space-y-2">
                {catalogue.map((g) => {
                  const key = g.module ?? '_core'; const n = g.permissions.filter((x) => picked.has(x.key)).length; const isOpen = open[key] ?? n > 0
                  return (
                    <div key={key} className="rounded-lg border border-gray-200">
                      <div className="flex items-center gap-2 px-3 py-2">
                        <input type="checkbox" aria-label={`All ${g.label}`} checked={n === g.permissions.length} ref={(el) => { if (el) el.indeterminate = n > 0 && n < g.permissions.length }} onChange={() => toggleGroup(g)} />
                        <button className="flex flex-1 items-center justify-between text-left text-sm font-medium text-gray-800" onClick={() => setOpen((o) => ({ ...o, [key]: !isOpen }))}>
                          <span>{g.label}</span><span className="text-xs font-normal text-gray-400">{n}/{g.permissions.length} {isOpen ? '▾' : '▸'}</span>
                        </button>
                      </div>
                      {isOpen && (
                        <div className="grid gap-x-4 gap-y-1 border-t border-gray-100 px-3 py-2 sm:grid-cols-2">
                          {g.permissions.map((x) => (
                            <label key={x.key} className="flex items-start gap-2 text-sm text-gray-700">
                              <input type="checkbox" className="mt-0.5" checked={picked.has(x.key)} onChange={() => toggle(x.key)} />
                              <span>{x.label}<span className="ml-1 text-[11px] text-gray-400">{x.key}</span></span>
                            </label>))}
                        </div>)}
                    </div>)
                })}
              </div>)}
          </div>)}
      </div>

      <ConfirmModal open={confirmApply} title="Apply default roles to all companies?" message={`This rewrites the default roles (Admin, Manager, Sales Agent, Marketing Executive, Support Agent, Viewer) in all ${companies} companies to match this list. Roles a company made itself are not touched, but a company’s own changes to a default role are replaced.`}
        confirmLabel="Apply" onConfirm={apply} onCancel={() => setConfirmApply(false)} loading={applying} danger={false} />
    </div>
  )
}
