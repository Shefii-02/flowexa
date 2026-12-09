import { useMemo, useState } from 'react'
import { PAGE_SECTIONS } from '@/lib/pagePermissions'

/**
 * Every inner page of the app, section by section, with the permission that opens it. Ticking a page grants that permission — to a role
 * (Roles editor) or to one person (Staff Access → Additional access). Pages whose permission already comes from elsewhere are ticked and locked.
 */
export default function PagePermissionMatrix({ granted, locked = {}, labelOf, has, onToggle, readOnly }: {
  granted: Set<string>                      // permission keys currently ticked (the role's / the person's extra)
  locked?: Record<string, string>           // permission key → where it already comes from ("role", "section")
  labelOf: (key: string) => string          // human label of a permission key
  has?: (key: string) => boolean            // whether a permission exists in the catalogue (to offer Manage / Delete beside a page)
  onToggle: (keys: string[], on: boolean) => void
  readOnly?: boolean
}) {
  const [q, setQ] = useState('')
  const sections = useMemo(() => PAGE_SECTIONS.map(s => ({
    ...s, pages: s.pages.filter(pg => !q || `${s.section} ${pg.label} ${pg.perms.join(' ')}`.toLowerCase().includes(q.toLowerCase())),
  })).filter(s => s.pages.length > 0), [q])

  // one permission can open several pages (e.g. every Leads page needs leads.view) — ticking one ticks the others that share it
  const sharedWith = useMemo(() => {
    const m = new Map<string, number>()
    PAGE_SECTIONS.forEach(s => s.pages.forEach(pg => pg.perms[0] && m.set(pg.perms[0], (m.get(pg.perms[0]) ?? 0) + 1)))
    return m
  }, [])
  const on = (perms: string[]) => perms.length > 0 && perms.some(k => granted.has(k) || locked[k])
  const isOn = (k: string) => granted.has(k) || !!locked[k]
  // the area of a page's opening permission: leads.view → leads · accounts.read → accounts. Its Manage / Delete are `<area>.manage` / `<area>.delete`.
  const areaOf = (k: string) => (/\.(view|read)$/.test(k) ? k.replace(/\.(view|read)$/, '') : null)

  return (
    <div className="space-y-3" data-testid="page-permission-matrix">
      <p className="text-xs text-gray-500">Each page is opened by one permission. Pages that share a permission switch together — the note beside a page says how many.</p>
      <input className="input" placeholder="Search pages…" value={q} onChange={e => setQ(e.target.value)} />
      <div className="max-h-[50vh] overflow-y-auto pr-1 space-y-4">
        {sections.map(s => {
          const gated = s.pages.filter(pg => pg.perms.length > 0)
          const allKeys = [...new Set(gated.map(pg => pg.perms[0]))]
          const allOn = allKeys.length > 0 && allKeys.every(k => granted.has(k) || locked[k])
          return (
            <div key={s.section}>
              <label className="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-gray-500 mb-1">
                {!readOnly && allKeys.length > 0 && <input type="checkbox" checked={allOn} onChange={e => onToggle(allKeys.filter(k => !locked[k]), e.target.checked)} />}
                {s.section}
              </label>
              {s.pages.map(pg => {
                const free = pg.perms.length === 0
                const from = pg.perms.map(k => locked[k]).find(Boolean)
                return (
                  <label key={pg.path} className={`flex items-center gap-2 py-1 pl-5 text-sm ${free || from ? 'text-gray-400' : 'text-gray-800'}`}>
                    <input type="checkbox" disabled={readOnly || free || !!from} checked={free || on(pg.perms)}
                      onChange={e => { const v = pg.perms[0]; const a = areaOf(v); onToggle(e.target.checked ? [v] : [v, ...(a ? [`${a}.manage`, `${a}.delete`].filter(k => has?.(k)) : [])], e.target.checked) }} />
                    <span className="flex-1">{pg.label}</span>
                    {!free && (() => {
                      const a = areaOf(pg.perms[0]); if (!a) return null
                      return (['manage', 'delete'] as const).map(kind => {
                        const k = `${a}.${kind}`
                        if (!has?.(k)) return null
                        return (
                          <label key={kind} className={`flex items-center gap-1 text-[11px] ${kind === 'delete' ? 'text-red-600' : 'text-gray-600'}`} title={kind === 'manage' ? 'Create and edit' : 'Delete'}>
                            <input type="checkbox" disabled={readOnly || !!locked[k]} checked={isOn(k)}
                              onChange={e => onToggle(e.target.checked ? [k, pg.perms[0]] : [k], e.target.checked)} />
                            {kind === 'manage' ? 'Manage' : 'Delete'}
                          </label>
                        )
                      })
                    })()}
                    {free
                      ? <span className="text-[10px] px-1.5 py-0.5 rounded bg-gray-100">everyone</span>
                      : <span className="text-[10px] text-gray-400 truncate max-w-[40%]" title={pg.perms.join(', ')}>{labelOf(pg.perms[0])}{(sharedWith.get(pg.perms[0]) ?? 0) > 1 ? ` · shared by ${sharedWith.get(pg.perms[0])} pages` : ''}{from ? ` · from ${from}` : ''}</span>}
                  </label>
                )
              })}
            </div>
          )
        })}
        {sections.length === 0 && <p className="text-sm text-gray-400">No page matches.</p>}
      </div>
    </div>
  )
}
