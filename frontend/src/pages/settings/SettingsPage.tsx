import { useState, useEffect, useCallback, useMemo } from 'react'
import { confirmDialog } from '@/lib/confirmDialog'
import { storageUrl } from '@/lib/apiBase'
import { Link, useNavigate, useSearchParams } from 'react-router-dom'
import { settingsApi, roleApi, staffApi, deviceApi, stickyApi, type StickySettings } from '@/api'
import { Button, Input } from '@/components/ui'
import { getError } from '@/utils'
import { useCurrentUser, usePermission, useIsSuperAdmin } from '@/store'
import DataCleanupTab from './DataCleanupTab'
import { SIDEBAR_SECTIONS } from '@/components/layout/sidebarPrefs'
import { useIsDesktop } from '@/hooks/useIsDesktop'
import LinkedDevicesModal, { LinkedDevicesPanel, type DeviceService } from '@/components/devices/LinkedDevicesModal'
import toast from 'react-hot-toast'
import api from '@/api/client'
import { registerWebPush, resyncWebPush, webPushSupport } from '@/lib/push'
import { forgetPushToken } from '@/lib/pushToken'
import type { Role } from '@/types'
import WorkingHoursPanel from '@/components/leads/WorkingHoursPanel'
import MobileAppTab from './MobileAppTab'
import NotificationModes from './NotificationModes'
import StaffFormDrawer from '../staff/StaffFormDrawer'
import { pid } from '@/lib/publicId'

// ── Tab definitions ───────────────────────────────────────────────────────────

const TABS = [
  { id: 'company',     icon: '🏢', label: 'Company',        desc: 'Business name, logo and details' },
  { id: 'profile',     icon: '👤', label: 'My Profile',     desc: 'Your name, email and password' },
  { id: 'display',     icon: '🖥️', label: 'Display',        desc: 'Look and floating widgets' },
  { id: 'hours',       icon: '🕒', label: 'Working Hours',  desc: 'Lead routing hours, timezone and holidays' },
  { id: 'staff',       icon: '👥', label: 'Staff',          desc: 'Team members and access' },
  { id: 'devices',     icon: '📱', label: 'Linked Devices', desc: 'Phones and browsers signed in' },
  { id: 'permissions', icon: '🛡️', label: 'Permissions',    desc: 'Roles and what each can do' },
  { id: 'push',        icon: '🔔', label: 'Push',           desc: 'Notification preferences' },
  { id: 'mobile',      icon: '📱', label: 'Mobile App',     desc: 'Tabs, profile menu and Explore tiles' },
  { id: 'data',        icon: '🧹', label: 'Data cleanup',   desc: 'Back up, clear and restore your data' },
] as const

type TabId = (typeof TABS)[number]['id']
type TabDef = (typeof TABS)[number]

// ── Vertical settings menu ────────────────────────────────────────────────────
// Desktop: a sticky left column. Mobile: the same list as a full-width menu (sections open on tap).

function SettingsNav({ tabs, active, onChange, mobile }: { tabs: readonly TabDef[]; active: TabId | null; onChange: (t: TabId) => void; mobile?: boolean }) {
  return (
    <nav aria-label="Settings sections" className="flex flex-col gap-1">
      {tabs.map(t => {
        const on = active === t.id
        return (
          <button
            key={t.id}
            onClick={() => onChange(t.id)}
            aria-current={on ? 'page' : undefined}
            className={[
              'flex items-center gap-3 rounded-xl text-left transition-colors',
              mobile ? 'border border-gray-200 bg-white px-4 py-3.5' : 'px-3 py-2.5',
              on && !mobile ? 'bg-indigo-50 text-indigo-700' : 'text-gray-700 hover:bg-gray-100',
            ].join(' ')}
          >
            <span className="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg bg-gray-100 text-lg" aria-hidden>{t.icon}</span>
            <span className="min-w-0 flex-1">
              <span className="block text-sm font-medium">{t.label}</span>
              {mobile && <span className="block truncate text-xs text-gray-500">{t.desc}</span>}
            </span>
            {mobile && <span className="text-gray-400" aria-hidden>›</span>}
          </button>
        )
      })}
    </nav>
  )
}

// ── Company tab ───────────────────────────────────────────────────────────────

function CompanyTab() {
  const [form, setForm] = useState({ name: '', email: '', phone: '', website: '' })
  const [saving, setSaving] = useState(false)

  useEffect(() => {
    settingsApi.index().then(r => {
      const c = r.data.company
      setForm({ name: c.name || '', email: c.email || '', phone: c.phone || '', website: c.website || '' })
    })
  }, [])

  const [errors, setErrors] = useState<Record<string, string>>({})
  const set = (k: string, v: string) => { setForm(f => ({ ...f, [k]: v })); setErrors(e => (e[k] ? { ...e, [k]: '' } : e)) }

  // "teamzo.io" is accepted and saved as https://teamzo.io; anything that is not a web address is shown as an error under the field
  const normalizeWebsite = (v: string): string | null => {
    const t = v.trim()
    if (!t) return ''
    const withScheme = /^[a-z][a-z0-9+.-]*:\/\//i.test(t) ? t : `https://${t}`
    try { const u = new URL(withScheme); return /^https?:$/.test(u.protocol) && /\.[a-z]{2,}$/i.test(u.hostname) ? withScheme : null } catch { return null }
  }

  const handleSave = async () => {
    const website = normalizeWebsite(form.website)
    if (website === null) { setErrors({ website: 'Enter a valid website address, e.g. https://example.com' }); return }
    setErrors({})
    setSaving(true)
    try { await settingsApi.update({ ...form, website }); setForm(f => ({ ...f, website })); toast.success('Settings saved.') }
    catch (e: any) {
      // field problems from the server go under their own field; anything else is a toast
      const fe = e?.response?.data?.errors as Record<string, string[]> | undefined
      if (fe && typeof fe === 'object') setErrors(Object.fromEntries(Object.entries(fe).map(([k, v]) => [k, String(v[0])])))
      else toast.error(getError(e))
    }
    finally { setSaving(false) }
  }

  return (
    <div className="card">
      <div className="card-header"><h3 className="card-title">Company profile</h3></div>
      <div className="card-body space-y-4">
        <div className="grid grid-cols-2 gap-4">
          <Input label="Company name" value={form.name} error={errors.name} onChange={e => set('name', e.target.value)} />
          <Input label="Email" type="email" value={form.email} error={errors.email} onChange={e => set('email', e.target.value)} />
          <Input label="Phone" value={form.phone} error={errors.phone} onChange={e => set('phone', e.target.value)} />
          <Input label="Website" value={form.website} error={errors.website} placeholder="https://example.com" onChange={e => set('website', e.target.value)} />
        </div>
        <div className="flex justify-end">
          <Button onClick={handleSave} loading={saving}>Save changes</Button>
        </div>
      </div>
    </div>
  )
}

// ── Permissions tab ───────────────────────────────────────────────────────────

interface PermGroup {
  group: string
  permissions: { id: number; key: string; label: string; type: string }[]
}

function PermissionsTab() {
  const [roles, setRoles] = useState<Role[]>([])
  const [catalogue, setCatalogue] = useState<PermGroup[]>([])
  const [loading, setLoading] = useState(true)
  const [resettingId, setResettingId] = useState<number | null>(null)
  const [syncing, setSyncing] = useState(false)
  const [query, setQuery] = useState('')

  const load = useCallback(async () => {
    setLoading(true)
    try {
      const [r, p] = await Promise.all([roleApi.list(), roleApi.allPermissions()])
      setRoles(r.data.roles ?? [])
      setCatalogue(Array.isArray(p.data?.permissions) ? p.data.permissions : [])
    } catch (e) { toast.error(getError(e)) }
    finally { setLoading(false) }
  }, [])

  useEffect(() => { load() }, [load])

  const handleReset = async (role: Role) => {
    setResettingId(role.id)
    try {
      await roleApi.resetPermissions(role.id)
      toast.success(`"${role.label || role.name}" permissions reset to defaults`)
      await load()
    } catch (e) { toast.error(getError(e)) }
    finally { setResettingId(null) }
  }

  const handleSync = async () => {
    setSyncing(true)
    try {
      const r = await roleApi.syncCatalogue()
      toast.success(r.data?.message ?? 'Permissions refreshed')
      await load()
    } catch (e) { toast.error(getError(e)) }
    finally { setSyncing(false) }
  }

  if (loading) return <div className="text-sm text-gray-400 py-8 text-center">Loading…</div>

  const systemRoles = roles.filter(r => r.is_system)
  const totalPerms = catalogue.reduce((n, g) => n + g.permissions.length, 0)
  const q = query.trim().toLowerCase()
  const filtered = q
    ? catalogue
        .map(g => ({ ...g, permissions: g.permissions.filter(p =>
          p.label.toLowerCase().includes(q) || p.key.toLowerCase().includes(q) || g.group.toLowerCase().includes(q)) }))
        .filter(g => g.permissions.length)
    : catalogue

  return (
    <div className="space-y-4">
      <div className="bg-blue-50 border border-blue-200 rounded-xl p-4 text-sm text-blue-700 flex items-start justify-between gap-4">
        <p>
          <strong>Refresh permissions</strong> re-applies the current permission catalogue to every role — picking up
          permissions that were added or removed by a new release. System roles return to their factory defaults;
          custom roles keep their selections minus any permission that no longer exists.
        </p>
        <button
          onClick={handleSync}
          disabled={syncing}
          className="flex-shrink-0 flex items-center gap-1.5 text-xs px-3 py-1.5 rounded-lg bg-white border border-blue-300 text-blue-700 hover:bg-blue-100 disabled:opacity-40 transition-colors"
        >
          {syncing ? '⏳ Refreshing…' : '⟳ Refresh permissions'}
        </button>
      </div>

      <div className="card">
        <div className="card-header"><h3 className="card-title">System roles</h3></div>
        <div className="card-body divide-y divide-gray-50">
          {systemRoles.map(role => (
            <div key={role.id} className="flex items-center justify-between py-3 first:pt-0 last:pb-0">
              <div className="flex items-center gap-3">
                <span className="w-3 h-3 rounded-full flex-shrink-0" style={{ backgroundColor: role.color }} />
                <div>
                  <p className="text-sm font-medium text-gray-900">{role.label || role.name}</p>
                  {role.description && <p className="text-xs text-gray-400">{role.description}</p>}
                </div>
              </div>
              <div className="flex items-center gap-3">
                <span className="text-xs text-gray-400">{role.permissions.length} permissions</span>
                <button
                  onClick={() => handleReset(role)}
                  disabled={resettingId === role.id}
                  className="flex items-center gap-1.5 text-xs px-3 py-1.5 rounded-lg border border-indigo-200 text-indigo-600 hover:bg-indigo-50 disabled:opacity-40 transition-colors"
                >
                  {resettingId === role.id ? '⏳ Resetting…' : '↺ Reset to defaults'}
                </button>
              </div>
            </div>
          ))}
        </div>
      </div>

      <div className="card">
        <div className="card-header flex items-center justify-between gap-3">
          <h3 className="card-title">Available permissions <span className="text-gray-400 font-normal">({totalPerms})</span></h3>
          <Input placeholder="Filter permissions…" value={query} onChange={e => setQuery(e.target.value)} className="max-w-xs" />
        </div>
        <div className="card-body space-y-4">
          {!filtered.length ? (
            <p className="text-sm text-gray-400 py-4 text-center">No permissions match "{query}".</p>
          ) : filtered.map(g => (
            <div key={g.group}>
              <p className="text-xs font-semibold uppercase tracking-wide text-gray-400 mb-1.5">{g.group}</p>
              <div className="grid sm:grid-cols-2 gap-x-6 gap-y-1">
                {g.permissions.map(p => (
                  <div key={p.key} className="flex items-baseline justify-between gap-3 py-1 border-b border-gray-50">
                    <span className="text-sm text-gray-800">{p.label}</span>
                    <code className="text-[11px] text-gray-400 flex-shrink-0">{p.key}</code>
                  </div>
                ))}
              </div>
            </div>
          ))}
        </div>
      </div>
    </div>
  )
}

// ── My Profile tab ────────────────────────────────────────────────────────────

function ProfileTab() {
  const user = useCurrentUser()
  const [form, setForm] = useState({ name: '', phone: '', department: '' })
  const [pwd, setPwd] = useState({ current_password: '', password: '', password_confirmation: '' })
  const [avatarUrl, setAvatarUrl] = useState<string | null>(null)
  const [saving, setSaving] = useState(false)

  useEffect(() => {
    settingsApi.getProfile().then(r => {
      const u = r.data.user
      setForm({ name: u.name ?? '', phone: u.phone ?? '', department: u.department ?? '' })
      setAvatarUrl(storageUrl(u.avatar))
    }).catch(() => {})
  }, [])

  const saveProfile = async () => {
    setSaving(true)
    try { await settingsApi.updateProfile(form); toast.success('Profile updated') }
    catch (e) { toast.error(getError(e)) } finally { setSaving(false) }
  }

  const uploadAvatar = async (file: File) => {
    try {
      const r = await settingsApi.updateAvatar(file)
      const a = r.data.user?.avatar
      setAvatarUrl(storageUrl(a))
      toast.success('Photo updated')
    } catch (e) { toast.error(getError(e)) }
  }

  const changePassword = async () => {
    if (pwd.password !== pwd.password_confirmation) { toast.error('Passwords do not match'); return }
    try {
      await settingsApi.changePassword(pwd)
      setPwd({ current_password: '', password: '', password_confirmation: '' })
      toast.success('Password changed')
    } catch (e) { toast.error(getError(e)) }
  }

  return (
    <div className="space-y-6">
      <div className="card">
        <div className="card-header"><h3 className="card-title">Profile photo & details</h3></div>
        <div className="card-body space-y-4">
          <div className="flex items-center gap-4">
            <div className="w-16 h-16 rounded-full bg-indigo-100 text-indigo-700 flex items-center justify-center text-xl font-semibold overflow-hidden">
              {avatarUrl ? <img src={avatarUrl} alt="" className="w-full h-full object-cover" /> : (user?.name?.[0]?.toUpperCase() ?? '?')}
            </div>
            <label className="text-sm text-indigo-600 cursor-pointer hover:underline">
              Change photo
              <input type="file" accept="image/*" className="hidden" onChange={e => { const f = e.target.files?.[0]; if (f) uploadAvatar(f) }} />
            </label>
          </div>
          <Input label="Name" value={form.name} onChange={e => setForm(f => ({ ...f, name: e.target.value }))} />
          <Input label="Phone" value={form.phone} onChange={e => setForm(f => ({ ...f, phone: e.target.value }))} />
          <Input label="Department" value={form.department} onChange={e => setForm(f => ({ ...f, department: e.target.value }))} />
          <Button onClick={saveProfile} loading={saving}>Save profile</Button>
        </div>
      </div>

      <div className="card">
        <div className="card-header"><h3 className="card-title">Change password</h3></div>
        <div className="card-body space-y-3">
          <Input label="Current password" type="password" value={pwd.current_password} onChange={e => setPwd(p => ({ ...p, current_password: e.target.value }))} />
          <Input label="New password" type="password" value={pwd.password} onChange={e => setPwd(p => ({ ...p, password: e.target.value }))} />
          <Input label="Confirm new password" type="password" value={pwd.password_confirmation} onChange={e => setPwd(p => ({ ...p, password_confirmation: e.target.value }))} />
          <div className="flex items-center justify-between">
            <Button variant="secondary" onClick={changePassword}>Update password</Button>
            <Link to="/forgot-password" className="text-xs text-indigo-600 hover:underline">Forgot your password?</Link>
          </div>
        </div>
      </div>
    </div>
  )
}

// ── Staff tab ─────────────────────────────────────────────────────────────────

/** Display tab — how the portal looks and what floats over it (per user, applies instantly). */
function DisplayTab() {
  return (
    <div className="space-y-6">
      <SidebarMenuCard />
      <FloatingWidgetsCard />
    </div>
  )
}

/** How this user's sidebar looks: collapsible accordions or an always-open list, and which sections to show. */
function SidebarMenuCard() {
  const [cfg, setCfg] = useState<{ accordion: boolean; hidden: string[] } | null>(null)
  const [locked, setLocked] = useState<string[]>([])   // sections the platform / your company took off your menu

  useEffect(() => {
    api.get('/web-config').then(r => setLocked(r.data.hidden ?? [])).catch(() => {})
    stickyApi.getSettings()
      .then(r => setCfg({ accordion: r.data.settings.sidebar_accordion !== false, hidden: r.data.settings.sidebar_hidden ?? [] }))
      .catch(() => {})
  }, [])

  const save = async (next: { accordion: boolean; hidden: string[] }) => {
    setCfg(next)
    const patch = { sidebar_accordion: next.accordion, sidebar_hidden: next.hidden }
    window.dispatchEvent(new CustomEvent('sticky-settings-changed', { detail: patch }))   // the sidebar updates instantly
    try { await stickyApi.settings(patch) } catch (e) { toast.error(getError(e)) }
  }

  if (!cfg) return null
  const shown = (id: string) => !cfg.hidden.includes(id)

  return (
    <div className="card">
      <div className="card-header"><h3 className="card-title">Sidebar menu</h3></div>
      <div className="card-body space-y-5">
        <div>
          <p className="mb-2 text-sm font-medium text-gray-800">Menu style</p>
          <div className="grid gap-3 sm:grid-cols-2" role="radiogroup" aria-label="Menu style">
            {([
              [true,  'Accordion',     'Sections collapse and expand — good when you only use a few at a time.'],
              [false, 'Expanded list', 'Every section shows its title with its links underneath. Nothing to open.'],
            ] as const).map(([val, title, desc]) => (
              <button key={title} type="button" role="radio" aria-checked={cfg.accordion === val} onClick={() => save({ ...cfg, accordion: val })}
                className={`rounded-xl border p-3 text-left transition-colors ${cfg.accordion === val ? 'border-brand-500 bg-brand-50' : 'border-gray-200 hover:bg-gray-50'}`}>
                <span className="block text-sm font-medium text-gray-900">{title}</span>
                <span className="mt-0.5 block text-xs text-gray-500">{desc}</span>
                <span className="mt-2 block rounded-lg bg-white/70 p-2 text-[11px] text-gray-500" aria-hidden>
                  {val ? <>▸ Accounts<br />▾ CRM<br /><span className="ml-3 text-gray-400">Contacts · Labels</span></>
                       : <><b className="text-[9px] tracking-wider text-gray-400">CRM</b><br /><span className="text-gray-500">Contacts · Labels · Deals</span></>}
                </span>
              </button>))}
          </div>
        </div>

        <div>
          <div className="mb-2 flex items-center justify-between">
            <p className="text-sm font-medium text-gray-800">Sections to show</p>
            {cfg.hidden.length > 0 && <button className="text-xs text-brand-600 hover:underline" onClick={() => save({ ...cfg, hidden: [] })}>Show all</button>}
          </div>
          <p className="mb-2 text-xs text-gray-500">Untick a section you don’t use to hide it from your menu. This only changes what you see — your access is not affected.</p>
          <div className="grid gap-1 sm:grid-cols-2">
            {SIDEBAR_SECTIONS.filter(sec => !locked.includes(sec.id)).map(sec => (
              <label key={sec.id} className="flex cursor-pointer items-center gap-2 rounded-lg px-2 py-1.5 text-sm text-gray-700 hover:bg-gray-50">
                <input type="checkbox" checked={shown(sec.id)}
                  onChange={e => save({ ...cfg, hidden: e.target.checked ? cfg.hidden.filter(h => h !== sec.id) : [...cfg.hidden, sec.id] })} />
                <span aria-hidden>{sec.icon}</span>{sec.label}
              </label>))}
          </div>
        </div>
      </div>
    </div>
  )
}

/** On / off for the floating 📝 Sticky notes and ✅ To-do circles (per user; applies instantly). */
function FloatingWidgetsCard() {
  const [cfg, setCfg] = useState<Pick<StickySettings, 'notes_enabled' | 'todo_enabled' | 'assistant_enabled'> | null>(null)

  useEffect(() => {
    stickyApi.list().then(r => setCfg({ notes_enabled: r.data.settings.notes_enabled, todo_enabled: r.data.settings.todo_enabled, assistant_enabled: r.data.settings.assistant_enabled })).catch(() => {})
  }, [])

  const set = async (patch: Partial<StickySettings>) => {
    setCfg(c => (c ? { ...c, ...patch } as typeof c : c))
    window.dispatchEvent(new CustomEvent('sticky-settings-changed', { detail: patch }))
    try { await stickyApi.settings(patch) } catch (e) { toast.error(getError(e)) }
  }

  return (
    <div className="card">
      <div className="card-header"><h3 className="card-title">Floating widgets</h3></div>
      <div className="card-body space-y-3">
        <p className="text-sm text-gray-500">Turn the floating buttons on to show them on every page; turn off to hide them.</p>
        {cfg && ([['notes_enabled', '📝 Sticky notes'], ['todo_enabled', '✅ To-do list'], ['assistant_enabled', '✨ Ask in portal']] as const).map(([k, label]) => (
          <label key={k} className="flex items-center justify-between cursor-pointer text-sm text-gray-700">
            <span>{label}</span>
            <input type="checkbox" checked={cfg[k]} onChange={e => set({ [k]: e.target.checked })} />
          </label>
        ))}
      </div>
    </div>
  )
}

function StaffTab() {
  const [rows, setRows] = useState<any[]>([])
  const [showForm, setShowForm] = useState(false)
  const canManageAccess = usePermission('staff.manage')
  const navigate = useNavigate()

  const load = useCallback(() => {
    staffApi.list().then(r => setRows(r.data?.data ?? r.data?.staff ?? (Array.isArray(r.data) ? r.data : []))).catch(() => {})
  }, [])
  useEffect(() => { load() }, [load])

  const toggle = async (id: number) => {
    const who = rows.find((r: any) => r.id === id)
    if (who?.is_active && !(await confirmDialog(`Deactivate ${who.name}?\n\nThey can no longer sign in or be given leads. Their open leads and follow-ups are handed to colleagues who are present and under their lead limit.`, { title: 'Deactivate staff member', confirmLabel: 'Deactivate' }))) return
    try { const { data } = await staffApi.toggle(id); if (data?.message) toast.success(data.message, { duration: data?.leads_left ? 9000 : 4000 }); load() } catch (e) { toast.error(getError(e)) } }
  const resetPwd = async (id: number) => {
    const password = prompt('New password for this staff member (min 8 chars):')
    if (!password) return
    try { await staffApi.resetPwd(id, { password, password_confirmation: password }); toast.success('Password reset') }
    catch (e) { toast.error(getError(e)) }
  }
  const remove = async (id: number) => { if ((await confirmDialog('Delete this staff member?'))) { try { await staffApi.delete(id); load() } catch (e) { toast.error(getError(e)) } } }

  return (
    <div className="card">
      <div className="card-header">
        <h3 className="card-title">Staff members</h3>
        <button onClick={() => setShowForm(true)} className="text-sm text-indigo-600 hover:underline">+ Add staff</button>
      </div>
      <div className="card-body space-y-3">
        {/* the same Add staff drawer as the Staff page */}
        <StaffFormDrawer
          open={showForm}
          onClose={() => setShowForm(false)}
          canManageAccess={canManageAccess}
          onSaved={({ created, id }) => {
            setShowForm(false); load()
            if (created && id && canManageAccess) navigate(`/staff/access?staff=${pid(id)}`)
          }}
        />
        <table className="w-full text-sm">
          <thead><tr className="text-left text-gray-400 border-b border-gray-100"><th className="py-1.5">Name</th><th className="py-1.5">Email</th><th className="py-1.5">Role</th><th className="py-1.5">Status</th><th className="py-1.5 text-right">Actions</th></tr></thead>
          <tbody>
            {rows.map((s: any) => (
              <tr key={s.id} className="border-b border-gray-50">
                <td className="py-1.5">{s.name}</td>
                <td className="py-1.5 text-gray-500">{s.email}</td>
                <td className="py-1.5 text-gray-500">{s.role?.label ?? s.role?.name ?? '—'}</td>
                <td className="py-1.5">
                  <button onClick={() => toggle(s.id)} className={`text-xs px-2 py-0.5 rounded-full ${s.is_active ? 'bg-green-100 text-green-700' : 'bg-gray-100 text-gray-500'}`}>
                    {s.is_active ? 'Active' : 'Inactive'}
                  </button>
                </td>
                <td className="py-1.5 text-right space-x-2">
                  <button onClick={() => resetPwd(s.id)} className="text-xs text-gray-500 hover:underline">Reset pwd</button>
                  <button onClick={() => remove(s.id)} className="text-xs text-red-500 hover:underline">Delete</button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
        <Link to="/staff" className="text-xs text-indigo-600 hover:underline">Open full Staff page →</Link>
      </div>
    </div>
  )
}

// ── Linked Devices tab ───────────────────────────────────────────────────────

function DevicesTab() {
  const pDevView = usePermission('devices.view')
  const pDevManage = usePermission('devices.manage')
  const pStaffView = usePermission('staff.view')
  const pStaffManage = usePermission('staff.manage')
  const isSuper = useIsSuperAdmin()
  const canManageStaff = pDevView || pDevManage || pStaffView || pStaffManage || isSuper

  const [staff, setStaff] = useState<any[]>([])
  const [modalUser, setModalUser] = useState<{ id: number; name: string } | null>(null)

  const loadStaff = useCallback(() => {
    if (!canManageStaff) return
    deviceApi.staff()
      .then(r => setStaff(Array.isArray(r.data?.data) ? r.data.data : Array.isArray(r.data) ? r.data : []))
      .catch(() => {})
  }, [canManageStaff])
  useEffect(() => { loadStaff() }, [loadStaff])

  const myService: DeviceService = useMemo(() => ({
    list: () => deviceApi.mine().then(r => r.data),
    createChallenge: () => deviceApi.createChallenge().then(r => r.data),
    challengeStatus: (id) => deviceApi.challengeStatus(id).then(r => r.data),
    revoke: (deviceId) => deviceApi.revoke(deviceId).then(() => undefined),
    removeHistory: (deviceId) => deviceApi.removeHistory(deviceId).then(() => undefined),
    clearHistory: () => deviceApi.clearHistory().then(() => undefined),
  }), [])

  const staffService: DeviceService | null = useMemo(() => {
    if (!modalUser) return null
    const uid = modalUser.id
    return {
      list: () => deviceApi.userDevices(uid).then(r => r.data),
      createChallenge: () => deviceApi.createChallenge(uid).then(r => r.data),
      challengeStatus: (id) => deviceApi.challengeStatus(id).then(r => r.data),
      revoke: (deviceId) => deviceApi.revoke(deviceId).then(() => undefined),
      removeHistory: (deviceId) => deviceApi.removeHistory(deviceId).then(() => undefined),
    }
  }, [modalUser])

  return (
    <div className="space-y-4">
      <div className="card">
        <div className="card-header"><h3 className="card-title">My linked devices</h3></div>
        <div className="card-body">
          <LinkedDevicesPanel
            service={myService}
            subtitle="Link the phone app to your account by scanning a QR code or entering a PIN — the same way WhatsApp links a companion device. Codes refresh every 45 seconds."
          />
        </div>
      </div>

      {canManageStaff && (
        <div className="card">
          <div className="card-header"><h3 className="card-title">Staff devices</h3></div>
          <div className="card-body">
            {!staff.length ? (
              <p className="text-sm text-gray-400 py-3 text-center">No staff members.</p>
            ) : (
              <table className="w-full text-sm">
                <thead>
                  <tr className="text-left text-gray-400 border-b border-gray-100">
                    <th className="py-1.5">Name</th><th className="py-1.5">Department</th>
                    <th className="py-1.5">Devices</th><th className="py-1.5 text-right">Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {staff.map((s: any) => (
                    <tr key={s.id} className="border-b border-gray-50">
                      <td className="py-1.5">{s.name}</td>
                      <td className="py-1.5 text-gray-500">{s.department ?? '—'}</td>
                      <td className="py-1.5 text-gray-500">{s.active_devices ?? 0} / {s.max}</td>
                      <td className="py-1.5 text-right">
                        <button onClick={() => setModalUser({ id: s.id, name: s.name })}
                          className="text-xs text-indigo-600 hover:underline">
                          Login device
                        </button>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </div>
        </div>
      )}

      <LinkedDevicesModal
        open={!!staffService}
        onClose={() => { setModalUser(null); loadStaff() }}
        title={modalUser ? `${modalUser.name} — linked devices` : 'Linked devices'}
        service={staffService ?? myService}
      />
    </div>
  )
}

// ── Push notifications tab ────────────────────────────────────────────────────

interface PushStep { key: string; label: string; ok: boolean; detail: string }

function PushTab() {
  const [steps, setSteps] = useState<PushStep[]>([])
  const [devices, setDevices] = useState<{ id: number; device_type: string; last_used_at: string | null }[]>([])
  const [browser, setBrowser] = useState<{ supported: boolean; permission: string; hasVapid: boolean } | null>(null)
  const [loading, setLoading] = useState(true)
  const [enabling, setEnabling] = useState(false)
  const [testing, setTesting] = useState(false)
  const [results, setResults] = useState<{ device_type: string; ok: boolean; error: string | null }[] | null>(null)

  const check = useCallback(async () => {
    setLoading(true)
    try {
      const [{ data }, b] = await Promise.all([api.get('/push/status'), webPushSupport()])
      setSteps(data.steps ?? []); setDevices(data.devices ?? []); setBrowser(b)
    } catch (e) { toast.error(getError(e)) }
    finally { setLoading(false) }
  }, [])
  useEffect(() => { check() }, [check])

  const removeDevice = async (id: number) => {
    try { await api.delete(`/push/devices/${id}`); setDevices(d => d.filter(x => x.id !== id)) } catch (e) { toast.error(getError(e)) }
  }
  const clearDevices = async () => {
    if (!(await confirmDialog('Remove every device from this list? A browser or phone is added back when it enables notifications or signs in again.'))) return
    try { await api.delete('/push/devices'); forgetPushToken(); await resyncWebPush(); toast.success('List cleared — this browser stays listed'); await check() } catch (e) { toast.error(getError(e)) }
  }

  const enable = async () => {
    setEnabling(true)
    const r = await registerWebPush()
    r.ok ? toast.success('This browser is registered for push.') : toast.error(r.reason ?? 'Could not enable push.')
    setEnabling(false); check()
  }

  const sendTest = async () => {
    setTesting(true); setResults(null)
    try {
      const { data } = await api.post('/push/test')
      setResults(data.results)
    } catch (e: any) {
      toast.error(e.response?.data?.message ?? getError(e))
    } finally { setTesting(false) }
  }

  const serverOk = steps.length > 0 && steps.every((s) => s.ok)
  const Row = ({ ok, label, detail }: { ok: boolean; label: string; detail?: string }) => (
    <li className="flex items-start gap-2 text-sm">
      <span>{ok ? '✅' : '❌'}</span>
      <div><p className={ok ? 'text-gray-800' : 'text-red-700 font-medium'}>{label}</p>
        {detail && <p className="text-xs text-gray-500">{detail}</p>}</div>
    </li>
  )

  if (loading) return <p className="text-sm text-gray-400">Checking push notifications…</p>

  return (
    <div className="space-y-5">
      <NotificationModes />

      <div className="card">
        <div className="card-header"><h3 className="card-title">Server (Firebase)</h3>
          <span className={`text-xs font-semibold ${serverOk ? 'text-green-600' : 'text-red-600'}`}>{serverOk ? 'Ready' : 'Not ready'}</span></div>
        <ul className="card-body space-y-2">
          {steps.map((s) => <Row key={s.key} ok={s.ok} label={s.label} detail={s.detail} />)}
        </ul>
      </div>

      <div className="card">
        <div className="card-header"><h3 className="card-title">This browser</h3></div>
        <div className="card-body space-y-3">
          <ul className="space-y-2">
            <Row ok={!!browser?.supported} label="Browser supports web push" detail={browser?.supported ? '' : 'Needs HTTPS and a modern browser.'} />
            <Row ok={!!browser?.hasVapid} label="Web push key configured" detail={browser?.hasVapid ? '' : 'Set VITE_FIREBASE_VAPID_KEY in the web build.'} />
            <Row ok={browser?.permission === 'granted'} label={`Notification permission: ${browser?.permission}`}
              detail={browser?.permission === 'denied' ? 'Blocked — allow notifications for this site in the browser settings.' : ''} />
          </ul>
          <Button variant="secondary" onClick={enable} loading={enabling}>Enable on this browser</Button>
        </div>
      </div>

      <div className="card">
        <div className="card-header"><h3 className="card-title">Your registered devices</h3><div className="flex items-center gap-3"><span className="text-xs text-gray-400">{devices.length}</span>
          {devices.length > 0 && <button onClick={clearDevices} className="text-xs text-red-500 hover:underline">Clear all</button>}</div></div>
        <div className="card-body space-y-3">
          {devices.length === 0
            ? <p className="text-sm text-gray-500">None yet — click “Enable on this browser”, or sign in on the mobile app.</p>
            : <ul className="text-sm text-gray-700 divide-y divide-gray-50">
                {devices.map((d) => <li key={d.id} className="flex items-center justify-between py-1.5"><span>{d.device_type === 'web' ? '🖥️ Web' : d.device_type === 'ios' ? '📱 iOS' : '📱 Android'}
                  {d.last_used_at ? <span className="text-xs text-gray-400"> · last used {new Date(d.last_used_at).toLocaleString()}</span> : null}</span>
                  <button onClick={() => removeDevice(d.id)} className="text-xs text-red-500 hover:underline" aria-label="Remove device">Remove</button></li>)}
              </ul>}
          <Button onClick={sendTest} loading={testing} disabled={!serverOk || devices.length === 0}>Send test notification</Button>
          {results && (
            <ul className="space-y-1">
              {results.map((r, i) => <Row key={i} ok={r.ok} label={`${r.device_type}: ${r.ok ? 'delivered to Firebase' : 'failed'}`} detail={r.error ?? ''} />)}
            </ul>
          )}
        </div>
      </div>
    </div>
  )
}

// ── Main page ─────────────────────────────────────────────────────────────────

export default function SettingsPage() {
  const isSuper = useIsSuperAdmin()
  const isDesktop = useIsDesktop()
  // Superadmins have no company (so no company details or working hours): profile, display, staff, devices, permissions and push only.
  // A tab shows only for people who can use it: company details, working hours and the mobile layout need settings.view, Staff needs
  // staff.view, Permissions needs roles.view. My Profile, Display, Linked Devices and Push are about the person themselves — always there.
  const me = useCurrentUser()
  const canManageData = !isSuper && (me?.role?.name === 'owner' || !!me?.access_sections?.includes('company_admin'))
  const canSettings = usePermission('settings.view')
  const canStaff = usePermission('staff.view')
  const canRoles = usePermission('roles.view')
  const tabs = useMemo(() => {
    const base = isSuper ? TABS.filter(t => t.id !== 'company' && t.id !== 'hours' && t.id !== 'mobile') : TABS
    // Data cleanup (delete / back up / restore) is for the company owner and company admins only
    const need: Record<string, boolean> = { company: canSettings, hours: canSettings, mobile: canSettings, staff: canStaff, permissions: canRoles, data: canManageData }
    return base.filter(t => need[t.id] ?? true)
  }, [isSuper, canSettings, canStaff, canRoles, canManageData])

  // The open section lives in the URL (?tab=staff) so refresh, links and the browser back button all work.
  const [params, setParams] = useSearchParams()
  const requested = params.get('tab')
  const picked = tabs.find(t => t.id === requested) ?? null
  const tab: TabId = picked?.id ?? tabs[0].id          // desktop always shows a section
  const showMenuOnMobile = !picked                      // mobile: no section chosen → show the menu
  const current = tabs.find(t => t.id === tab)!

  const open = (id: TabId) => setParams({ tab: id })
  const backToMenu = () => setParams({})

  const content = (
    <>
      {tab === 'company'      && <CompanyTab />}
      {tab === 'profile'      && <ProfileTab />}
      {tab === 'display'      && <DisplayTab />}
      {tab === 'staff'        && <StaffTab />}
      {tab === 'devices'      && <DevicesTab />}
      {tab === 'permissions'  && <PermissionsTab />}
      {tab === 'hours'        && <WorkingHoursPanel />}
      {tab === 'push'         && <PushTab />}
      {tab === 'mobile'       && <MobileAppTab />}
      {tab === 'data'         && <DataCleanupTab />}
    </>
  )

  return (
    <div className="space-y-6">
      <div>
        <h1 className="page-title">Settings</h1>
        <p className="page-sub">Company profile, your account and staff</p>
      </div>

      {isDesktop ? (
        /* Desktop / tablet: sticky vertical menu + content */
        <div className="grid grid-cols-[220px_minmax(0,1fr)] gap-8">
          <aside className="self-start sticky top-4">
            <SettingsNav tabs={tabs} active={tab} onChange={open} />
          </aside>
          <section className="min-w-0">
            <h2 className="mb-4 flex items-center gap-2 text-lg font-semibold text-gray-900"><span aria-hidden>{current.icon}</span>{current.label}</h2>
            {content}
          </section>
        </div>
      ) : showMenuOnMobile ? (
        /* Mobile: the menu first … */
        <SettingsNav tabs={tabs} active={null} onChange={open} mobile />
      ) : (
        /* … then the chosen section with a Back button */
        <div className="space-y-4">
          <button onClick={backToMenu} className="inline-flex items-center gap-1 text-sm font-medium text-indigo-600">
            <span aria-hidden>‹</span> Settings
          </button>
          <h2 className="flex items-center gap-2 text-lg font-semibold text-gray-900"><span aria-hidden>{current.icon}</span>{current.label}</h2>
          <div>{content}</div>
        </div>
      )}
    </div>
  )
}
