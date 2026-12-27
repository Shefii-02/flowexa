import type { ReactNode } from 'react'
import { NavLink } from 'react-router-dom'
import { usePermission } from '@/store'

// The lead set-up pages in one place: the sidebar has a single "Leads Settings" link, and these tabs switch between the pages.
const TABS: { to: string; label: string; icon: string; manage?: boolean; perm?: string }[] = [
  { to: '/crm/leads/settings', label: 'General', icon: '⚙️' },
  { to: '/crm/leads/settings/rules', label: 'Verification & cover', icon: '✅' },
  { to: '/crm/leads/settings/wa-reply', label: 'WA replies', icon: '💬' },
  { to: '/crm/leads/settings/ignored-numbers', label: 'Ignored numbers', icon: '🚫' },
  { to: '/crm/leads/stages', label: 'Stages', icon: '🧩', manage: true },
  { to: '/crm/leads/priorities', label: 'Priorities', icon: '🚩', manage: true },
  { to: '/crm/leads/categories', label: 'Categories', icon: '📂' },
  { to: '/crm/leads/sources', label: 'Sources', icon: '🧭' },
  { to: '/crm/leads/assignment-rules', label: 'Assignment rules', icon: '📋', perm: 'lead_assignment.manage' },
  { to: '/crm/leads/api', label: 'API integration', icon: '🔌', manage: true },
]

export default function LeadSettingsShell({ children }: { children: ReactNode }) {
  const canManage = usePermission('leads.manage')
  const canAssign = usePermission('lead_assignment.manage')   // the assignment rules answer only to this permission on the server
  return (
    <div className="flex flex-col lg:flex-row gap-5 items-start">
      {/* settings list — a vertical sidebar on desktop, a scrollable row on small screens */}
      <nav className="w-full lg:w-56 lg:shrink-0 lg:sticky lg:top-4 flex lg:flex-col gap-1 overflow-x-auto lg:overflow-visible card p-2" aria-label="Leads settings">
        {TABS.filter((t) => (!t.manage || canManage) && (!t.perm || canAssign)).map((t) => (
          <NavLink key={t.to} to={t.to} end={t.to === '/crm/leads/settings'}
            className={({ isActive }) => `whitespace-nowrap lg:whitespace-normal rounded-lg px-3 py-2 text-sm transition-colors ${isActive ? 'bg-brand-50 text-brand-700 font-medium' : 'text-gray-600 hover:bg-gray-50'}`}>
            <span className="mr-2">{t.icon}</span>{t.label}
          </NavLink>
        ))}
      </nav>
      <div className="min-w-0 flex-1">{children}</div>
    </div>
  )
}
