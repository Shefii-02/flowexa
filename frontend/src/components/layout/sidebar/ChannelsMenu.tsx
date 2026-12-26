// Marketing channels: WA Chat, WA Cloud, AI Agent, Instagram & Messenger, Meta Ads, widgets.
import { useState, useEffect } from 'react'
import { useAppSelector, usePermission, usePermissionAny, useModule, useAnyModule } from '@/store'
import { ACCOUNTS_NAV } from '@/pages/accounts/accountsNav'
import { useNotificationCounts } from '@/lib/useNotificationCounts'
import { useChannelUnread } from '@/lib/useChannelUnread'
import { FlatLink, FlatGroup, SectionHeader, GroupHeader, SubLink, NestedAccordion, Accordion, WaSessionSelector } from './primitives'
import { useAccordion } from './accordionContext'
import { QLink } from './SalesShortMenu'
import { SidebarPrefsContext } from '../sidebarPrefs'
import { useContext } from 'react'
import { WhatsAppIcon } from '@/components/ui/BrandIcons'

/** WA Chat → Flow Chat Button (Baileys numbers, flows, surveys, chats, logs) is built but not in use yet. Set to true to show it in the menu again — the pages and API stay in place either way. */
const SHOW_FLOW_CHAT_BUTTON = false

export default function ChannelsMenu() {
  const sidebarPrefs = useContext(SidebarPrefsContext)
  const canViewWaChat = usePermission('wa_chat.sessions.view')
  const canViewChats = usePermission('wa_chat.chats.view')
  const canViewMsgSend = usePermission('wa_chat.message_sender.view')
  const canViewTpls = usePermission('wa_chat.templates.view')
  const canViewApiKeys = usePermission('wa_chat.api_keys.view')
  const canViewWaCloud = usePermission('wa_cloud.view')
  const canViewWaAgent = usePermission('wa_agent.ai.view')
  const canViewAuto = usePermission('wa_agent.automations.view')
  const canViewKb = usePermission('wa_agent.knowledge.view')
  const canViewPipes = usePermission('wa_agent.pipelines.view')
  const canViewAgLeads = usePermission('wa_agent.leads.view')
  const canViewMetaAds = usePermission('meta_ads.view')
  const canViewReports = usePermission('reports.view')
  const canViewMsgLogs = usePermission('message_logs.view')
  const canViewCamps = usePermission('campaigns.view')
  const canViewSurveys = usePermission('surveys.view')
  const canViewOtp = usePermission('otp.view')
  const { openAccordion, toggle } = useAccordion()
  const unread = useChannelUnread()   // background, after first paint

  return (
    <>
        <GroupHeader label="Marketing" modules={['wa_chat', 'wa_cloud', 'ai_agent', 'social_dm', 'web_widgets', 'meta_ads']} />
        {/* ── WA Chat accordion ── */}
        {/* {canViewWaChat && ( */}
        <Accordion
          id="wa-chat"
          icon={<WhatsAppIcon size={18} />}
          label="WA Chat"
          basePaths={['/wa-chat']}
          isOpen={openAccordion === 'wa-chat'}
          onToggle={() => toggle('wa-chat')}
          extra={<WaSessionSelector />}
        >
          <SubLink to="/wa-chat/dashboard" icon="📊" label="Dashboard" />
          <SubLink to="/wa-chat/sessions" icon="📱" label="Sessions" />
          {/* {canViewChats &&  */}
          <SubLink to="/wa-chat/chats" icon={<WhatsAppIcon size={16} />} label="Chats" />
          <QLink to="/crm/leads?source=wa_chat" icon="🎯" label="Leads" />   {/* the leads that came in through WA Chat — the same list the other channels' "Leads" show */}
          {/* }
          {canViewMsgSend &&  */}
          <SubLink to="/wa-chat/message-sender" icon="📨" label="Create Campaign" end />
          <SubLink to="/wa-chat/message-sender/history" icon="🕐" label="Campaign History" />
          {/* } */}
          {SHOW_FLOW_CHAT_BUTTON && (
            <>
            {/* Baileys button number + its own flow builder, survey forms and activity log */}
            <NestedAccordion id="wa-flow-button" icon="🔘" label="Flow Chat Button" basePaths={['/wa-chat/flow-button']}>
              <SubLink to="/wa-chat/flow-button/number" icon="📱" label="Button Numbers" />
              <SubLink to="/wa-chat/flow-button/chats" icon="💬" label="Chats" />
              <SubLink to="/wa-chat/flow-button/flows" icon="🧭" label="Flow Builder" />
              <SubLink to="/wa-chat/flow-button/surveys" icon="📝" label="Survey Forms" />
              <SubLink to="/wa-chat/flow-button/webhook-log" icon="📡" label="Webhook Log" />
              <SubLink to="/wa-chat/flow-button/activity" icon="🧾" label="Activity Log" />
            </NestedAccordion>
            </>
          )}
          {/* <SubLink to="/wa-chat/plugins" icon="🔌" label="Plugin" /> */}
          {/* <SubLink to="/wa-chat/webhooks" icon="🔗" label="Webhooks" /> */}
          <SubLink to="/wa-chat/webhook-logs" icon="🧾" label="Webhook Logs" />
          {/* {canViewTpls &&  */}
          <SubLink to="/wa-chat/templates" icon="📋" label="Templates" />
          {/* } */}
          {/* the files and media WA Chat uses, in folders (the same shared library, opened on WA Chat's folders) */}
          <SubLink to="/wa-chat/media-library" icon="🖼️" label="Media Library" />
          {/* {canViewApiKeys &&  */}
          <SubLink to="/wa-chat/api-services" icon="🔑" label="API Services" />
          {/* } */}
          <SubLink to="/wa-chat/export" icon="📤" label="Data Export" />
          <SubLink to="/wa-chat/settings" icon="⚙️" label="Settings" />
          <SubLink to="/wa-chat/automations" icon="⚙️" label="Agent Automations" />
          {/* ── ANALYTICS ── */}
          <SectionHeader label="Analytics" />
          <FlatLink to="/wa-chat/analytics" icon="📈" label="Inbox Analytics" />
          <FlatLink to="/wa-chat/logs" icon="🧾" label="Audit Log" />

          {/* Nested AI Agent inside WA Chat */}
          {/* {canViewAuto && ( */}
          {/* <NestedAccordion
          icon="🤖"
          label="AI Agent"
          basePaths={['/wa-chat/automations']}
        >
          <SubLink to="/wa-chat/automations" icon="⚙️" label="Automations" />
        </NestedAccordion> */}
          {/* )} */}
        </Accordion>
        {/* )} */}

        {/* ── WA Cloud accordion ── */}
        {/* {canViewWaCloud && ( */}
        <Accordion
          id="wa-cloud"
          icon="☁️"
          label="WA Cloud"
          badge={unread.wa_cloud}
          basePaths={['/wa-cloud', '/phone-numbers', '/flow']}
          isOpen={openAccordion === 'wa-cloud'}
          onToggle={() => toggle('wa-cloud')}
        >
          <SubLink to="/wa-cloud/dashboard" icon="📊" label="Dashboard" />
          <SubLink to="/wa-cloud/templates" icon="📋" label="WA Templates" />
          {/* {canViewCamps &&  */}
          <SubLink to="/wa-cloud/campaigns" icon="📢" label="Campaign" />
          {/* } */}
          {/* {canViewSurveys &&  */}
          <SubLink to="/wa-cloud/survey-forms" icon="📝" label="Survey Forms" />
          {/* }
          {canViewOtp &&  */}
          <SubLink to="/wa-cloud/api-service" icon="🔑" label="API Service" />
          {/* } */}
          <SubLink to="/wa-cloud/phone-numbers" icon="📱" label="Phone Numbers" />
          <SubLink to="/wa-cloud/automations" icon="⚙️" label="Agent Automations" />
          <SubLink to="/wa-cloud/inbox" icon="📥" label="Inbox" badge={unread.wa_cloud} />
          <QLink to="/crm/leads?source=whatsapp_cloud" icon="🎯" label="Leads" />   {/* the leads that came in through WhatsApp Cloud */}
          <SubLink to="/wa-cloud/settings" icon="⚙️" label="Settings" />

          {/* ── ANALYTICS ── */}
          <SectionHeader label="Analytics" />
          {/* {canViewReports &&  */}
          <FlatLink to="/wa-cloud/analytics" icon="📈" label="Inbox Analytics" />
          {/* } */}
          {/* {canViewMsgLogs &&  */}
          <FlatLink to="/wa-cloud/message-logs" icon="📜" label="Message Logs" />
          {/* } */}
          <FlatLink to="/wa-cloud/audit-log" icon="🧾" label="Audit Log" />

          {/* Nested AI Agent inside WA Cloud */}
          {/* {canViewAuto && ( */}
          {/* <NestedAccordion
          icon="🤖"
          label="AI Agent"
          basePaths={['/wa-cloud/automations']}
        > */}
          {/* <SubLink to="/wa-cloud/automations" icon="⚙️" label="Automations" />
        </NestedAccordion> */}
          {/* )} */}
        </Accordion>
        {/* )} */}

 

        {/* ── Instagram accordion ── */}
        <Accordion
          id="instagram"
          icon="📸"
          label="Instagram"
          badge={unread.instagram}
          basePaths={['/instagram']}
          isOpen={openAccordion === 'instagram'}
          onToggle={() => toggle('instagram')}
        >
          <SubLink to="/instagram/dashboard" icon="📊" label="Dashboard" />
          <SubLink to="/instagram/accounts" icon="🔗" label="Accounts" />
          <SubLink to="/instagram/autodm" icon="🚀" label="AutoDM" />
          <SubLink to="/instagram/flows" icon="🧩" label="Flows" />
          <SubLink to="/instagram/automations" icon="⚡" label="Auto-DM Rules" />
          <SubLink to="/instagram/inbox" icon="💬" label="DM Inbox" badge={unread.instagram} />
          <SubLink to="/instagram/leads" icon="🎯" label="Leads" />
          <SubLink to="/instagram/comments" icon="🗨️" label="Comments" />
          <SubLink to="/instagram/insights" icon="📊" label="Insights" />
        </Accordion>
        {/* ── Facebook Messenger accordion ── */}
        <Accordion
          id="messenger"
          icon="💬"
          label="Messenger"
          badge={unread.messenger}
          basePaths={['/messenger']}
          isOpen={openAccordion === 'messenger'}
          onToggle={() => toggle('messenger')}
        >
          <SubLink to="/messenger/dashboard" icon="📊" label="Dashboard" />
          <SubLink to="/messenger/pages" icon="🔗" label="Pages" />
          <SubLink to="/messenger/autodm" icon="🚀" label="AutoDM" />
          <SubLink to="/messenger/flows" icon="🧩" label="Flows" />
          <SubLink to="/messenger/inbox" icon="📥" label="Inbox" badge={unread.messenger} />
          <SubLink to="/messenger/leads" icon="🎯" label="Leads" />
        </Accordion>

        {/* Catalog is a top-level item now (📦 Catalog under CRM) */}
        {!sidebarPrefs.hidden.includes('website-widget') && (
          <NestedAccordion id="website-widget" icon="🌐" label="Website Widget" badge={unread.website} basePaths={['/website-widget']}>
            <SubLink to="/website-widget" icon="🧩" label="Widgets" end />
            <SubLink to="/website-widget/chats" icon="💬" label="Chats" badge={unread.website} />
            <SubLink to="/website-widget/leads" icon="🎯" label="Leads" />
            <SubLink to="/website-widget/analytics" icon="📊" label="Chat analytics & review" />
          </NestedAccordion>
        )}
         {/* ── Meta Ads accordion ── */}
        {/* {canViewMetaAds && ( */}
        <Accordion
          id="meta-ads"
          icon="📣"
          label="Meta Ads"
          basePaths={['/meta-ads']}
          isOpen={openAccordion === 'meta-ads'}
          onToggle={() => toggle('meta-ads')}
        >
          <SubLink to="/meta-ads/dashboard" icon="📊" label="Dashboard" />
          <SubLink to="/meta-ads/accounts" icon="🏦" label="Ad Accounts" />
          <SubLink to="/meta-ads/campaigns" icon="📢" label="Campaigns" />
          <SubLink to="/meta-ads/audiences" icon="🎯" label="Audience Sets" />
          <SubLink to="/meta-ads/lead-ads" icon="📥" label="Lead Ads" />
          <SubLink to="/meta-ads/creatives" icon="🎨" label="Creative Studio" />
          <SubLink to="/meta-ads/media" icon="🖼️" label="Media Library" />
          <SubLink to="/meta-ads/insights" icon="📊" label="Ads Insight" />
        </Accordion>
        {/* )} */}
        <FlatLink to="/flow-builders" icon="🌿" label="Flow Builders" section="flow-builders" />
         {/* ── AI Agent accordion ── */}
        {/* {canViewWaAgent && ( */}
        <Accordion
          id="wa-agent"
          icon="🧠"
          label="AI Agent"
          basePaths={['/ai-agent']}
          isOpen={openAccordion === 'wa-agent'}
          onToggle={() => toggle('wa-agent')}
        >
          <SubLink to="/ai-agent/dashboard" icon="📊" label="Dashboard" />
          {/* {canViewKb &&  */}
          <SubLink to="/ai-agent/knowledge-base" icon="📚" label="Knowledge Base" />
          {/* } */}

          {/* {canViewPipes &&  */}
          <SubLink to="/ai-agent/pipelines" icon="🔄" label="Pipelines" />
          {/* } */}
          <SubLink to="/ai-agent/agent" icon="🤖" label="Agent & Chat Tester" />
          <SubLink to="/ai-agent/playbook" icon="📖" label="Agents & Playbook" />
          {/* {canViewAgLeads &&  */}
          <SubLink to="/ai-agent/lead-intelligence" icon="🎯" label="Lead Intelligence" />
          {/* } */}
          <SubLink to="/ai-agent/logs" icon="📜" label="Logs" />
          <SubLink to="/ai-agent/settings" icon="🔑" label="Settings & AI Config" />
        </Accordion>
        {/* )} */}
    </>
  )
}
