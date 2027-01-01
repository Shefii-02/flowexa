// Camera / location permission help for clock-in and breaks. Only shown for what HR admin made required (selfie per punch, office-radius location);
// when the browser has it blocked it says so, offers an "Allow" button, and — because a browser never asks twice — the exact steps to unblock it.
import { useCallback, useEffect, useState } from 'react'

type State = 'granted' | 'prompt' | 'denied' | 'unknown'

async function query(name: 'camera' | 'geolocation'): Promise<{ state: State; status?: PermissionStatus }> {
  try {
    const status = await navigator.permissions.query({ name: name as PermissionName })
    return { state: status.state as State, status }
  } catch { return { state: 'unknown' } }   // Safari / older browsers can not tell: we only find out when we ask
}

function usePermission(name: 'camera' | 'geolocation', wanted: boolean) {
  const [state, setState] = useState<State>('unknown')
  const refresh = useCallback(async () => { const r = await query(name); setState(r.state); return r }, [name])
  useEffect(() => {
    if (!wanted) return
    let status: PermissionStatus | undefined
    void query(name).then((r) => { setState(r.state); status = r.status; if (status) status.onchange = () => setState(status!.state as State) })
    return () => { if (status) status.onchange = null }
  }, [name, wanted])
  return [state, setState, refresh] as const
}

function Steps({ what }: { what: string }) {
  return (
    <ol className="mt-2 list-decimal space-y-0.5 pl-5 text-[12px] text-amber-900/90">
      <li>Click the <b>lock</b> (or tune) icon at the left of the address bar.</li>
      <li>Set <b>{what}</b> to <b>Allow</b>.</li>
      <li>Come back here and press <b>Check again</b> (or reload the page).</li>
    </ol>
  )
}

function Card({ icon, title, body, state, action, onAllow, onRecheck, what, busy }: {
  icon: string; title: string; body: string; state: State; action: string; onAllow: () => void; onRecheck: () => void; what: string; busy: boolean
}) {
  return (
    <div className="flex gap-3 rounded-2xl border border-amber-200 bg-gradient-to-br from-amber-50 to-orange-50 p-4 shadow-sm">
      <div className="flex h-10 w-10 shrink-0 items-center justify-center rounded-xl bg-white text-xl shadow-sm">{icon}</div>
      <div className="min-w-0 flex-1">
        <p className="text-sm font-semibold text-amber-950">{title}</p>
        <p className="text-[12px] text-amber-900/80">{body}</p>
        {state === 'denied' && <><p className="mt-2 text-[12px] font-medium text-red-700">Your browser has blocked {what.toLowerCase()} for this site.</p><Steps what={what} /></>}
        <div className="mt-3 flex flex-wrap gap-2">
          {state !== 'denied' && <button type="button" disabled={busy} onClick={onAllow} className="rounded-lg bg-amber-600 px-3.5 py-1.5 text-sm font-semibold text-white shadow-sm transition hover:bg-amber-700 disabled:opacity-50">{busy ? 'Waiting for your browser…' : action}</button>}
          <button type="button" onClick={onRecheck} className="rounded-lg border border-amber-300 bg-white px-3.5 py-1.5 text-sm font-medium text-amber-800 hover:bg-amber-50">Check again</button>
        </div>
      </div>
    </div>
  )
}

export default function PermissionGuide({ camera, location }: { camera: boolean; location: boolean }) {
  const [cam, setCam, refreshCam] = usePermission('camera', camera)
  const [geo, setGeo, refreshGeo] = usePermission('geolocation', location)
  const [busy, setBusy] = useState<'camera' | 'location' | null>(null)

  const allowCamera = async () => {
    setBusy('camera')
    try { (await navigator.mediaDevices.getUserMedia({ video: true, audio: false })).getTracks().forEach((t) => t.stop()); setCam('granted') }
    catch { await refreshCam(); setCam((s) => (s === 'granted' ? s : 'denied')) }
    finally { setBusy(null) }
  }
  const allowLocation = () => {
    setBusy('location')
    navigator.geolocation?.getCurrentPosition(() => { setGeo('granted'); setBusy(null) }, async () => { await refreshGeo(); setGeo((s) => (s === 'granted' ? s : 'denied')); setBusy(null) }, { timeout: 10000 })
  }

  // an unknown state (no Permissions API) still gets the Allow button, so the browser can ask
  const showCam = camera && cam !== 'granted'
  const showGeo = location && geo !== 'granted'
  if (!showCam && !showGeo) return null
  return (
    <div className="space-y-3" data-testid="permission-guide">
      {showCam && <Card icon="📷" title="Camera access is needed" body="Your company asks for a selfie when you clock in or take a break. Allow the camera so you can take it." state={cam} action="Allow camera" what="Camera" busy={busy === 'camera'} onAllow={allowCamera} onRecheck={() => void refreshCam()} />}
      {showGeo && <Card icon="📍" title="Location access is needed" body="Your company checks that you are at the office when you clock in. Allow location so your punch can be verified." state={geo} action="Allow location" what="Location" busy={busy === 'location'} onAllow={allowLocation} onRecheck={() => void refreshGeo()} />}
    </div>
  )
}
