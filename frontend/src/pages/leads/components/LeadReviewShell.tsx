import type { ReactNode } from 'react'
import { NavLink } from 'react-router-dom'
import { usePermission, useModule } from '@/store'
import { useLeadSidebarCounts } from '@/lib/useLeadSidebarCounts'
import { CountBadge } from '@/components/layout/sidebar/primitives'

/** The review pages in one place: the sidebar has a single "Review & Approvals" item, and this vertical list switches between the pages. */
export const REVIEW_PATHS = ['/crm/leads/verification', '/crm/leads/held', '/crm/leads/deleted', '/crm/leads/follow-up-cover', '/crm/leads/temporary-assignments', '/crm/leads/switch-requests', '/crm/leads/transferred-converted', '/crm/leads/hand-over']

export default function LeadReviewShell({ children }: { children: ReactNode }) {
  const canVerify = usePermission('leads.verify')
  const canManage = usePermission('leads.manage')
  const lead = useLeadSidebarCounts(useModule('leads'))
  const tabs: { to: string; label: string; icon: string; show: boolean; badge?: number; tone?: string }[] = [
    { to: '/crm/leads/verification', label: 'Verify Leads', icon: '✅', show: canVerify, badge: lead.verify_pending, tone: 'bg-green-600' },
    { to: '/crm/leads/held', label: 'Lead Review (Held)', icon: '🛂', show: canManage, badge: lead.held, tone: 'bg-amber-500' },
    { to: '/crm/leads/deleted', label: 'Deleted Leads', icon: '🗑️', show: canManage },
    { to: '/crm/leads/follow-up-cover', label: 'Follow-up Cover', icon: '🔄', show: canManage },
    { to: '/crm/leads/temporary-assignments', label: 'Temporary assignments', icon: '🕒', show: canManage },
    { to: '/crm/leads/hand-over', label: 'Hand Over Leads', icon: '🤝', show: canManage },
    { to: '/crm/leads/transferred-converted', label: 'Transferred & Converted', icon: '🎓', show: true },
    { to: '/crm/leads/switch-requests', label: 'Switch Requests', icon: '🔁', show: true, badge: lead.switch_requests, tone: 'bg-rose-600' },
  ]
  return (
    <div className="flex flex-col lg:flex-row gap-5 items-start">
      {/* vertical list on desktop, a scrollable row on small screens */}
      <nav className="w-full lg:w-56 lg:shrink-0 lg:sticky lg:top-4 flex lg:flex-col gap-1 overflow-x-auto lg:overflow-visible card p-2" aria-label="Review and approvals">
        {tabs.filter((t) => t.show).map((t) => (
          <NavLink key={t.to} to={t.to}
            className={({ isActive }) => `flex items-center gap-2 whitespace-nowrap lg:whitespace-normal rounded-lg px-3 py-2 text-sm transition-colors ${isActive ? 'bg-brand-50 text-brand-700 font-medium' : 'text-gray-600 hover:bg-gray-50'}`}>
            <span>{t.icon}</span><span className="flex-1">{t.label}</span><CountBadge n={t.badge} tone={t.tone} />
          </NavLink>
        ))}
      </nav>
      <div className="min-w-0 flex-1">{children}</div>
    </div>
  )
}
