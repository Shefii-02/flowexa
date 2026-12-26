// Loads the superadmin's saved price list once and applies it, so the Pricing Calculator, Pricing Deck and editor all show the same prices.
import { useCallback, useEffect, useState } from 'react'
import { pricingApi } from '@/api'
import { applyPricing } from '@/lib/salesPricing'

let loaded = false

/** `ready` turns true once the saved list (if any) is applied; call `reload()` after a save. A failed load keeps the built-in prices. */
export function usePricing() {
  const [ready, setReady] = useState(loaded)
  const [tick, setTick] = useState(0)
  const reload = useCallback(async () => {
    try { const r = await pricingApi.get(); applyPricing(r.data.data) } catch { /* keep what is on screen */ }
    loaded = true; setReady(true); setTick((t) => t + 1)
  }, [])
  useEffect(() => { void reload() }, [reload])
  return { ready, tick, reload }
}
