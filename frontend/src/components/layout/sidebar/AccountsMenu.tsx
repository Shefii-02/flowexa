// Accounts: every page comes from pages/accounts/accountsNav.ts.
import { useState, useEffect } from 'react'
import { useAppSelector, usePermission, usePermissionAny, useModule, useAnyModule } from '@/store'
import { ACCOUNTS_NAV } from '@/pages/accounts/accountsNav'
import { useNotificationCounts } from '@/lib/useNotificationCounts'
import { FlatLink, FlatGroup, SectionHeader, GroupHeader, SubLink, NestedAccordion, Accordion, WaSessionSelector } from './primitives'
import { useAccordion } from './accordionContext'

export default function AccountsMenu() {
  const canAccManage = usePermission('accounts.manage')
  const canAccPayroll = usePermission('accounts.payroll')
  const canViewAccounts = usePermission('accounts.read') || canAccManage
  const accountsMenu = (() => {
    const items = ACCOUNTS_NAV.filter(n => !n.needs || (n.needs === 'payroll' ? canAccPayroll : canAccManage))
    const done = new Set<string>()
    return items.map(n => {
      if (!n.group) return <SubLink key={n.path || 'dashboard'} to={n.path ? `/accounts/${n.path}` : '/accounts'} icon={n.icon} label={n.label} end={!n.path} />
      if (done.has(n.group)) return null
      done.add(n.group)
      return (
        <NestedAccordion key={n.group} icon={n.groupIcon ?? '📁'} label={n.group} basePaths={Array.from(new Set(items.filter(x => x.group === n.group).map(x => `/accounts/${x.path.split('/')[0]}`)))}>
          {items.filter(x => x.group === n.group).map(x => <SubLink key={x.path} to={`/accounts/${x.path}`} icon={x.icon} label={x.label} />)}
        </NestedAccordion>
      )
    })
  })()
  return (
    <>
        {/* ── ACCOUNTS ── */}
        {canViewAccounts && (
          <>
            <NestedAccordion id="accounts" icon="🧮" label="Accounts" basePaths={['/accounts']}>
              {accountsMenu}
            </NestedAccordion>
          </>
        )}
    </>
  )
}
