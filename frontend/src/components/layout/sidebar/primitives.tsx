// Shared building blocks of the sidebar: headers, links, accordions. Every menu file under sidebar/ is made of these.
import { useState, useEffect, createContext, useContext } from 'react'
import { NavLink, useNavigate, useLocation } from 'react-router-dom'
import { useAppDispatch, useAppSelector, useIsSuperAdmin, useModule, useAnyModule, usePermission, usePermissionAny } from '@/store'
import { PAGE_PERMS } from '@/lib/pagePermissions'
import { moduleForPath, anyModulesForPath } from '@/lib/modules'
import { logoutThunk } from '@/store/slices'
import { cn, fmt } from '@/utils'
import { toast } from 'react-hot-toast'
import { api } from '@/api/client'
import { ACCOUNTS_NAV } from '@/pages/accounts/accountsNav'
import { useWorkspace } from '@/lib/workspace'
import { useNotificationCounts } from '@/lib/useNotificationCounts'
import { SidebarPrefsContext, useSidebarPrefs } from '../sidebarPrefs'

// ── WA Session picker ─────────────────────────────────────────────────────────
type WaSessionItem = { id: string; name: string; status?: string }

export function WaSessionSelector() {
  const [sessions, setSessions] = useState<WaSessionItem[]>([])
  const [selected, setSelected] = useState(() => localStorage.getItem('wa_session_id') ?? '')

  useEffect(() => {
    api.get('/waha/sessions').then(r => {
      const raw: unknown[] = r.data?.data ?? r.data ?? []
      setSessions(
        (raw as Record<string, string>[]).map(s => ({
          id: s.session_id ?? s.name ?? '',
          name: s.session_name ?? s.name ?? s.session_id ?? '',
          status: s.status,
        })).filter(s => s.id)
      )
    }).catch(() => { })
  }, [])

  const onChange = (id: string) => {
    setSelected(id)
    localStorage.setItem('wa_session_id', id)
    window.dispatchEvent(new Event('wa-session-change'))
  }

  if (sessions.length === 0) return null

  return (
    <div className="px-1 pt-1 pb-2">
      <div className="text-[10px] font-medium text-gray-400 uppercase tracking-wide mb-1 px-1">Active session</div>
      <select
        value={selected}
        onChange={e => onChange(e.target.value)}
        className="w-full text-xs px-2 py-1.5 border border-gray-200 rounded-lg bg-white focus:outline-none focus:ring-1 focus:ring-brand-300 text-gray-700"
      >
        <option value="">All sessions</option>
        {sessions.map(s => (
          <option key={s.id} value={s.id}>
            📱 {s.name}{s.status ? ` · ${s.status}` : ''}
          </option>
        ))}
      </select>
    </div>
  )
}

// A menu entry is shown only when the company's plan or add-ons include the module its URL belongs to.
// (Pages outside every module — dashboard, staff, settings, billing — are always shown.)
export function useEntitled(path: string | undefined): boolean {
  const module = path ? moduleForPath(path) : null
  const has = useModule(module ?? '')
  const anyKeys = path ? anyModulesForPath(path) : null   // e.g. the Flow Builder: any of WA Cloud / Instagram & Messenger / website widget
  const hasAny = useAnyModule(anyKeys ?? [])
  if (anyKeys) return hasAny
  return !module || has
}
const SECTION_MODULES: Record<string, string> = { accounts: 'finance', crm: 'crm', tasks: 'tasks', leads: 'leads', hr: 'hr' }

// ── Section header ─────────────────────────────────────────────────────────────
// `id` ties the caption to a hideable menu section; `hideWhenFlat` drops it in expanded mode, where the group
// renders the same caption itself (so a section never shows its title twice).
export function SectionHeader({ label, id, hideWhenFlat }: { label: string; id?: string; hideWhenFlat?: boolean }) {
  const prefs = useContext(SidebarPrefsContext)
  const has = useModule(id ? SECTION_MODULES[id] ?? '' : '')
  if (id && SECTION_MODULES[id] && !has) return null
  if ((id && prefs.hidden.includes(id)) || (hideWhenFlat && !prefs.accordion)) return null
  return (
    <p className="text-[10px] font-semibold text-gray-400 uppercase tracking-wider px-2 pt-3 pb-1 select-none">
      {label}
    </p>
  )
}

/** A caption for a bundle of menu entries — hidden when the company has none of those features, so no empty headings. */
export function GroupHeader({ label, modules }: { label: string; modules: string[] }) {
  const user = useAppSelector(s => s.auth.user)
  const e = user?.company?.entitlements
  const any = !e || e.all || modules.some(m => e.modules.includes(m))
  if (!any) return null
  return <p className="text-[10px] font-semibold text-gray-400 uppercase tracking-wider px-2 pt-4 pb-1 select-none border-t border-gray-100 mt-2">{label}</p>
}

/** Expanded (non-accordion) group: the small uppercase caption, then its links — no collapsing. */
export const FlatDepth = createContext(0)
export function FlatGroup({ label, extra, children }: { label: string; extra?: React.ReactNode; children: React.ReactNode }) {
  const depth = useContext(FlatDepth)
  return (
    <div>
      <p className={cn('text-[10px] font-semibold text-gray-400 uppercase tracking-wider pt-3 pb-1 select-none', depth ? 'px-4' : 'px-2')}>{label}</p>
      <div className={cn('space-y-0.5', depth ? 'ml-2' : '')}>
        <FlatDepth.Provider value={depth + 1}>{extra}{children}</FlatDepth.Provider>
      </div>
    </div>
  )
}

// ── Flat nav link ──────────────────────────────────────────────────────────────
/** `section` ties the link to a hideable web section (Staff Access / company / platform settings) — hidden when that section is switched off for you. */
export function FlatLink({ to, icon, label, end, section, badge }: { to: string; icon: React.ReactNode; label: string; end?: boolean; section?: string; badge?: number }) {
  const prefs = useContext(SidebarPrefsContext)
  const allowed = usePermissionAny(PAGE_PERMS[to])   // hidden when the person holds none of the permissions that open this page
  if (!useEntitled(to) || !allowed) return null
  if (section && prefs.hidden.includes(section)) return null
  return (
    <NavLink
      to={to}
      end={end}
      className={({ isActive }) =>
        cn(
          'flex items-center gap-2.5 px-2 py-1.5 rounded-lg text-sm transition-colors',
          isActive
            ? 'bg-brand-100 text-brand-700 font-semibold'
            : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900'
        )
      }
    >
      <span className="text-base leading-none w-5 text-center">{icon}</span>
      <span className="flex-1 text-[13px]">{label}</span>
      {!!badge && badge > 0 && <span className="min-w-[18px] h-[18px] px-1 rounded-full bg-red-500 text-white text-[10px] font-semibold flex items-center justify-center">{badge > 99 ? '99+' : badge}</span>}
    </NavLink>
  )
}

export function CountBadge({ n, tone }: { n?: number | null; tone?: string }) {
  if (!n) return null
  return <span className={`min-w-[1.25rem] text-center rounded-full ${tone ?? 'bg-red-500'} text-white text-[10px] font-semibold px-1.5 leading-[1.1rem]`}>{n > 99 ? '99+' : n}</span>
}

// ── Accordion sub-link ─────────────────────────────────────────────────────────
export function SubLink({ to, icon, label, end, badge, badgeTone }: { to: string; icon: React.ReactNode; label: string; end?: boolean; badge?: number | null; badgeTone?: string }) {
  const allowed = usePermissionAny(PAGE_PERMS[to])
  if (!useEntitled(to) || !allowed) return null
  return (
    <NavLink
      to={to}
      end={end}
      className={({ isActive }) =>
        cn(
          'flex items-center gap-2 px-2 py-1.5 rounded-lg text-[13px] transition-colors',
          isActive
            ? 'bg-brand-100 text-brand-700 font-medium'
            : 'text-gray-600 hover:bg-gray-50 hover:text-gray-800'
        )
      }
    >
      <span className="text-sm leading-none w-4 text-center">{icon}</span>
      <span className="flex-1">{label}</span>
      <CountBadge n={badge} tone={badgeTone} />
    </NavLink>
  )
}

/**
 * Does the current page belong to a menu group? Matches whole path segments: '/flow' covers '/flow' and '/flow/x' but NOT '/flow-builders'
 * (a plain startsWith highlighted WA Cloud on the Flow Builders page). A base starting with '=' must match exactly ('=/crm/leads' is the
 * lead list itself, not every page under /crm/leads).
 */
export function pathInGroup(pathname: string, base: string): boolean {
  if (base.startsWith('=')) return pathname === base.slice(1)
  return pathname === base || pathname.startsWith(base.endsWith('/') ? base : base + '/')
}

// ── Nested accordion (depth 1 inside top-level accordion) ─────────────────────
export function NestedAccordion({
  id, icon, label, basePaths, children, defaultOpen, badge,
}: {
  badge?: number | null
  id?: string
  icon: React.ReactNode
  label: string
  basePaths: string[]
  children: React.ReactNode
  defaultOpen?: boolean
}) {
  const location = useLocation()
  const isActive = basePaths.some(p => pathInGroup(location.pathname, p))
  const [open, setOpen] = useState(isActive || (defaultOpen ?? false))

  useEffect(() => {
    if (isActive) setOpen(true)
  }, [location.pathname, isActive])

  const prefs = useContext(SidebarPrefsContext)
  const entitled = useEntitled(basePaths[0])
  if (!entitled) return null
  if (id && prefs.hidden.includes(id)) return null
  if (!prefs.accordion) return <FlatGroup label={label}>{children}</FlatGroup>

  return (
    <div>
      <button
        onClick={() => setOpen(v => !v)}
        className={cn(
          'w-full flex items-center justify-between px-2 py-1.5 rounded-lg text-[13px] font-medium transition-colors',
          isActive || open ? 'text-brand-700' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-900'
        )}
      >
        <span className="flex items-center gap-2">
          <span className="text-sm leading-none w-4 text-center">{icon}</span>
          <span>{label}</span>
          {!open && <CountBadge n={badge} />}
        </span>
        <svg
          className={cn('w-3 h-3 text-gray-400 transition-transform', open && 'rotate-90')}
          fill="none" stroke="currentColor" viewBox="0 0 24 24"
        >
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 5l7 7-7 7" />
        </svg>
      </button>
      {open && (
        <div className="ml-4 pl-2 border-l-2 border-gray-200 mt-0.5 space-y-0.5">
          {children}
        </div>
      )}
    </div>
  )
}

// ── Top-level accordion ────────────────────────────────────────────────────────
export function Accordion({
  id, icon, label, basePaths, isOpen, onToggle, extra, children, badge,
}: {
  badge?: number | null
  id?: string
  icon: React.ReactNode
  label: string
  basePaths: string[]
  isOpen: boolean
  onToggle: () => void
  extra?: React.ReactNode
  children: React.ReactNode
}) {
  const location = useLocation()
  const isActive = basePaths.some(p => pathInGroup(location.pathname, p))
  const prefs = useContext(SidebarPrefsContext)
  const entitled = useEntitled(basePaths[0])
  if (!entitled) return null
  if (id && prefs.hidden.includes(id)) return null
  if (!prefs.accordion) return <FlatGroup label={label} extra={extra}>{children}</FlatGroup>

  return (
    <div>
      <button
        type="button"
        onClick={onToggle}
        className={cn(
          'w-full flex items-center justify-between px-2 py-2 rounded-xl text-sm font-medium transition-colors',
          isOpen || isActive
            ? 'bg-brand-50 text-brand-700'
            : 'text-gray-700 hover:bg-gray-50 hover:text-gray-900'
        )}
      >
        <span className="flex items-center gap-2.5">
          <span className="text-base leading-none">{icon}</span>
          <span>{label}</span>
          {!isOpen && <CountBadge n={badge} />}
        </span>
        <svg
          className={cn('w-3.5 h-3.5 text-gray-400 transition-transform', isOpen && 'rotate-90')}
          fill="none" stroke="currentColor" viewBox="0 0 24 24"
        >
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 5l7 7-7 7" />
        </svg>
      </button>

      <div
        className={cn(
          'overflow-hidden transition-all duration-200 ease-in-out',
          isOpen ? 'max-h-[2000px] opacity-100' : 'max-h-0 opacity-0 pointer-events-none'
        )}
      >
        <div className="ml-4 pl-2 border-l-2 border-brand-200 mt-1 mb-1 space-y-0.5">
          {extra}
          {children}
        </div>
      </div>
    </div>
  )
}

