import { createBackgroundCounts } from './useBackgroundCounts'

export type LeadSidebarCounts = { unassigned?: number; new_assigned?: number; followups_today?: number; followups_missed?: number; new_pending?: number; held?: number; verify_pending?: number; switch_requests?: number }

/** Sidebar Leads badges: unassigned leads · new leads assigned today · today's pending follow-ups — loaded in the background. */
export const useLeadSidebarCounts = createBackgroundCounts<LeadSidebarCounts>('/leads/sidebar-counts')
