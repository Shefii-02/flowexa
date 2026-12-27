// Phone & tablet layout: a bottom bar (Home + the person's most useful pages + Menu), and a "quick menu" bottom sheet that shows every page they can open as
// a circle icon with its name. "Full menu" opens the usual side menu as a drawer. Desktop keeps the side menu. See lib/useCompactLayout.
import { useEffect, useMemo } from 'react'
import { NavLink, useLocation } from 'react-router-dom'
import { useAppSelector, isSuperAdminRole } from '@/store'
import { SUPERADMIN_NAV } from '@/components/layout/sidebar/SuperAdminMenu'
import { QUICK_LINKS, GROUP_TONES, WORKSPACE_LINK_GROUPS, WORKSPACE_BARS, canOpen, type QuickLink } from './quickLinks'
import { useWorkspace, WORKSPACE_LABELS } from '@/lib/workspace'
import { cn } from '@/utils'

/** The links this person can use, in the order of the quick menu. A superadmin gets the platform pages instead. */
export function useQuickLinks(): { links: QuickLink[]; bar: QuickLink[]; groups: [string, QuickLink[]][] } {
  const user = useAppSelector((s) => s.auth.user) as any
  const isSuper = isSuperAdminRole(user?.role?.name)
  const { active } = useWorkspace()
  return useMemo(() => {
    if (isSuper) {
      const home: QuickLink = { to: '/superadmin', icon: '🏠', label: 'Home', group: 'Platform', tone: 'bg-indigo-100 text-indigo-700' }
      const groups: [string, QuickLink[]][] = [['Platform', [home]]]
      for (const g of SUPERADMIN_NAV) groups.push([g.label, g.items.map((i) => ({ to: i.to, icon: i.icon, label: i.label, group: g.label, tone: 'bg-indigo-100 text-indigo-700' }))])
      const all = groups.flatMap(([, v]) => v)
      const bar = ['/superadmin', '/superadmin/companies', '/superadmin/plans', '/superadmin/support'].map((to) => all.find((l) => l.to === to)).filter(Boolean) as QuickLink[]
      return { links: all, bar, groups }
    }
    // the person's active workspace decides which groups and which bottom-bar pages they get (no workspace yet = everything)
    const groupsForWs = active ? (WORKSPACE_LINK_GROUPS[active] ?? WORKSPACE_LINK_GROUPS.company_admin) : null
    const links = QUICK_LINKS.filter((l) => canOpen(user, l.to) && (!groupsForWs || groupsForWs.includes(l.group)))
    const byTo = new Map(links.map((l) => [l.to, l]))
    const wanted = (active && WORKSPACE_BARS[active]) ? WORKSPACE_BARS[active] : QUICK_LINKS.filter((l) => l.bar !== undefined).sort((a, b) => (a.bar ?? 99) - (b.bar ?? 99)).map((l) => l.to)
    const bar = wanted.map((to) => byTo.get(to)).filter(Boolean).slice(0, 4) as QuickLink[]   // Home first, then the next three they can use
    const order = Object.keys(GROUP_TONES)
    const groups = order.map((g) => [g, links.filter((l) => l.group === g)] as [string, QuickLink[]]).filter(([, v]) => v.length)
    return { links, bar, groups }
  }, [user, isSuper, active])
}

const isActive = (path: string, to: string) => {
  const b = to.split('?')[0]
  return b === '/dashboard' || b === '/superadmin' ? path === b : path === b || path.startsWith(b + '/')
}

export function MobileBottomNav({ onMenu, menuOpen }: { onMenu: () => void; menuOpen: boolean }) {
  const { bar } = useQuickLinks()
  const { pathname } = useLocation()
  return (
    <nav aria-label="Main" className="fixed inset-x-0 bottom-0 z-40 border-t border-gray-200 bg-white/95 backdrop-blur lg:hidden" style={{ paddingBottom: 'env(safe-area-inset-bottom)' }}>
      <ul className="mx-auto flex max-w-2xl items-stretch justify-around">
        {bar.map((l) => {
          const on = isActive(pathname, l.to)
          return (
            <li key={l.to} className="flex-1">
              <NavLink to={l.to} className={cn('flex flex-col items-center gap-0.5 px-1 py-2 text-[11px] font-medium', on ? 'text-brand-700' : 'text-gray-500')}>
                <span className={cn('flex h-7 w-12 items-center justify-center rounded-full text-lg leading-none transition-colors', on && 'bg-brand-100')}>{l.icon}</span>
                <span className="max-w-full truncate">{l.label}</span>
              </NavLink>
            </li>)
        })}
        <li className="flex-1">
          <button type="button" onClick={onMenu} aria-expanded={menuOpen} className={cn('flex w-full flex-col items-center gap-0.5 px-1 py-2 text-[11px] font-medium', menuOpen ? 'text-brand-700' : 'text-gray-500')}>
            <span className={cn('flex h-7 w-12 items-center justify-center rounded-full text-lg leading-none', menuOpen && 'bg-brand-100')}>⋯</span>
            <span>Menu</span>
          </button>
        </li>
      </ul>
    </nav>
  )
}

export function QuickMenuSheet({ open, onClose, onFullMenu }: { open: boolean; onClose: () => void; onFullMenu: () => void }) {
  const { groups } = useQuickLinks()
  const { pathname } = useLocation()
  const ws = useWorkspace()

  useEffect(() => { onClose() }, [pathname]) // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => {
    if (!open) return
    const onKey = (e: KeyboardEvent) => { if (e.key === 'Escape') onClose() }
    document.addEventListener('keydown', onKey)
    return () => document.removeEventListener('keydown', onKey)
  }, [open, onClose])

  if (!open) return null
  return (
    <div className="fixed inset-0 z-[70] lg:hidden" role="dialog" aria-modal="true" aria-label="Quick menu">
      <div className="absolute inset-0 bg-black/40" onClick={onClose} />
      <div className="absolute inset-x-0 bottom-0 max-h-[82vh] overflow-y-auto rounded-t-3xl bg-white px-4 pt-2 shadow-2xl" style={{ paddingBottom: 'calc(1rem + env(safe-area-inset-bottom))' }}>
        <div className="sticky top-0 -mx-4 mb-2 bg-white px-4 pb-2 pt-1">
          <div className="mx-auto mb-2 h-1.5 w-10 rounded-full bg-gray-300" aria-hidden />
          <div className="flex items-center justify-between">
            <h2 className="text-base font-semibold text-gray-900">Quick menu{ws.active ? <span className="ml-2 text-xs font-normal text-gray-400">{WORKSPACE_LABELS[ws.active]}</span> : null}</h2>
            <button type="button" onClick={onClose} aria-label="Close menu" className="rounded-full p-1.5 text-gray-500 hover:bg-gray-100">✕</button>
          </div>
        </div>

        {ws.list.length > 1 && (
          <div className="-mx-1 mb-3 flex gap-2 overflow-x-auto px-1 pb-1" role="tablist" aria-label="Workspace">
            {ws.list.map((k) => (
              <button key={k} type="button" role="tab" aria-selected={ws.active === k} onClick={() => ws.choose(k)}
                className={cn('whitespace-nowrap rounded-full border px-3 py-1 text-xs font-medium', ws.active === k ? 'border-brand-600 bg-brand-600 text-white' : 'border-gray-200 text-gray-600')}>{WORKSPACE_LABELS[k] ?? k}</button>))}
          </div>)}

        {groups.map(([group, items]) => (
          <section key={group} className="mb-4">
            <h3 className="mb-2 text-[11px] font-semibold uppercase tracking-wide text-gray-400">{group}</h3>
            <div className="grid grid-cols-4 gap-x-2 gap-y-4 sm:grid-cols-5 md:grid-cols-6">
              {items.map((l) => {
                const on = isActive(pathname, l.to)
                return (
                  <NavLink key={l.to} to={l.to} className="flex flex-col items-center gap-1.5 text-center">
                    <span className={cn('flex h-14 w-14 items-center justify-center rounded-full text-2xl leading-none shadow-sm ring-2 ring-transparent', l.tone, on && 'ring-brand-500')}>{l.icon}</span>
                    <span className="line-clamp-2 w-full break-words text-[11px] font-medium leading-tight text-gray-700">{l.label}</span>
                  </NavLink>)
              })}
            </div>
          </section>))}

        <button type="button" onClick={onFullMenu} className="mt-1 w-full rounded-xl border border-gray-200 py-2.5 text-sm font-medium text-gray-700 hover:bg-gray-50">Open the full menu</button>
      </div>
    </div>
  )
}
