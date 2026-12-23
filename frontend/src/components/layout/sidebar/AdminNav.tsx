import { SectionHeader, NestedAccordion } from './primitives'
import { QLink } from './SalesShortMenu'
import { AttendanceLeaveLinks } from './CommonTabs'
import { WhatsAppIcon } from '@/components/ui/BrandIcons'

// ── Administrators menu ───────────────────────────────────────────────────────
// Grouped by what an administrator does: Users & access, Company, Integrations, Security, Billing, Data, Help. Short links, media library, sticky notes,
// to-dos, team chat and "Ask in portal" belong to other teams — they stay in the full menu ("Show full menu" at the bottom).
export function AdminNav() {
  return (
    <>
      <QLink top to="/dashboard" icon="🏠" label="Admin Home" />

      <SectionHeader label="Users & access" />
      <NestedAccordion id="a-users" icon="👥" label="Users & access" basePaths={['/staff']}>
        <QLink to="/staff/index" icon="👥" label="Staff" />
        <QLink to="/staff/roles" icon="🛡️" label="Roles & permissions" />
        <QLink to="/staff/access" icon="🔑" label="Staff access" />
        <QLink personal to="/settings/index?tab=devices" icon="📱" label="Linked devices" />
      </NestedAccordion>

      <SectionHeader label="Company" />
      <NestedAccordion id="a-company" icon="🏢" label="Company" basePaths={['/admin/org', '/hr/admin/office']}>
        <QLink personal to="/settings/index?tab=company" icon="🏢" label="Company profile" />
        <QLink to="/hr/admin/office" icon="🕒" label="Working hours & holidays" />
        <QLink to="/admin/org" icon="🗂️" label="Departments & branches" />
        <QLink personal to="/settings/index?tab=display" icon="🎨" label="Display & branding" />
      </NestedAccordion>

      <SectionHeader label="Integrations" />
      <NestedAccordion id="a-integ" icon="🔌" label="Integrations" basePaths={['/settings/integrations', '/settings/ai-connections', '/wa-chat/sessions', '/wa-cloud/phone-numbers', '/wa-chat/api-services']}>
        <QLink to="/settings/integrations" icon="🔌" label="All integrations" />
        <QLink to="/wa-chat/sessions" icon={<WhatsAppIcon size={16} />} label="WhatsApp Chat numbers" />
        <QLink to="/wa-cloud/phone-numbers" icon="☁️" label="WhatsApp Cloud numbers" />
        <QLink to="/settings/integrations/google-sheets" icon="📊" label="Google Sheets" />
        <QLink to="/settings/integrations/drive" icon="🗂️" label="Drive" />
        <QLink to="/settings/integrations/calendar" icon="📅" label="Calendar" />
        <QLink to="/settings/integrations/email" icon="✉️" label="Email" />
        <QLink to="/wa-chat/api-services" icon="🔌" label="API services & tokens" />
        <NestedAccordion id="a-mcp" icon="🤖" label="MCP Connection" basePaths={['/settings/ai-connections']}>
          <QLink personal to="/settings/ai-connections" icon="🔗" label="Connect & instructions" />
          <QLink personal to="/settings/ai-connections/guide" icon="📖" label="How to use" />
          <QLink personal to="/settings/ai-connections/features" icon="🎛️" label="Features & controls" />
          <QLink personal to="/settings/ai-connections/logs" icon="📜" label="Activity logs" />
        </NestedAccordion>
      </NestedAccordion>

      <SectionHeader label="Security" />
      <NestedAccordion id="a-sec" icon="🛡️" label="Security" basePaths={['/admin/audit-log', '/admin/logins', '/admin/security']}>
        <QLink personal to="/admin/audit-log" icon="📜" label="Audit log" />
        <QLink personal to="/admin/logins" icon="🔐" label="Login activity & sessions" />
        <QLink personal to="/admin/security" icon="🧱" label="Security policy" />
        <QLink personal to="/settings/index?tab=permissions" icon="🛡️" label="Permissions" />
      </NestedAccordion>

      <SectionHeader label="Billing" />
      <NestedAccordion id="a-bill" icon="💳" label="Billing" basePaths={['/plan-purchase']}>
        <QLink to="/plan-purchase" icon="📦" label="Plan & usage" />
        <QLink to="/plan-purchase?section=wallet" icon="👛" label="Wallet & recharges" />
      </NestedAccordion>

      <SectionHeader label="Data" />
      <NestedAccordion id="a-data" icon="🧹" label="Data" basePaths={['/admin/export']}>
        <QLink personal to="/settings/index?tab=data" icon="🧹" label="Data cleanup & backup" />
        <QLink personal to="/admin/export" icon="📤" label="Export data" />
      </NestedAccordion>

      <SectionHeader label="Help" />
      <QLink top to="/setup-guide" icon="🧭" label="Setup guide" />
      <QLink top to="/support" icon="🆘" label="Support" />

      <SectionHeader label="My self-service" />
      <AttendanceLeaveLinks prefix="a" />
      <QLink top personal to="/settings/index?tab=profile" icon="👤" label="My profile" />
    </>
  )
}
