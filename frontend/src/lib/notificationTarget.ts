// Where a notification leads when it is tapped (the mobile app uses the same `action` values). Used by the bell, the pop-up cards,
// the in-app push toast and — through /go — a tapped browser push.
import { pid } from '@/lib/publicId'

/** Where a notification of this TYPE leads when it carries no (or an unknown) `action` — older notifications already in the bell, and any new type that forgets one. */
const TYPE_TARGET: Record<string, string> = {
  hr_late_clock_in: '/hr/admin/attendance-register', hr_late_clock_out: '/hr/admin/attendance-register', hr_early_clock_out: '/hr/admin/attendance-register',
  hr_break_overrun: '/hr/admin/attendance-register', hr_reopen_request: '/hr/admin/attendance-register', hr_reopen_auto_approved: '/hr/admin/attendance-register',
  hr_regularization: '/hr/admin/attendance-register', hr_leave_request: '/hr/admin/leave', hr_missing_punch: '/hr/attendance', leave_applied: '/hr/attendance?tab=leave',
  instagram: '/instagram/accounts', day_digest: '/crm/team-day', day_report: '/hr/sales-day-reports', day_start: '/my-day', task_reminder: '/tasks',
  expense_claim: '/hr/expense-claims', team_chat_message: '/team-chat', team_chat_mention: '/team-chat', team_chat_report: '/team-chat',
  low_balance: '/plan-purchase?section=wallet', campaign_complete: '/wa-cloud/campaigns', live_chat: '/website-widget/chats', review_received: '/reviews', review_low: '/reviews',
  wa_session_inactive: '/wa-chat', wa_session_restored: '/wa-chat', wa_cloud_handover: '/inbox', switch_request: '/crm/leads/switch-requests',
  admission_split: '/crm/leads', lead_verified: '/crm/leads', service_request: '/superadmin/service-requests',
}

/** Where every notification can always land: the full list, which shows the item itself. */
export const NOTIFICATIONS_PAGE = '/notifications'

/** A type this table does not list yet: its NAME still says what it is about (hr_*, lead_*, wa_*, campaign_* …), so a new type works without a new line here. */
function byTypeName(type: string, x: Record<string, any>): string | null {
  const t = type.toLowerCase()
  if (!t) return null
  if (x.lead_id && (t.includes('lead') || t.includes('sla') || t.includes('admission') || t.includes('handover') || t.includes('verif'))) return `/crm/leads/${pid(x.lead_id)}`
  if (t.startsWith('lead') || t.startsWith('new_lead') || t.includes('sla') || t.includes('handover') || t.includes('handed')) return '/crm/leads?mine=1'
  if (t.includes('switch')) return '/crm/leads/switch-requests'
  if (t.includes('admission') || t.includes('split') || t.includes('verif')) return '/crm/leads'
  if (t.startsWith('team_chat') || t.includes('team_chat')) return '/team-chat'
  if (t.includes('payroll') || t.includes('payslip') || t.includes('salary')) return '/hr/payroll'
  if (t.includes('expense')) return '/hr/expense-claims'
  if (t.includes('leave')) return t.startsWith('hr_') ? '/hr/admin/leave' : '/hr/attendance?tab=leave'
  if (t.startsWith('hr_') || t.includes('attendance') || t.includes('clock') || t.includes('punch') || t.includes('break')) return '/hr/admin/attendance-register'
  if (t.includes('day_report') || t.includes('daily_report')) return '/hr/sales-day-reports'
  if (t.includes('day_digest')) return '/crm/team-day'
  if (t.includes('day_start') || t.includes('my_day')) return '/my-day'
  if (t.includes('task') || t.includes('follow') || t.includes('reminder')) return '/tasks'
  if (t.includes('review') || t.includes('rating')) return '/reviews'
  if (t.includes('instagram') || t.includes('messenger')) return '/instagram/accounts'
  if (t.includes('widget') || t.includes('live_chat')) return '/website-widget/chats'
  if (t.includes('wa_cloud') || t.includes('inbox')) return '/inbox'
  if (t.startsWith('wa_') || t.includes('whatsapp')) return '/wa-chat'
  if (t.includes('campaign') || t.includes('broadcast')) return '/wa-cloud/campaigns'
  if (t.includes('balance') || t.includes('wallet') || t.includes('plan') || t.includes('billing') || t.includes('invoice')) return '/plan-purchase?section=wallet'
  if (t.includes('meta') || t.includes('ads')) return '/meta-ads'
  if (t.includes('service_request')) return '/superadmin/service-requests'
  return null
}

/** The bell's own tab (leads / team / hr / campaign / billing / system) when even the type name says nothing. */
const BY_CATEGORY: Record<string, string> = {
  lead: '/crm/leads?mine=1', team: '/team-chat', hr: '/hr/attendance', campaign: '/wa-cloud/campaigns', billing: '/plan-purchase?section=wallet', system: '/wa-chat',
}

/**
 * Every notification leads somewhere: the page it names (action / url) → its type's page → what the type's NAME implies → its category's page → the
 * Notifications page itself. Never null, so a click can never be "just marked read".
 */
export function notificationTarget(d: Record<string, any> | null | undefined): string {
  const x = d ?? {}
  // the notification may carry the page itself: action: '/reviews' · url: '/instagram/accounts'
  if (typeof x.action === 'string' && x.action.startsWith('/')) return x.action
  const byAction = (() => {
    switch (x.action) {
      case 'open_lead': case 'lead': return x.lead_id ? `/crm/leads/${pid(x.lead_id)}` : '/crm/leads?mine=1'
      case 'ai_handoff_offer':   // the AI is on a website chat or a lead: land where the person can take over
        return x.widget_conversation_id ? `/website-widget/chats?c=${pid(x.widget_conversation_id)}` : x.lead_id ? `/crm/leads/${pid(x.lead_id)}` : '/crm/leads?mine=1'
      case 'open_leads': case 'lead_offer': return '/crm/leads?mine=1'
      case 'open_widget_chat': return x.widget_conversation_id ? `/website-widget/chats?c=${pid(x.widget_conversation_id)}` : '/website-widget/chats'
      case 'open_team_chat': case 'open_team_chat_reports': return '/team-chat'
      case 'open_wallet': return '/plan-purchase?section=wallet'
      case 'open_campaign': return '/wa-cloud/campaigns'
      case 'open_team_day': return '/crm/team-day'                  // the manager's end-of-day digest ("📊 Day sales summary")
      case 'open_my_day': return '/my-day'                          // the morning reminder
      case 'open_tasks': return '/tasks'
      case 'open_day_reports': return '/hr/sales-day-reports'   // the sales end-of-day reports
      case 'open_switch_requests': return '/crm/leads/switch-requests'
      case 'open_leave': return '/hr/attendance?tab=leave'
      case 'open_leave_requests': return '/hr/admin/leave'
      case 'open_attendance': return '/hr/attendance'
      case 'open_attendance_register': return '/hr/admin/attendance-register'   // late clock-in / clock-out, break overrun, reopen & correction requests
      case 'open_expense_claims': return '/hr/expense-claims'
      case 'open_instagram_accounts': return '/instagram/accounts'
      case 'open_wa_cloud_inbox': return '/inbox'
      case 'open_wa_session': return '/wa-chat'
      default: return null
    }
  })()
  if (byAction) return byAction
  if (typeof x.url === 'string' && x.url.startsWith('/')) return x.url
  if (x.type === 'lead_verification_rejected' || (x.lead_id && typeof x.type === 'string' && x.type.startsWith('lead'))) return `/crm/leads/${pid(x.lead_id)}`
  const type = String(x.type ?? '')
  return TYPE_TARGET[type] ?? byTypeName(type, x) ?? BY_CATEGORY[String(x.category ?? '')] ?? NOTIFICATIONS_PAGE
}

/** Go to a page from outside React (a toast created in plain code): same as a router navigation, without a reload. */
export function goTo(to: string): void {
  window.history.pushState({}, '', to)
  window.dispatchEvent(new PopStateEvent('popstate'))
}
