import { useSyncExternalStore } from 'react'
import { useAppSelector } from '@/store'

/** The "workspace" a person is working in — one of their access sections. It decides the sidebar and the home dashboard (same as the app). */
export const WORKSPACE_LABELS: Record<string, string> = {
  company_admin: 'Company Admin', administrators: 'Administrators', sales: 'Sales Team',
  marketing: 'Marketing Team', hr: 'HR Team', accounts: 'Accounts Team', rnd: 'R&D Lab',
}
const KEY = 'home_workspace'
const listeners = new Set<() => void>()
const read = () => { try { return localStorage.getItem(KEY) } catch { return null } }
const subscribe = (fn: () => void) => { listeners.add(fn); return () => { listeners.delete(fn) } }

/** The services a workspace needs: it is offered only when the company's plan has at least one of them. Company Admin and Administrators are not tied to a service. */
const WORKSPACE_MODULES: Record<string, string[]> = {
  sales: ['crm', 'leads', 'tasks'],
  marketing: ['wa_chat', 'wa_cloud', 'ai_agent', 'social_dm', 'web_widgets', 'meta_ads'],
  hr: ['hr'],
  accounts: ['finance'],
}

/**
 * "Additional access": permissions given to one person on top of their role and sections (they arrive inside `user.permissions`).
 * Holding any of these opens that workspace even when the person has no access section for it.
 */
const WORKSPACE_ACCESS: Record<string, string[]> = {
  sales: ['leads.manage', 'leads.view_all', 'leads.verify', 'lead_assignment.manage'],
  marketing: ['campaigns.manage', 'wa_chat.message_sender.manage', 'meta_ads.manage', 'templates.manage'],
  hr: ['hr.manage', 'hr.attendance.view_all', 'hr.leave.approve'],
  accounts: ['accounts.manage', 'accounts.payroll', 'accounts.read'],
  administrators: ['staff.manage', 'roles.manage', 'settings.manage'],
}

const planHas = (user: any, key: string): boolean => {
  const need = WORKSPACE_MODULES[key]
  if (!need) return true
  const e = user?.company?.entitlements
  if (!e || e.all) return true   // no plan yet, or everything open
  return need.some((m) => (e.modules ?? []).includes(m))
}

/** { active, list, choose } — `active` is null until the person has any access section. */
export function useWorkspace() {
  const user = useAppSelector((s) => s.auth.user) as any
  const saved = useSyncExternalStore(subscribe, read, () => null)
  const isSuper = user?.role?.name === 'superadmin' || user?.role?.name === 'superadmin_staff'
  const perms: string[] = Array.isArray(user?.permissions) && user.permissions.length ? user.permissions : (user?.role?.permissions ?? [])
  // 1) the person's access sections  2) + workspaces their additional access opens  3) − workspaces the plan does not include
  const fromSections = ((user?.access_sections ?? []) as string[]).filter((k) => WORKSPACE_LABELS[k])
  // Only permissions given to this one person ON TOP count — a Sales Team section already carries e.g. the message-sender permission, which must not open Marketing.
  // A person with no access section at all keeps the old rule (every permission they hold).
  const extra: string[] = Array.isArray(user?.extra_permissions) ? user.extra_permissions : []
  const accessPerms = fromSections.length > 0 && Array.isArray(user?.extra_permissions) ? extra : perms
  const fromAccess = Object.keys(WORKSPACE_ACCESS).filter((k) => WORKSPACE_ACCESS[k].some((p) => accessPerms.includes(p)))
  // − workspaces the platform owner switched off for every company
  const hiddenByPlatform: string[] = user?.company?.hidden_workspaces ?? []
  const list = [...new Set([...fromSections, ...fromAccess])].filter((k) => isSuper || (planHas(user, k) && !hiddenByPlatform.includes(k)))
  // Opens on Company Admin when the person has it (the dashboard they already know), otherwise on their main section.
  const active = list.includes(saved ?? '') ? (saved as string) : list.includes('company_admin') ? 'company_admin' : list[0] ?? null
  const choose = (key: string) => { try { localStorage.setItem(KEY, key) } catch { /* private mode */ } listeners.forEach((f) => f()) }
  return { active, list, choose }
}
