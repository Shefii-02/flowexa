// The sections of the Settings page, and which of them a person sees. The Settings page AND the sidebar both read this, so the sidebar's
// Settings sub-links are always exactly the tabs shown inside Settings (nothing missing, nothing extra).
import { useMemo } from 'react'
import { useCurrentUser, usePermission, useIsSuperAdmin } from '@/store'

export const SETTINGS_TABS = [
  { id: 'company',     icon: '🏢', label: 'Company',        desc: 'Business name, logo and details' },
  { id: 'profile',     icon: '👤', label: 'My Profile',     desc: 'Your name, email and password' },
  { id: 'display',     icon: '🖥️', label: 'Display',        desc: 'Look and floating widgets' },
  { id: 'hours',       icon: '🕒', label: 'Working Hours',  desc: 'Lead routing hours, timezone and holidays' },
  { id: 'staff',       icon: '👥', label: 'Staff',          desc: 'Team members and access' },
  { id: 'devices',     icon: '📱', label: 'Linked Devices', desc: 'Phones and browsers signed in' },
  { id: 'permissions', icon: '🛡️', label: 'Permissions',    desc: 'Roles and what each can do' },
  { id: 'push',        icon: '🔔', label: 'Push',           desc: 'Notification preferences' },
  { id: 'mobile',      icon: '📱', label: 'Mobile App',     desc: 'Tabs, profile menu and Explore tiles' },
  { id: 'denied',      icon: '🚫', label: 'Access denied',  desc: 'Where staff hit a permission wall, and how to fix it' },
  { id: 'data',        icon: '🧹', label: 'Data cleanup',   desc: 'Back up, clear and restore your data' },
] as const

export type SettingsTabId = (typeof SETTINGS_TABS)[number]['id']
export type SettingsTabDef = (typeof SETTINGS_TABS)[number]

/**
 * The tabs this person can open. Superadmins have no company (no company details / working hours / mobile layout); company details, working hours
 * and the mobile layout need settings.view, Staff needs staff.view, Permissions needs roles.view, Data cleanup is for the owner / company admins.
 * My Profile, Display, Linked Devices and Push are about the person themselves — always there.
 */
export function useSettingsTabs(): readonly SettingsTabDef[] {
  const isSuper = useIsSuperAdmin()
  const me = useCurrentUser()
  const canManageData = !isSuper && (me?.role?.name === 'owner' || !!me?.access_sections?.includes('company_admin'))
  const canSettings = usePermission('settings.view')
  const canStaff = usePermission('staff.view')
  const canRoles = usePermission('roles.view')
  return useMemo(() => {
    // Staff management lives in Staff, Roles and Staff access — the Settings → Staff tab only duplicated them, so it is no longer offered here
    const base = (isSuper ? SETTINGS_TABS.filter(t => t.id !== 'company' && t.id !== 'hours' && t.id !== 'mobile') : SETTINGS_TABS).filter(t => t.id !== 'staff')
    const need: Record<string, boolean> = { company: canSettings, hours: canSettings, mobile: canSettings, staff: canStaff, permissions: canRoles, data: canManageData, denied: canManageData }
    return base.filter(t => need[t.id] ?? true)
  }, [isSuper, canSettings, canStaff, canRoles, canManageData])
}
