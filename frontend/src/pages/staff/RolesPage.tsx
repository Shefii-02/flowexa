import { useLimit } from '@/lib/planUsage'
import LimitBadge from '@/components/plan/LimitBadge'
import { useEffect, useState, useCallback } from 'react'
import { roleApi, staffAccessApi } from '@/api'
import AccessSectionPicker, { type AccessSection } from './AccessSectionPicker'
import { getError } from '@/utils'
import toast from 'react-hot-toast'
import type { Role, PermissionGroup } from '@/types'
import PagePermissionMatrix from '@/components/permissions/PagePermissionMatrix'
import { Drawer } from '@/components/ui'
import { sectionedGroups } from '@/lib/pagePermissions'

// ── helpers ───────────────────────────────────────────────────────────────────

const PRESET_COLORS = [
  '#6366f1', '#8b5cf6', '#ec4899', '#ef4444',
  '#f97316', '#eab308', '#22c55e', '#14b8a6',
  '#3b82f6', '#64748b',
]

function badgeStyle(color: string) {
  return { backgroundColor: color + '22', color, border: `1px solid ${color}55` }
}

// ── types ─────────────────────────────────────────────────────────────────────

interface FormState {
  name: string
  description: string
  color: string
  permission_ids: Set<number>
}

const emptyForm = (): FormState => ({
  name: '',
  description: '',
  color: '#6366f1',
  permission_ids: new Set(),
})

// ── sub-components ────────────────────────────────────────────────────────────

const RoleCard = ({
  role,
  onView,
  onEdit,
  onDelete,
  onReset,
  resetting,
}: {
  role: Role
  onView: (r: Role) => void
  onEdit: (r: Role) => void
  onDelete: (r: Role) => void
  onReset: (r: Role) => void
  resetting: boolean
}) => (
  <div className="bg-white border border-gray-200 rounded-xl p-4 flex flex-col gap-3 hover:shadow-sm transition-shadow">
    <div className="flex items-start justify-between gap-2">
      <div className="flex items-center gap-2 min-w-0">
        <span
          className="w-3 h-3 rounded-full flex-shrink-0"
          style={{ backgroundColor: role.color }}
        />
        <span className="font-semibold text-gray-900 truncate">{role.label || role.name}</span>
        {role.is_system && (
          <span className="text-[10px] font-medium px-1.5 py-0.5 rounded bg-gray-100 text-gray-500 flex-shrink-0">
            System
          </span>
        )}
      </div>
      <div className="flex gap-1 flex-shrink-0">
        <button
          onClick={() => onView(role)}
          className="p-1.5 rounded hover:bg-gray-100 text-gray-500 hover:text-gray-700 text-xs"
          title="View role"
        >
          👁️
        </button>
        <button
          onClick={() => onEdit(role)}
          className="p-1.5 rounded hover:bg-gray-100 text-gray-500 hover:text-gray-700 text-xs"
          title="Edit role"
        >
          ✏️
        </button>
        {role.is_system && (
          <button
            onClick={() => onReset(role)}
            disabled={resetting}
            className="p-1.5 rounded hover:bg-blue-50 text-gray-400 hover:text-blue-500 text-xs disabled:opacity-40"
            title="Reset permissions to defaults"
          >
            {resetting ? '⏳' : '↺'}
          </button>
        )}
        {!role.is_system && (
          <button
            onClick={() => onDelete(role)}
            className="p-1.5 rounded hover:bg-red-50 text-gray-400 hover:text-red-500 text-xs"
            title="Delete role"
          >
            🗑️
          </button>
        )}
      </div>
    </div>

    {role.description && (
      <p className="text-xs text-gray-500 leading-relaxed">{role.description}</p>
    )}

    <div className="flex items-center justify-between text-xs text-gray-400 pt-1 border-t border-gray-50">
      <span>{role.users_count ?? 0} member{role.users_count !== 1 ? 's' : ''}</span>
      <span>{role.permissions.length} permission{role.permissions.length !== 1 ? 's' : ''}</span>
    </div>
  </div>
)

// ── PermissionMatrix inside the modal ─────────────────────────────────────────

const PermissionMatrix = ({
  groups,
  selected,
  onChange,
  readOnly,
  locked = new Set<string>(),
}: {
  groups: PermissionGroup[]
  selected: Set<number>
  onChange: (next: Set<number>) => void
  readOnly: boolean
  locked?: Set<string>   // permission keys already granted by the ticked access sections — shown ticked and not editable here
}) => {
  // View · Manage (create, edit) · Delete. Ticking Manage or Delete also ticks View (they need it); unticking View clears the other two. Each box can be
  // unticked on its own — View is not forced on.
  const toggle = (id: number, type: 'viewer' | 'manage' | 'delete', allInGroup: PermissionGroup['permissions']) => {
    if (readOnly) return
    const next = new Set(selected)
    const viewerId = allInGroup.find((p) => p.type === 'viewer')?.id
    const manageId = allInGroup.find((p) => p.type === 'manage')?.id
    const deleteId = allInGroup.find((p) => p.type === 'delete')?.id

    if (next.has(id)) {
      next.delete(id)
      if (type === 'viewer') { if (manageId) next.delete(manageId); if (deleteId) next.delete(deleteId) }   // view off → manage + delete off
    } else {
      next.add(id)
      if (type !== 'viewer' && viewerId) next.add(viewerId)   // manage / delete → view on
    }
    onChange(next)
  }

  return (
    <div className="space-y-1 max-h-[50vh] overflow-y-auto pr-1">
      {sectionedGroups(groups).map(([section, sectionGroups]) => (
        <div key={section}>
          <div className="text-[11px] font-semibold uppercase tracking-wide text-gray-400 pt-3 pb-1 px-2">{section}</div>
      {sectionGroups.map((g) => {
        const viewer = g.permissions.find((p) => p.type === 'viewer')
        const manage = g.permissions.find((p) => p.type === 'manage')
        const del = g.permissions.find((p) => p.type === 'delete')
        return (
          <div
            key={g.group}
            className="flex items-center justify-between py-1.5 px-2 rounded hover:bg-gray-50"
          >
            <span className="text-sm text-gray-700 flex-1">{g.group}</span>
            <div className="flex gap-4">
              {/* Viewer */}
              <label className="flex items-center gap-1.5 cursor-pointer">
                <input
                  type="checkbox"
                  className="w-3.5 h-3.5 rounded accent-indigo-500"
                  checked={viewer ? selected.has(viewer.id) || locked.has(viewer.key) : false}
                  disabled={readOnly || !viewer || locked.has(viewer.key)}
                  onChange={() => viewer && toggle(viewer.id, 'viewer', g.permissions)}
                />
                <span className="text-xs text-gray-500">View</span>
              </label>
              {/* Manage */}
              <label className="flex items-center gap-1.5 cursor-pointer">
                <input
                  type="checkbox"
                  className="w-3.5 h-3.5 rounded accent-indigo-500"
                  checked={manage ? selected.has(manage.id) || locked.has(manage.key) : false}
                  disabled={readOnly || !manage || locked.has(manage.key)}
                  onChange={() => manage && toggle(manage.id, 'manage', g.permissions)}
                />
                <span className="text-xs text-gray-500" title="Create and edit">Manage</span>
              </label>
              {/* Delete */}
              <label className="flex items-center gap-1.5 cursor-pointer">
                <input
                  type="checkbox"
                  className="w-3.5 h-3.5 rounded accent-red-500"
                  checked={del ? selected.has(del.id) || locked.has(del.key) : false}
                  disabled={readOnly || !del || locked.has(del.key)}
                  onChange={() => del && toggle(del.id, 'delete', g.permissions)}
                />
                <span className="text-xs text-gray-500">Delete</span>
              </label>
            </div>
          </div>
        )
      })}
        </div>
      ))}
    </div>
  )
}

// ── RoleModal ─────────────────────────────────────────────────────────────────

const RoleModal = ({
  editing,
  groups,
  roles,
  onClose,
  onSaved,
  readOnly = false,
  onEdit,
}: {
  editing: Role | null
  groups: PermissionGroup[]
  roles: Role[]
  onClose: () => void
  onSaved: () => void
  readOnly?: boolean      // view mode: everything shown, nothing editable
  onEdit?: () => void     // view mode: switch to editing this role
}) => {
  const isNew = editing === null
  const isSystem = editing?.is_system ?? false

  const [form, setForm] = useState<FormState>(() => {
    // a new role starts with the "open to everyone" pages ticked (untick any to block them); other permissions start empty
    if (!editing) return { ...emptyForm(), permission_ids: new Set(groups.flatMap((g) => g.permissions).filter((p) => p.key.startsWith('pages.')).map((p) => p.id)) }
    return {
      name: editing.name,
      description: editing.description ?? '',
      color: editing.color ?? '#6366f1',
      permission_ids: new Set(editing.permission_ids ?? []),
    }
  })
  const [saving, setSaving] = useState(false)
  const [copyFrom, setCopyFrom] = useState<string>('')
  const [permView, setPermView] = useState<'group' | 'page'>('group')
  // Default access sections for everyone holding this role (staff can still get their own on top).
  const [sections, setSections] = useState<AccessSection[]>([])
  const [mainMissing, setMainMissing] = useState(false)
  const [acc, setAcc] = useState<{ main: string | null; subs: string[] }>({
    main: (editing as any)?.access_main ?? null, subs: (editing as any)?.access_subs ?? [] })
  const [hrScope, setHrScope] = useState<'company' | 'team'>((editing as any)?.hr_scope ?? 'company')
  useEffect(() => { staffAccessApi.sections().then((r) => setSections(r.data.sections ?? [])).catch(() => {}) }, [])

  // Permissions the ticked access sections already grant (their "Grants N permissions") — locked in both permission tabs so nothing is ticked twice.
  const fromSections = new Set<string>(
    [acc.main, ...acc.subs].filter(Boolean).flatMap((k) => {
      const perms = sections.find((s) => s.key === k)?.permissions ?? []
      return perms.includes('*') ? groups.flatMap((g) => g.permissions).map((p) => p.key) : perms
    }),
  )

  const patch = (partial: Partial<Omit<FormState, 'permission_ids'>>) => {
    if (readOnly) return
    setForm((f) => ({ ...f, ...partial }))
  }

  const handleCopyFrom = (roleId: string) => {
    if (!roleId || readOnly) return
    const src = roles.find((r) => String(r.id) === roleId)
    if (src) {
      setForm((f) => ({ ...f, permission_ids: new Set(src.permission_ids ?? []) }))
    }
    setCopyFrom(roleId)
  }

  const handleSubmit = async () => {
    if (!isSystem && !form.name.trim()) {
      toast.error('Name is required')
      return
    }
    // a new role needs a main access section: it decides the dashboard and menu of everyone who logs in with it
    if (isNew && !isSystem && !acc.main) {
      setMainMissing(true)
      toast.error('Choose a main access section for this role')
      return
    }
    setMainMissing(false)
    setSaving(true)
    try {
      const payload: Record<string, unknown> = {
        description: form.description || null,
        color: form.color,
      }
      if (!isSystem) {
        payload.name = form.name.trim()
        payload.permission_ids = Array.from(form.permission_ids)
        payload.access_main = acc.main
        payload.access_subs = acc.subs
        payload.hr_scope = hrScope
      } else {
        // system roles: only description + color
      }

      if (isNew) {
        await roleApi.create(payload)
        toast.success('Role created')
      } else {
        await roleApi.update(editing!.id, payload)
        toast.success('Role updated')
      }
      onSaved()
      onClose()
    } catch (e) {
      toast.error(getError(e))
    } finally {
      setSaving(false)
    }
  }

  const title = isNew ? 'Create role' : readOnly ? `View — ${editing?.label || editing?.name}` : `Edit — ${editing?.label || editing?.name}`

  return (
    <Drawer
      open
      onClose={onClose}
      title={title}
      size="xl"
      footer={
        readOnly ? (
          <>
            <button onClick={onClose} className="px-4 py-2 text-sm rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-50">Close</button>
            {onEdit && <button onClick={onEdit} className="px-4 py-2 text-sm rounded-lg bg-indigo-600 text-white hover:bg-indigo-700">Edit role</button>}
          </>
        ) : (
          <>
            <button onClick={onClose} className="px-4 py-2 text-sm rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-50">Cancel</button>
            <button onClick={handleSubmit} disabled={saving} className="px-4 py-2 text-sm rounded-lg bg-indigo-600 text-white hover:bg-indigo-700 disabled:opacity-50">
              {saving ? 'Saving…' : isNew ? 'Create role' : 'Save changes'}
            </button>
          </>
        )
      }
    >
      <div className="space-y-4">
          {/* Name */}
          {!isSystem && (
            <div>
              <label className="block text-xs font-medium text-gray-600 mb-1">Role name *</label>
              <input
                className="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400"
                value={form.name}
                readOnly={readOnly}
                onChange={(e) => patch({ name: e.target.value })}
                placeholder="e.g. Sales Lead"
              />
            </div>
          )}

          {/* Description */}
          <div>
            <label className="block text-xs font-medium text-gray-600 mb-1">Description</label>
            <input
              className="w-full border border-gray-200 rounded-lg px-3 py-2 text-sm focus:outline-none focus:ring-2 focus:ring-indigo-400"
              value={form.description}
              readOnly={readOnly}
              onChange={(e) => patch({ description: e.target.value })}
              placeholder="Optional description"
            />
          </div>

          {/* Color */}
          <div>
            <label className="block text-xs font-medium text-gray-600 mb-2">Color</label>
            <div className="flex gap-2 flex-wrap">
              {PRESET_COLORS.map((c) => (
                <button
                  key={c}
                  className="w-6 h-6 rounded-full border-2 transition-transform hover:scale-110"
                  style={{
                    backgroundColor: c,
                    borderColor: form.color === c ? '#111' : 'transparent',
                  }}
                  onClick={() => patch({ color: c })}
                />
              ))}
              <input
                type="color"
                value={form.color}
                onChange={(e) => patch({ color: e.target.value })}
                className="w-6 h-6 rounded cursor-pointer border-0 p-0"
                title="Custom color"
              />
            </div>
          </div>

          {/* Permissions */}
          {!isSystem && (
            <>
              <div className="space-y-2">
                <label className="text-xs font-medium text-gray-600">Access sections <span className="text-red-500">*</span></label>
                <p className="text-xs text-gray-400">Choose one main (required — it sets the login dashboard and menu), tick any extra sub sections. Applied to everyone with this role who has no sections of their own.</p>
                {mainMissing && !acc.main && <p className="text-xs text-red-600">Pick a main section.</p>}
                <AccessSectionPicker compact sections={sections} main={acc.main} subs={acc.subs} onChange={(n) => !readOnly && setAcc(n)} />
              </div>

              <div className="space-y-1">
                <label className="text-xs font-medium text-gray-600">HR data scope</label>
                <select value={hrScope} disabled={readOnly} onChange={(e) => setHrScope(e.target.value as 'company' | 'team')} className="w-full text-sm border border-gray-200 rounded-lg px-2 py-1.5 bg-white">
                  <option value="company">Everyone in the company</option>
                  <option value="team">My team only (themselves + people they oversee)</option>
                </select>
                <p className="text-xs text-gray-400">For HR managers: limits attendance, staff profiles and salaries, day reports and leave balances. Payroll runs stay company-wide, so “my team only” managers can't open them.</p>
              </div>

              <div className="flex items-center justify-between">
                <label className="text-xs font-medium text-gray-600">Permissions</label>
                {roles.filter((r) => r.id !== editing?.id).length > 0 && (
                  <select
                    value={copyFrom}
                    disabled={readOnly}
                    onChange={(e) => handleCopyFrom(e.target.value)}
                    className="text-xs border border-gray-200 rounded px-2 py-1 text-gray-600 focus:outline-none"
                  >
                    <option value="">Copy from role…</option>
                    {roles.filter((r) => r.id !== editing?.id).map((r) => (
                      <option key={r.id} value={String(r.id)}>
                        {r.label || r.name}
                      </option>
                    ))}
                  </select>
                )}
              </div>

              <div className="border border-gray-100 rounded-lg p-2">
                <div className="flex justify-end gap-6 px-2 pb-1 text-[11px] font-medium text-gray-400 uppercase tracking-wide">
                  <span>View</span>
                  <span>Manage</span>
                </div>
                <div className="flex gap-1 mb-2" role="tablist">
                  {([['group', 'By permission'], ['page', 'By page']] as const).map(([id, label]) => (
                    <button key={id} type="button" role="tab" aria-selected={permView === id} onClick={() => setPermView(id)}
                      className={`px-3 py-1 text-xs rounded-full border ${permView === id ? 'bg-indigo-600 text-white border-indigo-600' : 'border-gray-200 text-gray-600'}`}>{label}</button>
                  ))}
                </div>
                <p className="text-[11px] text-gray-400 mb-2">
                  Both tabs edit the same list of permissions — a tick in one shows in the other. Permissions already given by the ticked access sections show ticked and locked.
                </p>
                {permView === 'group' ? (
                  <PermissionMatrix
                    groups={groups}
                    selected={form.permission_ids}
                    onChange={(next) => !readOnly && setForm((f) => ({ ...f, permission_ids: next }))}
                    readOnly={readOnly}
                    locked={fromSections}
                  />
                ) : (
                  <PagePermissionMatrix
                    readOnly={readOnly}
                    locked={Object.fromEntries([...fromSections].map((k) => [k, 'section']))}
                    granted={new Set(groups.flatMap((g) => g.permissions).filter((p) => form.permission_ids.has(p.id)).map((p) => p.key))}
                    labelOf={(k) => groups.flatMap((g) => g.permissions).find((p) => p.key === k)?.label ?? k}
                    has={(k) => groups.some((g) => g.permissions.some((p) => p.key === k))}
                    onToggle={(keys, on) => !readOnly && setForm((f) => {
                      const next = new Set(f.permission_ids)
                      const all = groups.flatMap((g) => g.permissions)
                      keys.forEach((k) => { const id = all.find((p) => p.key === k)?.id; if (id) { on ? next.add(id) : next.delete(id) } })
                      return { ...f, permission_ids: next }
                    })}
                  />
                )}
              </div>
            </>
          )}

          {isSystem && (
            <p className="text-xs text-gray-400 italic">
              System roles have fixed permissions. Only the description and color can be changed.
            </p>
          )}
      </div>
    </Drawer>
  )
}

// ── Main Page ─────────────────────────────────────────────────────────────────

export default function RolesPage() {
  const planLim = useLimit('roles')
  const [roles, setRoles] = useState<Role[]>([])
  const [groups, setGroups] = useState<PermissionGroup[]>([])
  const [loading, setLoading] = useState(true)
  const [editTarget, setEditTarget] = useState<Role | null | undefined>(undefined) // undefined = closed
  const [viewTarget, setViewTarget] = useState<Role | null>(null)                    // read-only drawer
  const [deleting, setDeleting] = useState<Role | null>(null)
  const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null)
  const [resettingId, setResettingId] = useState<number | null>(null)

  const load = useCallback(async () => {
    try {
      const [rolesRes, permsRes] = await Promise.all([
        roleApi.list(),
        roleApi.allPermissions(),
      ])
      setRoles(rolesRes.data.roles ?? [])
      setGroups(permsRes.data.permissions ?? [])
    } catch (e) {
      toast.error(getError(e))
    } finally {
      setLoading(false)
    }
  }, [])

  useEffect(() => {
    load()
  }, [load])

  const handleDelete = async (role: Role) => {
    if (confirmDeleteId !== role.id) {
      setConfirmDeleteId(role.id)
      return
    }
    setDeleting(role)
    try {
      await roleApi.delete(role.id)
      toast.success(`"${role.label || role.name}" deleted`)
      await load()
    } catch (e) {
      toast.error(getError(e))
    } finally {
      setDeleting(null)
      setConfirmDeleteId(null)
    }
  }

  const handleReset = async (role: Role) => {
    setResettingId(role.id)
    try {
      await roleApi.resetPermissions(role.id)
      toast.success(`"${role.label || role.name}" permissions reset to defaults`)
      await load()
    } catch (e) {
      toast.error(getError(e))
    } finally {
      setResettingId(null)
    }
  }

  const companyRoles = roles.filter((r) => !r.is_system)

  return (
    <div className="p-6 mx-auto space-y-8">
      {/* Header */}
      <div className="flex items-center justify-between">
        <div>
          <h1 className="text-xl font-bold text-gray-900">Roles & permissions</h1>
          <p className="text-sm text-gray-500 mt-0.5">
            Define what each role can view and manage.
          </p>
        </div>
        <div className="flex items-center gap-3"><LimitBadge resource="roles" /><button
          onClick={() => planLim.guard() && setEditTarget(null)}
          className="flex items-center gap-2 px-4 py-2 bg-indigo-600 text-white text-sm rounded-lg hover:bg-indigo-700"
        >
          + New role
        </button></div>
      </div>

      {loading ? (
        <div className="text-sm text-gray-400 py-12 text-center">Loading…</div>
      ) : (
        <>
          {/* Company roles */}
          <section>
            <h2 className="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-3">
              Custom roles
            </h2>
            {companyRoles.length === 0 ? (
              <div className="text-sm text-gray-400 border border-dashed border-gray-200 rounded-xl p-8 text-center">
                No custom roles yet. Create one to get started.
              </div>
            ) : (
              <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
                {companyRoles.map((r) => (
                  <RoleCard
                    key={r.id}
                    role={r}
                    onView={setViewTarget}
                    onEdit={setEditTarget}
                    onDelete={(role) => handleDelete(role)}
                    onReset={handleReset}
                    resetting={resettingId === r.id}
                  />
                ))}
              </div>
            )}
          </section>

          {/* Platform system roles are not shown here — this screen manages only
              the roles your company created. */}

          {/* Permission matrix overview table — this company's roles only */}
          {groups.length > 0 && companyRoles.length > 0 && (
            <section>
              <h2 className="text-xs font-semibold text-gray-400 uppercase tracking-wide mb-3">
                Permission overview
              </h2>
              <div className="bg-white border border-gray-200 rounded-xl overflow-hidden">
                <div className="overflow-x-auto">
                  <table className="w-full text-sm">
                    <thead>
                      <tr className="border-b border-gray-100">
                        <th className="text-left px-4 py-2.5 text-xs text-gray-400 font-medium w-48">
                          Permission group
                        </th>
                        {companyRoles.map((r) => (
                          <th
                            key={r.id}
                            className="px-3 py-2.5 text-xs font-medium text-center"
                            style={badgeStyle(r.color)}
                          >
                            {r.label || r.name}
                          </th>
                        ))}
                      </tr>
                    </thead>
                    <tbody>
                      {groups.map((g, gi) => (
                        <tr
                          key={g.group}
                          className={gi % 2 === 0 ? 'bg-white' : 'bg-gray-50'}
                        >
                          <td className="px-4 py-2 text-gray-700 font-medium text-xs">{g.group}</td>
                          {companyRoles.map((r) => {
                            const hasView = g.permissions.some(
                              (p) => p.type === 'viewer' && r.permissions.includes(p.key)
                            )
                            const hasMgmt = g.permissions.some(
                              (p) => p.type === 'manage' && r.permissions.includes(p.key)
                            )
                            const hasDel = g.permissions.some((p) => p.type === 'delete' && r.permissions.includes(p.key))
                            return (
                              <td key={r.id} className="px-3 py-2 text-center">
                                {hasMgmt ? (
                                  <span className="text-green-600 text-xs font-medium">Manage{hasDel ? ' + Delete' : ''}</span>
                                ) : hasDel ? (
                                  <span className="text-red-500 text-xs font-medium">View + Delete</span>
                                ) : hasView ? (
                                  <span className="text-blue-500 text-xs">View</span>
                                ) : (
                                  <span className="text-gray-200 text-xs">—</span>
                                )}
                              </td>
                            )
                          })}
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>
              </div>
            </section>
          )}
        </>
      )}

      {/* Delete confirmation banner */}
      {confirmDeleteId !== null && (
        <div className="fixed bottom-6 left-1/2 -translate-x-1/2 bg-red-600 text-white text-sm rounded-xl px-5 py-3 shadow-lg flex items-center gap-4 z-40">
          <span>
            Delete "{roles.find((r) => r.id === confirmDeleteId)?.label}"? This cannot be undone.
          </span>
          <button
            disabled={!!deleting}
            onClick={() => {
              const r = roles.find((r) => r.id === confirmDeleteId)
              if (r) handleDelete(r)
            }}
            className="px-3 py-1 bg-white text-red-600 rounded-lg font-medium text-xs hover:bg-red-50 disabled:opacity-50"
          >
            {deleting ? 'Deleting…' : 'Confirm delete'}
          </button>
          <button
            onClick={() => setConfirmDeleteId(null)}
            className="text-red-200 hover:text-white"
          >
            ×
          </button>
        </div>
      )}

      {/* View (read-only) drawer */}
      {viewTarget && (
        <RoleModal
          editing={viewTarget}
          groups={groups}
          roles={companyRoles}
          readOnly
          onClose={() => setViewTarget(null)}
          onEdit={() => { setEditTarget(viewTarget); setViewTarget(null) }}
          onSaved={load}
        />
      )}

      {/* Create / Edit drawer */}
      {editTarget !== undefined && (
        <RoleModal
          editing={editTarget}
          groups={groups}
          roles={companyRoles}   // copy-from lists only this company's own roles
          onClose={() => setEditTarget(undefined)}
          onSaved={load}
        />
      )}
    </div>
  )
}
