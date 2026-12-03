// Where a notification leads when it is tapped (the mobile app uses the same `action` values). Used by the bell, the pop-up cards,
// the in-app push toast and — through /go — a tapped browser push.
import { pid } from '@/lib/publicId'

export function notificationTarget(d: Record<string, any> | null | undefined): string | null {
  const x = d ?? {}
  switch (x.action) {
    case 'open_lead': return x.lead_id ? `/crm/leads/${pid(x.lead_id)}` : '/crm/leads?mine=1'
    case 'open_leads': case 'lead_offer': case 'ai_handoff_offer': return '/crm/leads?mine=1'
    case 'open_widget_chat': return x.widget_conversation_id ? `/website-widget/chats?c=${pid(x.widget_conversation_id)}` : '/website-widget/chats'
    case 'open_team_chat': return '/team-chat'
    case 'open_wallet': return '/plan-purchase?section=wallet'
    case 'open_campaign': return '/wa-cloud/campaigns'
    default: return null
  }
}

/** Go to a page from outside React (a toast created in plain code): same as a router navigation, without a reload. */
export function goTo(to: string): void {
  window.history.pushState({}, '', to)
  window.dispatchEvent(new PopStateEvent('popstate'))
}
