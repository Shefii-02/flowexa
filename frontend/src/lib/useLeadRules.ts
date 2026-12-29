import { useEffect, useState } from 'react'
import { api } from '@/api/client'

/** The company's lead rules the forms care about (Leads Settings → Admissions & handover). Fetched once and shared; `reloadLeadRules` after saving them. */
export type LeadFormRules = { show_lead_cost: boolean; require_item_on_enroll: boolean }
const DEFAULTS: LeadFormRules = { show_lead_cost: true, require_item_on_enroll: true }
let cache: LeadFormRules | null = null
const subs = new Set<() => void>()

export const reloadLeadRules = () => api.get('/leads/rules').then((r) => {
  cache = { show_lead_cost: r.data?.data?.show_lead_cost !== false, require_item_on_enroll: r.data?.data?.require_item_on_enroll !== false }
  subs.forEach((f) => f())
}).catch(() => undefined)

export function useLeadRules(): LeadFormRules {
  const [rules, setRules] = useState<LeadFormRules>(cache ?? DEFAULTS)
  useEffect(() => {
    const f = () => setRules(cache ?? DEFAULTS)
    subs.add(f)
    if (!cache) void reloadLeadRules()
    return () => { subs.delete(f) }
  }, [])
  return rules
}
