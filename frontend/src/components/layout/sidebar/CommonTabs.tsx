import { NestedAccordion, SectionHeader } from './primitives'
import { QLink, SettingsLinks } from './SalesShortMenu'
import { useNotificationCounts } from '@/lib/useNotificationCounts'

/** "Attendance & Leave" — the person's own attendance and leave, for every staff member whatever their team or role (so `personal`: no page-permission check). */
export function AttendanceLeaveLinks({ prefix }: { prefix: string }) {
  return (
    <NestedAccordion id={`${prefix}-hr`} icon="🕒" label="Attendance & Leave" basePaths={['/hr/attendance']}>
      <QLink personal to="/hr/attendance" icon="🕒" label="My Attendance" />
      <QLink personal to="/hr/attendance?tab=leave" icon="🌴" label="Leaves" />
    </NestedAccordion>
  )
}

/** The tabs every short menu shares: team chat, tasks, calendar, notes, attendance, and (optionally) integrations + settings. */
export function CommonTabs({ prefix, integrations = true, attendance = true, heading = 'Team & tools' }: { prefix: string; integrations?: boolean; attendance?: boolean; heading?: string }) {
  const { counts } = useNotificationCounts(true)
  return (
    <>
      <SectionHeader label={heading} />
      <QLink top to="/team-chat" icon="🗨️" label="Team Chat" badge={counts.team_chat_unread} badgeTone="red" />
      <QLink top to="/tasks" icon="📋" label="Tasks" badge={counts.tasks_open} />
      <QLink top to="/tasks/calendar" icon="📅" label="Calendar" />
      <NestedAccordion id={`${prefix}-notes`} icon="📝" label="Notes & To-dos" basePaths={['/sticky-notes', '/todo']}>
        <QLink to="/sticky-notes" icon="📝" label="Sticky Notes" badge={counts.sticky_notes} badgeTone="amber" />
        <QLink to="/todo" icon="☑️" label="To-do List" badge={counts.todo_open} />
      </NestedAccordion>
      {attendance && <AttendanceLeaveLinks prefix={prefix} />}
      {integrations && <QLink top to="/settings/integrations" icon="🔌" label="Integrations" />}
      {integrations && <QLink top personal to="/settings/ai-connections" icon="🤖" label="AI connections" />}
      {integrations && <SettingsLinks id={`${prefix}-settings`} />}
    </>
  )
}
