// System: settings, integrations, billing, support, setup guide.
import { useState, useEffect } from 'react'
import { useAppSelector, usePermission, usePermissionAny, useModule, useAnyModule } from '@/store'
import { ACCOUNTS_NAV } from '@/pages/accounts/accountsNav'
import { useNotificationCounts } from '@/lib/useNotificationCounts'
import { FlatLink, FlatGroup, SectionHeader, GroupHeader, SubLink, NestedAccordion, Accordion, WaSessionSelector } from './primitives'
import { useAccordion } from './accordionContext'
import { SettingsLinks } from './SalesShortMenu'

export default function SystemMenu() {
  const canViewSupport = usePermission('support_tickets.view')
  const { openAccordion, toggle } = useAccordion()

  return (
    <>
        <SectionHeader label="System" />


        <SettingsLinks id="sys-settings" />
        <Accordion
          id="integrations"
          icon="🔌"
          label="Integrations"
          basePaths={['/settings/integrations', '/settings/ai-connections']}
          isOpen={openAccordion === 'integrations'}
          onToggle={() => toggle('integrations')}
        >
          <SubLink to="/settings/integrations/google-sheets" icon="📊" label="Google Sheets" />
          <SubLink to="/settings/integrations/drive" icon="🗂️" label="Drive" />
          <SubLink to="/settings/integrations/calendar" icon="📅" label="Calendar" />
          <SubLink to="/settings/integrations/email" icon="✉️" label="Email" />
          <SubLink to="/settings/ai-connections" end icon="🔗" label="MCP · Connect" />
          <SubLink to="/settings/ai-connections/guide" icon="📖" label="MCP · How to use" />
          <SubLink to="/settings/ai-connections/features" icon="🎛️" label="MCP · Features & controls" />
          <SubLink to="/settings/ai-connections/logs" icon="📜" label="MCP · Activity logs" />
        </Accordion>
        {/* } */}
        <FlatLink to="/plan-purchase" icon="💳" label="Plans & Billing" section="billing" />
        {canViewSupport && <FlatLink to="/support" icon="🎧" label="Support" />}
        <FlatLink to="/setup-guide" icon="🧭" label="Setup Guide" section="setup-guide" />
    </>
  )
}
