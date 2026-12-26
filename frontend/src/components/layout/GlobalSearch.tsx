// Top-bar search: type a name or phone number, jump straight to the lead or contact — or a page name ("settings", "verify", "targets") to jump to that menu page. "/" focuses it.
import { useEffect, useRef, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { api } from '@/api/client'
import { pid } from '@/lib/publicId'
import { useAppSelector, isSuperAdminRole } from '@/store'
import { PAGE_SECTIONS } from '@/lib/pagePermissions'
import { moduleForPath, anyModulesForPath } from '@/lib/modules'

// pages that live as tabs / sub-pages and are not in the page catalogue
const EXTRA_PAGES: { path: string; label: string; section: string; perms: string[] }[] = [
  { path: '/crm/leads/settings', label: 'Leads Settings', section: 'Leads', perms: ['leads.view'] },
  { path: '/crm/leads/settings/rules', label: 'Leads Settings · Verification & cover', section: 'Leads', perms: ['leads.manage'] },
  { path: '/crm/leads/settings/wa-reply', label: 'Leads Settings · WA replies', section: 'Leads', perms: ['leads.manage'] },
  { path: '/crm/leads/settings/ignored-numbers', label: 'Leads Settings · Ignored numbers', section: 'Leads', perms: ['leads.view'] },
  { path: '/crm/leads/temporary-assignments', label: 'Temporary assignments', section: 'Leads', perms: ['leads.manage'] },
  { path: '/crm/leads/follow-up-cover', label: 'Follow-up Cover', section: 'Leads', perms: ['leads.manage'] },
  { path: '/crm/leads/switch-requests', label: 'Switch Requests', section: 'Leads', perms: ['leads.view'] },
  { path: '/hr/admin/targets', label: 'Monthly sales targets', section: 'HR', perms: ['hr.manage'] },
]
type PageHit = { path: string; label: string; section: string }

type Hit = { id: number; name: string; phone: string | null; stage?: string; owner?: string | null }

export default function GlobalSearch() {
  const nav = useNavigate()
  const [q, setQ] = useState('')
  const [res, setRes] = useState<{ leads: Hit[]; contacts: Hit[] } | null>(null)
  const [open, setOpen] = useState(false)
  const box = useRef<HTMLDivElement>(null)
  const input = useRef<HTMLInputElement>(null)
  const user = useAppSelector((st) => st.auth.user)

  // the menu pages that match what was typed — only ones this person may open (permission + the company's plan modules)
  const pages: PageHit[] = (() => {
    const t = q.trim().toLowerCase()
    if (t.length < 2) return []
    const admin = isSuperAdminRole(user?.role?.name)
    const perms: string[] = (Array.isArray(user?.permissions) && user!.permissions.length ? user!.permissions : user?.role?.permissions) ?? []
    const ent = user?.company?.entitlements
    const open = (path: string, need: string[]) => {
      if (!admin && need.length > 0 && !need.some((k) => perms.includes(k))) return false
      if (admin || !ent || ent.all) return true
      const mod = moduleForPath(path); const any = anyModulesForPath(path)
      return any ? any.some((m: string) => ent.modules.includes(m)) : !mod || ent.modules.includes(mod)
    }
    const all = [...PAGE_SECTIONS.flatMap((sec) => sec.pages.map((pg) => ({ path: pg.path, label: pg.label, section: sec.section, perms: pg.perms }))), ...EXTRA_PAGES]
    const seen = new Set<string>()
    return all.filter((pg) => (pg.label.toLowerCase().includes(t) || pg.section.toLowerCase().includes(t)) && open(pg.path, pg.perms) && !seen.has(pg.path) && seen.add(pg.path)).slice(0, 8)
  })()

  useEffect(() => {
    if (q.trim().length < 2) { setRes(null); return }
    const t = setTimeout(() => { api.get('/search', { params: { q: q.trim() }, _quiet403: true } as any).then(r => { setRes(r.data); setOpen(true) }).catch(() => setRes(null)) }, 250)
    return () => clearTimeout(t)
  }, [q])
  useEffect(() => {
    const onKey = (e: KeyboardEvent) => { if (e.key === '/' && !/INPUT|TEXTAREA|SELECT/.test((e.target as HTMLElement)?.tagName) && !(e.target as HTMLElement)?.isContentEditable) { e.preventDefault(); input.current?.focus() } }
    const onClick = (e: MouseEvent) => { if (!box.current?.contains(e.target as Node)) setOpen(false) }
    document.addEventListener('keydown', onKey); document.addEventListener('mousedown', onClick)
    return () => { document.removeEventListener('keydown', onKey); document.removeEventListener('mousedown', onClick) }
  }, [])
  const go = (path: string) => { setOpen(false); setQ(''); setRes(null); nav(path) }
  const empty = res && res.leads.length === 0 && res.contacts.length === 0 && pages.length === 0

  return (
    <div ref={box} className="relative hidden sm:block w-64 lg:w-80">
      <input ref={input} value={q} onChange={e => { setQ(e.target.value); setOpen(true) }} onFocus={() => (res || pages.length > 0) && setOpen(true)} onKeyDown={e => { if (e.key === 'Escape') { setOpen(false); input.current?.blur() } }}
        placeholder="Search leads, contacts & pages  ( / )" className="w-full text-sm border border-gray-200 rounded-lg pl-8 pr-2 py-1.5 bg-gray-50 focus:bg-white focus:outline-none focus:ring-2 focus:ring-indigo-200" aria-label="Search leads and contacts" />
      <span className="absolute left-2.5 top-1.5 text-gray-400 text-sm">🔍</span>
      {open && (res || pages.length > 0) && (
        <div className="absolute left-0 right-0 mt-1 z-50 bg-white border border-gray-200 rounded-xl shadow-lg max-h-96 overflow-y-auto py-1">
          {pages.length > 0 && <p className="px-3 pt-1.5 text-[10px] font-semibold uppercase text-gray-400">Pages</p>}
          {pages.map(pg => <button key={pg.path} onClick={() => go(pg.path)} className="w-full text-left px-3 py-1.5 hover:bg-indigo-50 text-sm flex justify-between gap-2">
            <span className="truncate text-gray-900">{pg.label}</span><span className="text-[11px] text-gray-400 whitespace-nowrap">{pg.section}</span></button>)}
          {res && res.leads.length > 0 && <p className="px-3 pt-1.5 text-[10px] font-semibold uppercase text-gray-400">Leads</p>}
          {res?.leads.map(l => <button key={`l${l.id}`} onClick={() => go(`/crm/leads/${pid(l.id)}`)} className="w-full text-left px-3 py-1.5 hover:bg-indigo-50 text-sm flex justify-between gap-2">
            <span className="truncate"><b className="text-gray-900">{l.name}</b> <span className="text-gray-400">{l.phone}</span></span><span className="text-[11px] text-gray-400 whitespace-nowrap">{String(l.stage ?? '').replace('_', ' ')}{l.owner ? ` · ${l.owner}` : ''}</span></button>)}
          {res && res.contacts.length > 0 && <p className="px-3 pt-1.5 text-[10px] font-semibold uppercase text-gray-400">Contacts</p>}
          {res?.contacts.map(c => <button key={`c${c.id}`} onClick={() => go(`/crm/contacts?search=${encodeURIComponent(c.phone || c.name)}`)} className="w-full text-left px-3 py-1.5 hover:bg-indigo-50 text-sm"><b className="text-gray-900">{c.name}</b> <span className="text-gray-400">{c.phone}</span></button>)}
          {empty && <p className="px-3 py-3 text-xs text-gray-400">Nothing matches “{q}”.</p>}
        </div>)}
    </div>
  )
}
