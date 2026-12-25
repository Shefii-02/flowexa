// The Flow Chat Button pages work on one connected number at a time; this keeps the list and the chosen number in step across pages.
import { useCallback, useEffect, useState, useSyncExternalStore } from 'react'
import { baileysButtonsApi, type BbNumber } from '@/api'

const KEY = 'bb_number_id'
const read = (): number | null => { try { const v = localStorage.getItem(KEY); return v ? Number(v) : null } catch { return null } }
let selected: number | null = read()
const subs = new Set<() => void>()

export function useBbNumber() {
  const [numbers, setNumbers] = useState<BbNumber[]>([])
  const [loading, setLoading] = useState(true)
  const [limit, setLimit] = useState(3)
  const id = useSyncExternalStore(cb => { subs.add(cb); return () => { subs.delete(cb) } }, () => selected)

  const reload = useCallback(() => baileysButtonsApi.numbers.list().then(r => { setNumbers(r.data.numbers); setLimit(r.data.limit) }).catch(() => undefined).finally(() => setLoading(false)), [])
  useEffect(() => { void reload() }, [reload])

  const setCurrentId = useCallback((v: number | null) => {
    selected = v
    try { if (v == null) localStorage.removeItem(KEY); else localStorage.setItem(KEY, String(v)) } catch { /* private mode: the choice just isn't remembered */ }
    subs.forEach(f => f())
  }, [])

  const current = numbers.find(n => n.id === id) ?? numbers[0] ?? null
  return { numbers, loading, limit, current, setCurrentId, reload }
}
