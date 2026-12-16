// src/pages/staff/StaffAccessPage.tsx
// Per-staff access: prebuilt access sections (one main + any number of sub sections, layered on top of the
// staff member's role) and which channels they may use — the web portal and/or the mobile app.
import { useEffect, useState, useCallback, useMemo } from 'react'
import { useSearchParams } from 'react-router-dom'
import { staffAccessApi, staffAccountAccessApi, authApi, roleApi } from '@/api'
import { Button, EmptyState, Spinner } from '@/components/ui'
import { useAppDispatch, useAppSelector, usePermission } from '@/store'
import { setUser } from '@/store/slices'
import StaffAccountAccessCards, { type AccountRow } from './StaffAccountAccessCards'
import AccessSectionPicker, { sectionAddedPermissions, type AccessSection } from './AccessSectionPicker'
import ExtraPermissionsCard, { type PermDef } from './ExtraPermissionsCard'
import WebScreensCard, { type WebSection } from './WebScreensCard'
import MobileScreensCard, { type MobileScreens, type MobileScreensMeta } from './MobileScreensCard'
import { getError } from '@/utils'
import toast from 'react-hot-toast'
import { decodePid } from '@/lib/publicId'

type Section = AccessSection
type StaffRow = { id: number; name: string; email: string; role?: { label: string } }

const TABS = [
  { id: 'signin', label: '🔑 Sign in & screens' },
  { id: 'sections', label: 'Access sections' },
  { id: 'extra', label: '➕ Additional access' },
  { id: 'role', label: 'Role & permissions' },
  { id: 'accounts', label: 'Connected accounts' },
] as const

export default function StaffAccessPage() {
  const [tab, setTab] = useState<(typeof TABS)[number]['id']>('signin')
  const dispatch = useAppDispatch()
  const meId = useAppSelector((st) => st.auth.user?.id)
  const [loading, setLoading] = useState(true)
  const [syncing, setSyncing] = useState(false)
  const canManageRoles = usePermission('roles.manage')   // the endpoint is for role managers only
  const [staff, setStaff] = useState<StaffRow[]>([])
  const [sections, setSections] = useState<Section[]>([])
  const [accounts, setAccounts] = useState<Record<string, AccountRow[]>>({})
  const [search, setSearch] = useState('')
  const [params] = useSearchParams()
  const [selectedId, setSelectedId] = useState<number | null>(() => decodePid(params.get('staff')))   // /staff/access?staff=u1k9x (or an old plain number) opens that person
  const [busy, setBusy] = useState(false)
  const [portal, setPortal] = useState(true)
  const [mobile, setMobile] = useState(true)
  const [ai, setAi] = useState(true)
  const [main, setMain] = useState<string | null>(null)
  const [subs, setSubs] = useState<string[]>([])
  const [followsRole, setFollowsRole] = useState(true)
  const [extraPerms, setExtraPerms] = useState<string[]>([])
  const [sectionPerms, setSectionPerms] = useState<string[]>([])
  const [permCatalogue, setPermCatalogue] = useState<PermDef[]>([])
  const [roleAccess, setRoleAccess] = useState<{ main: string | null; subs: string[] }>({ main: null, subs: [] })
  const [rolePerms, setRolePerms] = useState<string[]>([])
  const [allPerms, setAllPerms] = useState<string[]>([])
  const [screens, setScreens] = useState<MobileScreens | null>(null)
  const [screensMeta, setScreensMeta] = useState<MobileScreensMeta | null>(null)
  const [webScreens, setWebScreens] = useState<string[] | null>(null)
  const [webSections, setWebSections] = useState<WebSection[]>([])

  useEffect(() => {
    Promise.all([staffAccountAccessApi.options(), staffAccessApi.sections()])
      .then(([o, s]) => { setStaff(o.data.staff ?? []); setAccounts(o.data.accounts ?? {}); setSections(s.data.sections ?? []) })
      .catch((e) => toast.error(getError(e)))
      .finally(() => setLoading(false))
  }, [])

  const load = useCallback((id: number) => {
    setBusy(true)
    staffAccessApi.show(id)
      .then((r) => { setPortal(r.data.portal_access); setMobile(r.data.mobile_access); setAi(r.data.ai_access !== false); setMain(r.data.main ?? null); setSubs(r.data.subs ?? []); setFollowsRole(r.data.follows_role !== false); setExtraPerms(r.data.extra_permissions ?? []); setSectionPerms(r.data.section_permissions ?? []); setPermCatalogue(r.data.permission_catalogue ?? []); setRoleAccess(r.data.role_access ?? { main: null, subs: [] }); setRolePerms(r.data.role_permissions ?? []); setAllPerms(r.data.all_permissions ?? []); setScreens(r.data.mobile_screens ?? null); setScreensMeta({ tab_labels: r.data.tab_labels ?? {}, profile_item_labels: r.data.profile_item_labels ?? {}, catalogue: r.data.catalogue ?? [] }); setWebScreens(r.data.web_screens?.sections ?? null); setWebSections(r.data.web_sections ?? []) })
      .catch((e) => toast.error(getError(e)))
      .finally(() => setBusy(false))
  }, [])
  useEffect(() => { if (selectedId) load(selectedId) }, [selectedId, load])

  const filtered = useMemo(
    () => staff.filter((s) => !search || `${s.name} ${s.email}`.toLowerCase().includes(search.toLowerCase())),
    [staff, search],
  )
  const selected = staff.find((s) => s.id === selectedId) ?? null

  // Re-apply the current permission catalogue to every role (what a new release added or removed), then re-read this person's access.
  const refreshPermissions = async () => {
    if (!selectedId) return
    setSyncing(true)
    try {
      const r = await roleApi.syncCatalogue()
      toast.success(r.data?.message ?? 'Permissions refreshed')
      load(selectedId)
      if (selectedId === meId) authApi.me().then((m) => dispatch(setUser(m.data.user))).catch(() => undefined)
    } catch (e) { toast.error(getError(e)) } finally { setSyncing(false) }
  }

  // Every card saves on its own: pass only the fields that card owns.
  const [savingKey, setSavingKey] = useState<string | null>(null)
  const saveCard = async (key: string, payload: Parameters<typeof staffAccessApi.update>[1], done: string) => {
    if (!selectedId) return
    setSavingKey(key)
    try {
      await staffAccessApi.update(selectedId, payload); toast.success(done)
      // changing your own access: re-read it now so the menu and pages follow at once
      if (selectedId === meId) authApi.me().then((r) => dispatch(setUser(r.data.user))).catch(() => undefined)
    }
    catch (e) { toast.error(getError(e)) }
    finally { setSavingKey(null) }
  }
  const cardSave = (key: string, payload: Parameters<typeof staffAccessApi.update>[1], done: string) => (
    <div className="flex justify-end pt-1"><Button size="sm" loading={savingKey === key} onClick={() => saveCard(key, payload, done)}>Save</Button></div>
  )

  if (loading) return <div className="flex justify-center py-24"><Spinner size="lg" /></div>

  return (
    <div className="space-y-5">
      <div>
        <h1 className="page-title">Staff Access</h1>
        <p className="page-sub">Give each staff member a main access section and any sub sections, and choose whether they can use the web portal and the mobile app. Sections add to what their role already allows. You can also limit them to specific WhatsApp sessions, numbers and connected accounts.</p>
      </div>

      <div className="grid grid-cols-1 lg:grid-cols-[280px_1fr] gap-5">
        <div className="card">
          <div className="card-header"><input className="input" placeholder="Search staff..." value={search} onChange={(e) => setSearch(e.target.value)} /></div>
          <div className="max-h-[70vh] overflow-y-auto">
            {filtered.length === 0 ? <EmptyState icon="👤" title="No staff found" /> : filtered.map((s) => (
              <button key={s.id} onClick={() => setSelectedId(s.id)}
                className={`w-full text-left px-4 py-3 border-b border-gray-100 hover:bg-gray-50 ${selectedId === s.id ? 'bg-brand-50' : ''}`}>
                <p className="text-sm font-medium text-gray-900">{s.name}</p>
                <p className="text-xs text-gray-400">{s.email} {s.role ? `· ${s.role.label}` : ''}</p>
              </button>
            ))}
          </div>
        </div>

        <div className="space-y-5">
          {!selected ? (
            <div className="card"><div className="card-body"><EmptyState icon="🔐" title="Select a staff member" desc="Pick someone from the list to manage their access." /></div></div>
          ) : busy ? (
            <div className="flex justify-center py-16"><Spinner /></div>
          ) : (
            <>
              <div className="flex flex-wrap gap-1.5" role="tablist">
                {TABS.map((t) => (
                  <button key={t.id} type="button" role="tab" aria-selected={tab === t.id} onClick={() => setTab(t.id)}
                    className={`px-3 py-1.5 text-xs rounded-full border ${tab === t.id ? 'bg-brand-500 text-white border-brand-500' : 'border-gray-200 text-gray-600 hover:bg-gray-50'}`}>{t.label}</button>
                ))}
              </div>

              {tab === 'signin' && <>
              <div className="card">
                <div className="card-header"><h3 className="card-title">Where {selected.name} can sign in</h3></div>
                <div className="card-body space-y-2">
                  <label className="flex items-center gap-2 text-sm text-gray-700"><input type="checkbox" checked={portal} onChange={(e) => setPortal(e.target.checked)} /> 🖥️ Web portal</label>
                  <label className="flex items-center gap-2 text-sm text-gray-700"><input type="checkbox" checked={mobile} onChange={(e) => setMobile(e.target.checked)} /> 📱 Mobile app</label>
                  <label className="flex items-center gap-2 text-sm text-gray-700"><input type="checkbox" checked={ai} onChange={(e) => setAi(e.target.checked)} /> 🤖 AI apps (Claude)</label>
                  <p className="text-xs text-gray-400">Owners are never locked out.</p>
                  {cardSave('channels', { portal_access: portal, mobile_access: mobile, ai_access: ai }, 'Sign-in access saved.')}
                </div>
              </div>

              {portal && <><WebScreensCard name={selected.name} value={webScreens} sections={webSections} onChange={setWebScreens} />{cardSave('web', { web_screens: webScreens === null ? null : { sections: webScreens } }, 'Web menu saved.')}</>}
              {mobile && screensMeta && <><MobileScreensCard name={selected.name} value={screens} meta={screensMeta} onChange={setScreens} />{cardSave('mobile', { mobile_screens: screens }, 'Mobile screens saved.')}</>}
              </>}

              {tab === 'sections' && <>
              <div className="card">
                <div className="card-header"><h3 className="card-title">Access sections</h3><span className="text-xs text-gray-400">Choose one main, tick any extra sub sections</span></div>
                <div className="card-body space-y-3">
                  <div className="space-y-1.5 text-sm text-gray-700">
                    <label className="flex items-center gap-2"><input type="radio" checked={followsRole} onChange={() => { setFollowsRole(true); setMain(roleAccess.main); setSubs(roleAccess.subs) }} />
                      Follow the role{selected.role ? ` (${selected.role.label})` : ''} — updates automatically when the role or its sections change</label>
                    <label className="flex items-center gap-2"><input type="radio" checked={!followsRole} onChange={() => setFollowsRole(false)} /> Custom sections for {selected.name}</label>
                  </div>
                  <div className={followsRole ? 'opacity-60 pointer-events-none' : ''} aria-disabled={followsRole}>
                    <AccessSectionPicker sections={sections} main={main} subs={subs} onChange={(n) => { setMain(n.main); setSubs(n.subs) }} />
                  </div>
                  {cardSave('sections', followsRole ? { follow_role: true } : { main, subs }, 'Access sections saved.')}
                </div>
              </div>
              </>}

              {tab === 'extra' && <>
              <ExtraPermissionsCard name={selected.name} catalogue={permCatalogue} fromRole={rolePerms} fromSections={sectionPerms} value={extraPerms} onChange={setExtraPerms} />
              {cardSave('extra', { extra_permissions: extraPerms }, 'Extra permissions saved.')}
              </>}

              {tab === 'role' && <>
              {(() => {
                const keys = [...(main ? [main] : []), ...subs]
                const { all, added } = sectionAddedPermissions(sections, keys, rolePerms, allPerms)
                return (
                  <div className="card">
                    <div className="card-header"><h3 className="card-title">Role &amp; permissions</h3>
                      <span className="text-xs text-gray-400">{selected.role?.label ?? 'No role'} + chosen sections</span></div>
                    <div className="card-body space-y-3">
                      <p className="text-sm text-gray-700">
                        Role gives <b>{rolePerms.length}</b> permission{rolePerms.length === 1 ? '' : 's'};
                        the chosen sections add <b>{all ? 'every remaining' : added.length}</b>{all ? '' : ' more'}.
                      </p>
                      {added.length > 0 && (
                        <div className="flex flex-wrap gap-1.5 max-h-40 overflow-y-auto">
                          {added.map((p) => <span key={p} className="text-[11px] px-2 py-0.5 rounded-full bg-green-50 text-green-700 border border-green-200">+ {p}</span>)}
                        </div>
                      )}
                      <p className="text-xs text-gray-400">Change the role's own permissions under Roles.</p>
                      {canManageRoles && (
                        <div className="bg-blue-50 border border-blue-200 rounded-xl p-3 text-xs text-blue-700 flex items-start justify-between gap-3" data-testid="refresh-permissions">
                          <p>
                            <strong>Refresh permissions</strong> re-applies the current permission catalogue to every role — picking up permissions that were added or removed by a new release.
                            System roles return to their factory defaults; custom roles keep their selections minus any permission that no longer exists.
                          </p>
                          <button onClick={refreshPermissions} disabled={syncing}
                            className="flex-shrink-0 text-xs px-3 py-1.5 rounded-lg bg-white border border-blue-300 text-blue-700 hover:bg-blue-100 disabled:opacity-40 transition-colors">
                            {syncing ? '⏳ Refreshing…' : '⟳ Refresh permissions'}
                          </button>
                        </div>
                      )}
                    </div>
                  </div>
                )
              })()}
              </>}

              {tab === 'accounts' && <>
              <div>
                <h2 className="text-base font-semibold text-gray-900">Connected accounts</h2>
                <p className="text-sm text-gray-500">Restrict {selected.name} to specific WA Chat sessions, WA Cloud numbers, Instagram or Meta Ads accounts. Leave a type unchecked to keep full access to it.</p>
              </div>
              <StaffAccountAccessCards staffId={selected.id} staffName={selected.name} roleLabel={selected.role?.label} accounts={accounts} />
              </>}
            </>
          )}
        </div>
      </div>
    </div>
  )
}
