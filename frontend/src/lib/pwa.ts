// PWA plumbing: registers the service worker (offline screen only — no app caching), captures the install prompt, and flags a waiting update.
import { useEffect, useState } from 'react'

type InstallEvent = Event & { prompt: () => Promise<void>; userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }> }

let deferred: InstallEvent | null = null
let waiting: ServiceWorker | null = null
const listeners = new Set<() => void>()
const emit = () => listeners.forEach((l) => l())

export const isStandalone = () => window.matchMedia('(display-mode: standalone)').matches || (navigator as any).standalone === true
export const isIos = () => /iphone|ipad|ipod/i.test(navigator.userAgent) && !('MSStream' in window)

export function initPwa() {
  window.addEventListener('beforeinstallprompt', (e) => { e.preventDefault(); deferred = e as InstallEvent; emit() })
  window.addEventListener('appinstalled', () => { deferred = null; emit() })

  if (!('serviceWorker' in navigator) || import.meta.env.DEV) return
  // same worker the push code registers — registering again is a no-op
  navigator.serviceWorker.register('/firebase-messaging-sw.js').then((reg) => {
    const flag = () => { if (reg.waiting && navigator.serviceWorker.controller) { waiting = reg.waiting; emit() } }
    flag()
    reg.addEventListener('updatefound', () => reg.installing?.addEventListener('statechange', flag))
    setInterval(() => reg.update().catch(() => {}), 60 * 60 * 1000)
  }).catch(() => {})

  // reload once when an update takes over — but not on the very first install (clients.claim() also fires this)
  let reloading = false
  const hadController = !!navigator.serviceWorker.controller
  navigator.serviceWorker.addEventListener('controllerchange', () => { if (hadController && !reloading) { reloading = true; location.reload() } })
}

export async function promptInstall() {
  if (!deferred) return false
  await deferred.prompt()
  const { outcome } = await deferred.userChoice
  deferred = null; emit()
  return outcome === 'accepted'
}

export const applyUpdate = () => waiting?.postMessage({ type: 'SKIP_WAITING' })

export function usePwa() {
  const [, tick] = useState(0)
  useEffect(() => { const l = () => tick((n) => n + 1); listeners.add(l); return () => { listeners.delete(l) } }, [])
  return { canInstall: !!deferred && !isStandalone(), updateReady: !!waiting }
}

export function useOnline() {
  const [online, setOnline] = useState(navigator.onLine)
  useEffect(() => {
    const on = () => setOnline(true), off = () => setOnline(false)
    window.addEventListener('online', on); window.addEventListener('offline', off)
    return () => { window.removeEventListener('online', on); window.removeEventListener('offline', off) }
  }, [])
  return online
}
