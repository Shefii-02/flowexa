import { useEffect, useState } from 'react'
import { api } from '@/api/client'
import { priorityConfig } from '@/utils'

export interface PriorityRow { id: number; key: string; label: string; color: string; sort: number; is_default: boolean; leads: number }

const DEFAULT_KEYS = ['high', 'medium', 'low']   // High → Low, until the company's own order arrives
let cache: PriorityRow[] | null = null
const subs = new Set<() => void>()

/** Puts the company's priority names into the shared `priorityConfig`, so every badge / label in the app shows them. */
function apply(rows: PriorityRow[]) {
  cache = rows
  rows.forEach((r) => {
    const base = priorityConfig[r.key]
    priorityConfig[r.key] = { label: r.label, badge: base?.badge ?? 'badge-gray', dot: base?.dot ?? 'dot-gray' }
  })
  subs.forEach((f) => f())
}

export const reloadLeadPriorities = () => api.get('/leads/priorities').then((r) => apply(r.data.data as PriorityRow[]))

/** The company's own lead priorities (Low / Medium / High prefilled), in their order. */
export function useLeadPriorities() {
  const [rows, setRows] = useState<PriorityRow[] | null>(cache)
  useEffect(() => {
    const f = () => setRows(cache)
    subs.add(f)
    if (!cache) reloadLeadPriorities().catch(() => undefined)
    return () => { subs.delete(f) }
  }, [])
  return { priorities: rows, keys: rows ? rows.map((r) => r.key) : DEFAULT_KEYS }
}
