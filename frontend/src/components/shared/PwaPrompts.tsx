// PWA UI: full-screen offline screen, "install app" banner and "new version" banner.
import { useState } from 'react'
import { applyUpdate, isIos, isStandalone, promptInstall, useOnline, usePwa } from '@/lib/pwa'

const DISMISS_KEY = 'pwa-install-dismissed'
const dismissed = () => { try { return Date.now() - Number(localStorage.getItem(DISMISS_KEY) || 0) < 7 * 864e5 } catch { return false } }

export default function PwaPrompts() {
  const online = useOnline()
  const { canInstall, updateReady } = usePwa()
  const [hideInstall, setHideInstall] = useState(dismissed)
  const [iosHelp, setIosHelp] = useState(false)

  if (!online) {
    return (
      <div className="fixed inset-0 z-[100] flex items-center justify-center bg-gray-50 p-6 text-center dark:bg-gray-900" role="alert">
        <div className="max-w-sm">
          <img src="/teamzo-icon.png" alt="" className="mx-auto mb-5 h-16 w-16 rounded-2xl" />
          <h1 className="text-xl font-semibold text-gray-900 dark:text-gray-50">You're offline</h1>
          <p className="mt-2 mb-6 text-sm text-gray-500">Teamzo needs an internet connection. Check your Wi-Fi or mobile data — we'll reconnect automatically.</p>
          <button className="btn-primary" onClick={() => location.reload()}>Try again</button>
        </div>
      </div>
    )
  }

  const dismiss = () => { setHideInstall(true); try { localStorage.setItem(DISMISS_KEY, String(Date.now())) } catch { /* private mode */ } }
  const showIos = isIos() && !isStandalone() && !hideInstall
  const showInstall = (canInstall || showIos) && !hideInstall

  return (
    <>
      {updateReady && (
        <div className="fixed inset-x-3 bottom-3 z-[90] mx-auto flex max-w-md items-center gap-3 rounded-xl bg-gray-900 px-4 py-3 text-sm text-white shadow-xl">
          <span className="flex-1">A new version of Teamzo is ready.</span>
          <button className="font-semibold text-brand-300 hover:underline" onClick={applyUpdate}>Update</button>
        </div>
      )}
      {showInstall && !updateReady && (
        <div className="fixed inset-x-3 bottom-3 z-[90] mx-auto max-w-md rounded-xl border border-gray-200 bg-white px-4 py-3 shadow-xl">
          <div className="flex items-center gap-3">
            <img src="/teamzo-icon.png" alt="" className="h-10 w-10 rounded-lg" />
            <div className="min-w-0 flex-1">
              <p className="text-sm font-semibold text-gray-900">Install Teamzo</p>
              <p className="text-xs text-gray-500">{iosHelp ? 'Tap the Share button, then “Add to Home Screen”.' : 'Add it to your home screen for quick access.'}</p>
            </div>
            {!iosHelp && <button className="btn-primary !px-3 !py-1.5 text-xs" onClick={() => (canInstall ? promptInstall() : setIosHelp(true))}>Install</button>}
            <button className="text-gray-400 hover:text-gray-600" aria-label="Dismiss" onClick={dismiss}>✕</button>
          </div>
        </div>
      )}
    </>
  )
}
