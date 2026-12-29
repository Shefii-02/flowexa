import type { TransferRow } from '@/api'

/** The five kinds of transfer — the same split on the Transfer Leads pages, their sidebar links and the Leads page card. */
export type TransferSection = { key: string; icon: string; title: string; hint: string; path: string; match: (r: TransferRow) => boolean }
export const TRANSFER_SECTIONS: TransferSection[] = [
  { key: 'permanent', icon: '🔀', title: 'Transfer for good', hint: 'A manager moved the lead (and its open follow-ups) to someone for good.', path: '/crm/leads/transfers/permanent', match: (r) => r.source === 'handover' && r.type === 'permanent' },
  { key: 'temporary', icon: '🕒', title: 'Temporary assignments', hint: 'Covers for leave or absence — recalled when they end.', path: '/crm/leads/transfers/temporary', match: (r) => r.source === 'handover' && r.type === 'temporary' },
  { key: 'assignment', icon: '🧭', title: 'Assignment transfers', hint: 'An assigned lead transferred from one staff member to another.', path: '/crm/leads/transfers/assignment', match: (r) => r.source === 'assignment' },
  { key: 'switch', icon: '🔁', title: 'Switches', hint: 'Staff asked to move their leads to a colleague (approved or auto-approved).', path: '/crm/leads/switch-leads', match: (r) => r.source === 'switch' },
  { key: 'reassign', icon: '👤', title: 'Reassignments', hint: 'Manual assign, bulk switch, hand-over of someone’s leads, rebalancing.', path: '/crm/leads/transfers/reassign', match: (r) => r.source === 'reassign' },
]
