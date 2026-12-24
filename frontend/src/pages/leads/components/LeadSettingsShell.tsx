import type { ReactNode } from 'react'
import { NavLink } from 'react-router-dom'
import { usePermission } from '@/store'

// The lead set-up pages in one place: the sidebar has a single "Leads Settings" link, and these tabs switch between the pages.
const TABS: { to: string; label: string; icon: string; manage?: boolean }[] = [
  { to: '/crm/leads/settings', label: 'General', icon: '⚙️' },
  { to: '/crm/leads/settings/rules', label: 'Verification & cover', icon: '✅' },
  { to: '/crm/leads/settings/wa-reply', label: 'WA replies', icon: '💬' },
  { to: '/crm/leads/settings/ignored-numbers', label: 'Ignored numbers', icon: '🚫' },
  { to: '/crm/leads/stages', label: 'Stages', icon: '🧩', manage: true },
  { to: '/crm/leads/priorities', label: 'Priorities', icon: '🚩', manage: true },
  { to: '/crm/leads/categories', label: 'Categories', icon: '📂' },
  { to: '/crm/leads/sources', label: 'Sources', icon: '🧭' },
  { to: '/crm/leads/assignment-rules', label: 'Assignment rules', icon: '📋' },
  { to: '/crm/leads/api', label: 'API integration', icon: '🔌', manage: true },
]

export default function LeadSettingsShell({ children }: { children: ReactNode }) {
  const canManage = usePermission('leads.manage')
  return (
    <div className="space-y-5">
      <nav className="flex flex-wrap gap-2 border-b border-gray-200 pb-3" aria-label="Leads settings">
        {TABS.filter((t) => !t.manage || canManage).map((t) => (
          <NavLink key={t.to} to={t.to} end={t.to === '/crm/leads/settings'}
            className={({ isActive }) => `rounded-full border px-3.5 py-1.5 text-sm transition-colors ${isActive ? 'border-brand-600 font-semibold text-gray-900' : 'border-gray-200 text-gray-500 hover:bg-gray-50'}`}>
            <span className="mr-1">{t.icon}</span>{t.label}
          </NavLink>
        ))}
      </nav>
      {children}
    </div>
  )
}
