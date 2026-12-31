// Which menu groups each workspace (the topbar dropdown) shows. To change what a team sees, edit ONLY this file;
// to change a group's links, edit its file next to this one (HrMenu.tsx, AccountsMenu.tsx, SalesMenu.tsx …).
export type MenuGroup = 'channels' | 'marketing' | 'sales' | 'accounts' | 'hr' | 'workspace' | 'staff' | 'system'

export const WORKSPACE_GROUPS: Record<string, MenuGroup[]> = {
  company_admin: ['channels', 'marketing', 'sales', 'accounts', 'hr', 'workspace', 'staff', 'system'],
  administrators: ['workspace', 'staff', 'system'],
  sales: ['channels', 'sales', 'workspace'],
  marketing: ['channels', 'marketing', 'workspace'],        // no Sales group: leads/payroll/HR/accounts are not marketing's
  hr: ['hr', 'staff'],                         // the HR team sees HR and the staff list — not Accounts, Sales or the marketing tools (short links, media)
  accounts: ['accounts', 'workspace'],
  rnd: ['workspace'],                          // R&D Lab: only the common tools (tasks, to-do, team chat, notes, links) — system (settings) is always reachable
}

/** System (settings, billing) is always reachable; no workspace yet = everything. */
export const showGroup = (workspace: string | null, group: MenuGroup): boolean =>
  !workspace || (WORKSPACE_GROUPS[workspace] ?? WORKSPACE_GROUPS.company_admin).includes(group) || group === 'system'
