import { useEffect, useState } from 'react'
import { api } from '@/api/client'
import { usePermission } from '@/store'

export interface StaffAgent { id: number; name: string }

/**
 * The people a task / deal / calendar entry can be assigned to. The staff lists are only open to people who may see staff (or the
 * WA Cloud team), so for everyone else — a Sales Agent, say — nothing is requested at all (a refused request showed "Access denied")
 * and the pickers fall back to the person themselves.
 */
export function useStaffAgents(): StaffAgent[] {
  const staffView = usePermission('staff.view')
  const waView = usePermission('wa_cloud.view')
  const [agents, setAgents] = useState<StaffAgent[]>([])
  useEffect(() => {
    if (staffView) {
      api.get('/staff/performance').then((r) => setAgents((r.data?.performance ?? []).map((p: StaffAgent) => ({ id: p.id, name: p.name })))).catch(() => undefined)
    } else if (waView) {
      api.get('/wa-cloud/inbox-analytics/agents').then((r) => setAgents(r.data?.data ?? [])).catch(() => undefined)
    }
  }, [staffView, waView])
  return agents
}
