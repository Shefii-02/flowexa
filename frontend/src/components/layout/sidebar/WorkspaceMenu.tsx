// My workspace: to-do, team chat, sticky notes, short links, Ask in portal.
import { useState, useEffect } from 'react'
import { useAppSelector, usePermission, usePermissionAny, useModule, useAnyModule } from '@/store'
import { ACCOUNTS_NAV } from '@/pages/accounts/accountsNav'
import { useNotificationCounts } from '@/lib/useNotificationCounts'
import { FlatLink, FlatGroup, SectionHeader, GroupHeader, SubLink, NestedAccordion, Accordion, WaSessionSelector } from './primitives'
import { useAccordion } from './accordionContext'

export default function WorkspaceMenu() {
  const { counts: notifCounts } = useNotificationCounts(true)

  return (
    <>
        <SectionHeader label="My workspace" />
        <FlatLink to="/todo" icon="✅" label="To-do list" section="todo" badge={notifCounts.todo_open} />
        <FlatLink to="/team-chat" icon="💬" label="Team chat" section="team-chat" badge={notifCounts.team_chat_unread} />
        <FlatLink to="/sticky-notes" icon="📝" label="Sticky notes" section="sticky-notes" badge={notifCounts.sticky_notes} />
        <FlatLink to="/short-links" icon="🔗" label="Short Links" section="short-links" />

        {/* Personal tools — the same things as the floating buttons, as full pages */}
        <FlatLink to="/ask" icon="✨" label="Ask in portal" section="ask" />
        {/* ── STAFF ── */}
    </>
  )
}
