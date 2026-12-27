import { useEffect, useState } from 'react'
import api from '@/api/client'

// Sidebar badge numbers that load in the BACKGROUND: first fetch waits until the page has settled (3 s, then browser idle), after that a slow
// refresh only while the tab is visible. One shared poll per URL however many menus use it; a failed request just shows no badge.
const FIRST_DELAY_MS = 3000
const POLL_MS = 60 * 1000

export function createBackgroundCounts<T extends object>(url: string) {
  let shared = {} as T
  const listeners = new Set<(c: T) => void>()
  let timer: ReturnType<typeof setInterval> | null = null
  let inflight = false

  const fetchNow = () => {
    if (inflight || document.hidden) return
    inflight = true
    api.get(url, { _quiet403: true } as any).then(r => { shared = r.data ?? {}; listeners.forEach(l => l(shared)) }).catch(() => {}).finally(() => { inflight = false })
  }
  const onVisible = () => { if (!document.hidden) fetchNow() }

  return function useCounts(enabled = true): T {
    const [counts, setCounts] = useState<T>(shared)
    useEffect(() => {
      if (!enabled) return
      listeners.add(setCounts)
      setCounts(shared)
      let first: ReturnType<typeof setTimeout> | undefined
      let idle: number | undefined
      if (listeners.size === 1) {
        const ric = (window as any).requestIdleCallback as undefined | ((cb: () => void, o?: { timeout: number }) => number)
        first = setTimeout(() => { if (ric) idle = ric(fetchNow, { timeout: 4000 }); else fetchNow() }, FIRST_DELAY_MS)
        timer = setInterval(fetchNow, POLL_MS)
        document.addEventListener('visibilitychange', onVisible)
      }
      return () => {
        if (first) clearTimeout(first)
        if (idle !== undefined) (window as any).cancelIdleCallback?.(idle)
        listeners.delete(setCounts)
        if (listeners.size === 0) {
          if (timer) clearInterval(timer); timer = null
          document.removeEventListener('visibilitychange', onVisible)
        }
      }
    }, [enabled])
    return counts
  }
}
