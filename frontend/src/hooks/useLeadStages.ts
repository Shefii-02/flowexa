import { useEffect, useState } from 'react'
import { api } from '@/api/client'
import { stageConfig } from '@/utils'

export interface StageRow { id: number; key: string; label: string; color: string; type: 'open' | 'won' | 'lost'; sort: number; is_default: boolean; leads: number }

const DEFAULT_KEYS = ['new', 'contacted', 'follow_up', 'enrolled', 'lost']
let cache: StageRow[] | null = null
const subs = new Set<() => void>()

/** Puts the company's stage names into the shared `stageConfig`, so every badge / label in the app shows them. */
function apply(rows: StageRow[]) {
  cache = rows
  rows.forEach((r) => {
    const base = stageConfig[r.key]
    stageConfig[r.key] = { label: r.label, color: base?.color ?? 'text-gray-600', badge: base?.badge ?? 'badge-gray' }
  })
  subs.forEach((f) => f())
}

export const reloadLeadStages = () => api.get('/leads/stages').then((r) => apply(r.data.data as StageRow[]))

/** The company's own lead stages (built-ins prefilled), in their order. `keys` is the built-in five until the list arrives. */
export function useLeadStages() {
  const [rows, setRows] = useState<StageRow[] | null>(cache)
  useEffect(() => {
    const f = () => setRows(cache)
    subs.add(f)
    if (!cache) reloadLeadStages().catch(() => undefined)
    return () => { subs.delete(f) }
  }, [])
  return { stages: rows, keys: rows ? rows.map((r) => r.key) : DEFAULT_KEYS }
}
