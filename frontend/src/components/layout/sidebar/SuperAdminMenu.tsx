// The platform owner's menu (superadmin): one grouped list, every page once.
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
import { FlatLink, Accordion, SubLink, pathInGroup } from './primitives'
import { useAccordion } from './accordionContext'
import { SettingsLinks } from './SalesShortMenu'

// ── SuperAdmin menu: grouped, each group an accordion (one open at a time is not forced — admins jump between groups) ──
export const SUPERADMIN_NAV: { id: string; section: string; icon: string; label: string; items: { to: string; icon: string; label: string }[] }[] = [
  {
    id: 'sales', section: 'Business', icon: '🎯', label: 'Sales & Companies', items: [
      { to: '/superadmin/demo-requests', icon: '📅', label: 'Demo Requests (CRM)' },
      { to: '/superadmin/service-requests', icon: '🛎️', label: 'Service Requests' },
      { to: '/superadmin/companies', icon: '🏢', label: 'Companies' },
      { to: '/superadmin/expiries', icon: '⏳', label: 'Plan expiry' },
    ]
  },
  {
    id: 'plans', section: 'Business', icon: '📦', label: 'Plans & Pricing', items: [
      { to: '/superadmin/plans', icon: '📦', label: 'Plans' },
      { to: '/superadmin/addons', icon: '🧩', label: 'Add-ons' },
      { to: '/superadmin/coupons', icon: '🎟️', label: 'Coupons' },
      { to: '/superadmin/topup', icon: '💬', label: 'Top-up Packages' },
      { to: '/superadmin/pricing-calculator', icon: '🧮', label: 'Pricing Calculator' },
      { to: '/superadmin/pricing-deck', icon: '🖥️', label: 'Pricing Deck' },
      { to: '/superadmin/pricing-editor', icon: '✏️', label: 'Edit Prices & Content' },
      { to: '/superadmin/presentations', icon: '📽️', label: 'Presentations' },
    ]
  },
  {
    id: 'revenue', section: 'Business', icon: '💰', label: 'Revenue & Billing', items: [
      { to: '/superadmin/revenue', icon: '📈', label: 'Revenue & Payments' },
      { to: '/superadmin/billing', icon: '💰', label: 'Billing' },
      { to: '/superadmin/reports', icon: '📊', label: 'Reports' },
    ]
  },
  {
    id: 'platform', section: 'Platform', icon: '🛠️', label: 'Platform', items: [
      { to: '/superadmin/staff', icon: '👤', label: 'Platform Staff' },
      { to: '/superadmin/permissions', icon: '🔑', label: 'Permissions' },
      { to: '/superadmin/workspaces', icon: '🧭', label: 'Workspaces & Roles' },
      { to: '/superadmin/app-layout', icon: '📱', label: 'Company App Layout' },
      { to: '/superadmin/mobile-modules', icon: '📱', label: 'Mobile App Tiles' },
      { to: '/superadmin/sender-limits', icon: '🚦', label: 'Sender Speed Limits' },
      { to: '/superadmin/prebuilt-templates', icon: '🧩', label: 'Prebuilt Templates' },
      { to: '/superadmin/industry-templates', icon: '🏭', label: 'Business Types / Industries' },
      { to: '/superadmin/agent-playbook-templates', icon: '🗒️', label: 'Agent Playbook Templates' },
    ]
  },
  {
    id: 'ops', section: 'Monitoring', icon: '🩺', label: 'Support & Monitoring', items: [
      { to: '/superadmin/support', icon: '🎧', label: 'Support Desk' },
      { to: '/superadmin/usage', icon: '📊', label: 'Usage Analytics' },
      { to: '/superadmin/api-logs', icon: '📈', label: 'API & Activity' },
      { to: '/superadmin/errors', icon: '🐞', label: 'Error Logs' },
      { to: '/superadmin/system-log', icon: '📜', label: 'System Log' },
      { to: '/superadmin/cron-jobs', icon: '⏰', label: 'Cron Jobs' },
      { to: '/superadmin/failed-jobs', icon: '🧯', label: 'Failed Jobs' },
      { to: '/superadmin/ai-test', icon: '🤖', label: 'AI Response Testing' },
    ]
  },
]

export function SuperAdminGroup({ group }: { group: (typeof SUPERADMIN_NAV)[number] }) {
  const { pathname } = useLocation()
  const active = group.items.some(i => pathInGroup(pathname, i.to))
  const [open, setOpen] = useState(() => {
    try { const v = localStorage.getItem(`sa_nav_${group.id}`); if (v !== null) return v === '1' } catch { /* private mode */ }
    return active
  })
  useEffect(() => { if (active) setOpen(true) }, [active])
  const toggle = () => setOpen(v => { try { localStorage.setItem(`sa_nav_${group.id}`, v ? '0' : '1') } catch { /* ignore */ } return !v })

  return (
    <div>
      <button type="button" onClick={toggle} aria-expanded={open}
        className={cn('w-full flex items-center justify-between px-2 py-2 rounded-xl text-sm font-medium transition-colors',
          open || active ? 'bg-brand-50 text-brand-700' : 'text-gray-700 hover:bg-gray-50 hover:text-gray-900')}>
        <span className="flex items-center gap-2.5"><span className="text-base leading-none">{group.icon}</span><span>{group.label}</span></span>
        <svg className={cn('w-3.5 h-3.5 text-gray-400 transition-transform', open && 'rotate-90')} fill="none" stroke="currentColor" viewBox="0 0 24 24">
          <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M9 5l7 7-7 7" />
        </svg>
      </button>
      {open && (
        <div className="ml-4 pl-2 border-l-2 border-brand-200 mt-1 mb-1 space-y-0.5">
          {group.items.map(i => <SubLink key={i.to} to={i.to} icon={i.icon} label={i.label} />)}
        </div>
      )}
    </div>
  )
}


export default function SuperAdminMenu() {
  const { openAccordion, toggle } = useAccordion()
  return (
    <>
    <FlatLink to="/superadmin" icon="📊" label="Dashboard" end />
    {SUPERADMIN_NAV.map((g, i) => (
      <div key={g.id}>
        {(i === 0 || SUPERADMIN_NAV[i - 1].section !== g.section) && (
          <p className="text-[10px] font-semibold text-gray-400 uppercase tracking-wider px-2 pt-4 pb-1 select-none border-t border-gray-100 mt-2">{g.section}</p>)}
        <SuperAdminGroup group={g} />
      </div>
    ))}
    <p className="text-[10px] font-semibold text-gray-400 uppercase tracking-wider px-2 pt-4 pb-1 select-none border-t border-gray-100 mt-2">System</p>
    <SettingsLinks id="sa-settings" />
    <Accordion
      id="integrations"
      icon="🔌"
      label="Integrations"
      basePaths={['/settings/integrations']}
      isOpen={openAccordion === 'integrations'}
      onToggle={() => toggle('integrations')}
    >
      <SubLink to="/settings/integrations/google-sheets" icon="📊" label="Google Sheets" />
      <SubLink to="/settings/integrations/drive" icon="🗂️" label="Drive" />
      <SubLink to="/settings/integrations/calendar" icon="📅" label="Calendar" />
      <SubLink to="/settings/integrations/email" icon="✉️" label="Email" />
    </Accordion>
    <FlatLink to="/setup-guide" icon="🧭" label="Setup Guide" />
    </>
  )
}
