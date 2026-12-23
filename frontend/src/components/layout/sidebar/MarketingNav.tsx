import { useEffect, useState } from 'react'
import { usePermissionAny } from '@/store'
import { api } from '@/api/client'
import { useNotificationCounts } from '@/lib/useNotificationCounts'
import { SectionHeader, NestedAccordion } from './primitives'
import { QLink } from './SalesShortMenu'
import { CommonTabs } from './CommonTabs'
import { WhatsAppIcon } from '@/components/ui/BrandIcons'

// ── Marketing team menu ───────────────────────────────────────────────────────
// Organised by what a marketer does, not by channel: Engage → Automate → Grow → Measure. Technical pages (sessions, API, webhooks,
// logs, export) live in one admin-only "Channels & Setup" group. Each link still hides itself when the plan / permissions don't include it.
export function MarketingNav() {
  const { counts } = useNotificationCounts(true)
  const [running, setRunning] = useState(0)
  useEffect(() => {
    api.get('/wa-chat/dashboard').then(r => setRunning(Number(r.data?.campaigns?.running) || 0)).catch(() => { /* module off / no access */ })
  }, [])
  const isAdmin = usePermissionAny(['wa_chat.sessions.manage', 'settings.manage'])   // the marketing role holds neither — only admins see Setup

  return (
    <>
      <QLink top to="/dashboard" icon="🏠" label="Dashboard" />

      <SectionHeader label="Engage" />
      <QLink top to="/inbox" icon="📥" label="Inbox" badge={counts.unread_other} badgeTone="red" />
      <NestedAccordion id="m-campaigns" icon="📢" label="Campaigns" basePaths={['/wa-chat/message-sender', '/wa-cloud/campaigns']}>
        <QLink to="/wa-chat/message-sender" icon={<WhatsAppIcon size={16} />} label="WA Chat campaign" badge={running} badgeTone="amber" />
        <QLink to="/wa-cloud/campaigns" icon="☁️" label="WA Cloud campaign" />
        <QLink to="/wa-chat/message-sender/history" icon="🕐" label="History & reports" />
      </NestedAccordion>
      <NestedAccordion id="m-templates" icon="📝" label="Templates" basePaths={['/wa-chat/templates', '/wa-cloud/templates']}>
        <QLink to="/wa-cloud/templates" icon="☁️" label="WhatsApp Cloud" />
        <QLink to="/wa-chat/templates" icon="📋" label="Quick replies" />
      </NestedAccordion>

      <SectionHeader label="Automate" />
      <NestedAccordion id="m-auto" icon="🤖" label="Automations" basePaths={['/flow-builders', '/instagram/autodm', '/instagram/comments', '/messenger/autodm', '/ai-agent']}>
        <QLink to="/flow-builders" icon="🧭" label="Flow Builder" />
        <QLink to="/instagram/autodm" icon="📸" label="Instagram auto-DM" />
        <QLink to="/messenger/autodm" icon="💭" label="Messenger auto-DM" />
        <QLink to="/instagram/comments" icon="💬" label="Comment replies" />
        <QLink to="/ai-agent/dashboard" icon="🧠" label="AI Agent" />
      </NestedAccordion>
      <QLink top to="/wa-cloud/survey-forms" icon="📋" label="Forms & Surveys" />

      <SectionHeader label="Grow" />
      <NestedAccordion id="m-aud" icon="👥" label="Audiences" basePaths={['/crm/contacts', '/crm/labels', '/crm/segments', '/crm/blacklist']}>
        <QLink to="/crm/contacts" icon="👥" label="Contacts" />
        <QLink to="/crm/labels" icon="🏷️" label="Labels" />
        <QLink to="/crm/segments" icon="🧩" label="Segments" />
        <QLink to="/crm/blacklist" icon="🚫" label="Opt-outs & blacklist" />
      </NestedAccordion>
      <NestedAccordion id="m-ads" icon="📣" label="Ads" basePaths={['/meta-ads']}>
        <QLink to="/meta-ads/dashboard" icon="📊" label="Overview" />
        <QLink to="/meta-ads/campaigns" icon="📣" label="Campaigns" />
        <QLink to="/meta-ads/audiences" icon="🎯" label="Audiences" />
        <QLink to="/meta-ads/lead-ads" icon="🧲" label="Lead ads" />
      </NestedAccordion>
      <NestedAccordion id="m-content" icon="🖼️" label="Content" basePaths={['/wa-chat/media-library', '/short-links']}>
        <QLink to="/wa-chat/media-library" icon="🖼️" label="Media library" />
        <QLink to="/short-links" icon="🔗" label="Short links" />
      </NestedAccordion>

      <SectionHeader label="Measure" />
      <NestedAccordion id="m-reports" icon="📈" label="Reports" basePaths={['/crm/leads/reports', '/crm/leads/sources', '/crm/leads/summary', '/wa-chat/message-sender/history', '/wa-cloud/campaigns', '/meta-ads/insights', '/wa-chat/analytics', '/wa-cloud/analytics', '/wa-cloud/message-logs', '/instagram/insights', '/website-widget/analytics']}>
        <QLink to="/crm/leads/reports" icon="🎯" label="Lead reports" />
        <QLink to="/crm/leads/sources" icon="🧲" label="Lead sources" />
        <QLink to="/crm/leads/summary" icon="📊" label="Leads summary" />
        <QLink to="/wa-chat/message-sender/history" icon="📢" label="WA Chat campaigns" />
        <QLink to="/wa-cloud/campaigns" icon="☁️" label="WA Cloud campaigns" />
        <QLink to="/meta-ads/insights" icon="📣" label="Ads insights" />
        <QLink to="/instagram/insights" icon="📸" label="Instagram insights" />
        <QLink to="/wa-chat/analytics" icon={<WhatsAppIcon size={16} />} label="WA Chat inbox analytics" />
        <QLink to="/wa-cloud/analytics" icon="☁️" label="WA Cloud inbox analytics" />
        <QLink to="/website-widget/analytics" icon="🌐" label="Website chat" />
        <QLink to="/wa-cloud/message-logs" icon="🧾" label="Message logs" />
      </NestedAccordion>

      <CommonTabs prefix="m" />

      {isAdmin && <>
        <SectionHeader label="Admin" />
        <NestedAccordion id="m-setup" icon="⚙️" label="Channels & Setup" basePaths={['/wa-chat/sessions', '/wa-cloud/phone-numbers', '/instagram/accounts', '/messenger/pages', '/website-widget', '/wa-chat/api-services', '/wa-chat/webhook-logs', '/wa-chat/logs', '/wa-chat/export']}>
          <QLink to="/wa-chat/sessions" icon="📱" label="WA Chat sessions" />
          <QLink to="/wa-cloud/phone-numbers" icon="☎️" label="WA Cloud numbers" />
          <QLink to="/instagram/accounts" icon="📸" label="Instagram accounts" />
          <QLink to="/messenger/pages" icon="📄" label="Facebook pages" />
          <QLink to="/website-widget" icon="🌐" label="Website widgets" />
          <QLink to="/wa-chat/api-services" icon="🔌" label="API services" />
          <QLink to="/wa-chat/webhook-logs" icon="🧾" label="Webhook logs" />
          <QLink to="/wa-chat/logs" icon="🛡️" label="Audit log" />
          <QLink to="/wa-chat/export" icon="📤" label="Data export" />
        </NestedAccordion>
      </>}
    </>
  )
}
