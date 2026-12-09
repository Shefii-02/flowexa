// Staff, roles, access and the media library.
import { useState, useEffect } from 'react'
import { useAppSelector, usePermission, usePermissionAny, useModule, useAnyModule } from '@/store'
import { ACCOUNTS_NAV } from '@/pages/accounts/accountsNav'
import { useNotificationCounts } from '@/lib/useNotificationCounts'
import { FlatLink, FlatGroup, SectionHeader, GroupHeader, SubLink, NestedAccordion, Accordion, WaSessionSelector } from './primitives'
import { useAccordion } from './accordionContext'

export default function StaffMenu() {
  const canViewStaff = usePermission('staff.view')
  const canViewRoles = usePermission('roles.view')

  return (
    <>
        <SectionHeader label="Staff" />
        {/* {canViewStaff &&  */}
        <FlatLink to="/staff/index" icon="👤" label="Staff" section="staff" />
        {/* Assignment Rules now lives under Leads → Advanced */}
        {/* {canViewRoles &&  */}
        <FlatLink to="/staff/roles" icon="🎭" label="Roles" section="roles" />
        <FlatLink to="/staff/access" icon="🧩" label="Staff Access" section="staff-access" />
        {/* } */}


        <FlatLink to="/media-library" icon="🖼️" label="Media Library" section="media-library" />

        {/* ── SYSTEM ── */}
    </>
  )
}
