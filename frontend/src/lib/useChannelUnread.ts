import { useEffect, useState } from 'react'
import api from '@/api/client'

export type ChannelUnread = { wa_cloud?: number | null; instagram?: number | null; messenger?: number | null; website?: number | null }

// Sidebar unread badges per channel. Loaded in the background AFTER the page has settled (idle / 3 s fallback) so it never competes with the
// first paint, then refreshed slowly and only while the tab is visible. One shared poll however many menus use it; a failure just shows no badge.
const FIRST_DELAY_MS = 3000
const POLL_MS = 60 * 1000
let shared: ChannelUnread = {}
const listeners = new Set<(c: ChannelUnread) => void>()
let timer: ReturnType<typeof setInterval> | null = null
let inflight = false

function fetchNow() {
  if (inflight || document.hidden) return
  inflight = true
  api.get('/inbox/counts')
    .then(r => { shared = r.data ?? {}; listeners.forEach(l => l(shared)) })
    .catch(() => {})
    .finally(() => { inflight = false })
}
const onVisible = () => { if (!document.hidden) fetchNow() }

export function useChannelUnread(enabled = true): ChannelUnread {
  const [counts, setCounts] = useState<ChannelUnread>(shared)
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
