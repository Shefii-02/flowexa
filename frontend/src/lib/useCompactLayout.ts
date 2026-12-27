import { useEffect, useState } from 'react'

/** Phones and tablets (below the desktop breakpoint, 1024 px): the app shows a bottom bar and a quick menu instead of the side menu. */
const QUERY = '(max-width: 1023px)'

export function useCompactLayout(): boolean {
  const [compact, setCompact] = useState(() => typeof window !== 'undefined' && !!window.matchMedia && window.matchMedia(QUERY).matches)
  useEffect(() => {
    if (!window.matchMedia) return
    const mq = window.matchMedia(QUERY)
    const on = () => setCompact(mq.matches)
    on()
    mq.addEventListener?.('change', on)
    return () => mq.removeEventListener?.('change', on)
  }, [])
  return compact
}
