// src/pages/baileys-buttons/ButtonNumberPage.tsx — connect the normal WhatsApp number that sends flow buttons / lists (Baileys button gateway)
import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { baileysApi } from '@/api'
import { Badge, Button, ConfirmModal } from '@/components/ui'
import { getError } from '@/utils'

type Info = { channel: 'cloud' | 'baileys'; session?: string; state: string; qr: string | null }
const STATE: Record<string, { label: string; variant: 'green' | 'yellow' | 'gray' | 'red' }> = {
  open: { label: 'Connected', variant: 'green' }, qr: { label: 'Scan the QR', variant: 'yellow' }, connecting: { label: 'Connecting…', variant: 'yellow' },
  logged_out: { label: 'Logged out', variant: 'red' }, none: { label: 'Not connected', variant: 'gray' },
}

export default function ButtonNumberPage() {
  const [info, setInfo] = useState<Info | null>(null)
  const [busy, setBusy] = useState(false)
  const [confirm, setConfirm] = useState(false)

  const load = useCallback(() => baileysApi.session().then(r => setInfo(r.data)).catch(e => toast.error(getError(e))), [])
  useEffect(() => { void load() }, [load])
  // while waiting for the QR scan / connection, keep checking
  useEffect(() => {
    if (!info || !['qr', 'connecting'].includes(info.state)) return
    const t = setInterval(() => { void load() }, 3000)
    return () => clearInterval(t)
  }, [info, load])

  const act = async (fn: () => Promise<unknown>, ok?: string) => {
    setBusy(true)
    try { await fn(); if (ok) toast.success(ok); await load() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  if (!info) return <div className="p-6 text-sm text-gray-500">Loading…</div>
  const st = STATE[info.state] ?? STATE.none
  const open = info.state === 'open'
  const on = info.channel === 'baileys'

  return (
    <div className="p-6 max-w-2xl space-y-5">
      <div>
        <h1 className="text-xl font-semibold">Button Number (normal WhatsApp)</h1>
        <p className="text-sm text-gray-500 mt-1">Link a normal WhatsApp number so your flows can send reply buttons and lists from it, without the Cloud API. Your chats, history and media stay in WA Chat.</p>
      </div>

      <div className="card p-5 space-y-4">
        <div className="flex items-center justify-between">
          <span className="font-medium">Connection</span>
          <Badge variant={st.variant}>{st.label}</Badge>
        </div>

        {info.state === 'qr' && info.qr && (
          <div className="flex flex-col items-center gap-2">
            <img src={info.qr} alt="WhatsApp QR code" className="w-56 h-56 border rounded" />
            <p className="text-xs text-gray-500 text-center">WhatsApp → Linked devices → Link a device, then scan. This links the number as one more device; WA Chat keeps working.</p>
          </div>
        )}

        <div className="flex gap-2 flex-wrap">
          {!open && info.state !== 'qr' && <Button disabled={busy} onClick={() => act(() => baileysApi.connect(), 'Starting…')}>{info.state === 'logged_out' ? 'Reconnect' : 'Connect number'}</Button>}
          {info.session && <Button variant="danger" disabled={busy} onClick={() => setConfirm(true)}>Disconnect</Button>}
        </div>
      </div>

      <div className="card p-5 space-y-3">
        <div className="flex items-center justify-between">
          <div>
            <div className="font-medium">Send flow buttons from this number</div>
            <div className="text-xs text-gray-500">{on ? 'Flows send through the button number.' : 'Flows send through the WhatsApp Cloud API.'}</div>
          </div>
          <Badge variant={on ? 'green' : 'gray'}>{on ? 'Button number' : 'Cloud API'}</Badge>
        </div>
        <Button variant="secondary" disabled={busy || (!on && !open)} onClick={() => act(() => baileysApi.setChannel(on ? 'cloud' : 'baileys'), on ? 'Back on the Cloud API.' : 'Flows now send from the button number.')}>
          {on ? 'Switch back to Cloud API' : 'Use the button number for flows'}
        </Button>
        {!on && !open && <p className="text-xs text-gray-500">Connect the number first.</p>}
        <p className="text-xs text-amber-600">If a customer's WhatsApp can't show the buttons, they get a numbered list instead ("1. Today") and can reply with the number. Unofficial connection — keep volumes modest.</p>
      </div>

      <ConfirmModal
        open={confirm} title="Disconnect the button number?" message="Flows go back to the Cloud API and the linked device is removed."
        onCancel={() => setConfirm(false)} confirmLabel="Disconnect" onConfirm={() => { setConfirm(false); void act(() => baileysApi.disconnect(), 'Disconnected.') }}
      />
    </div>
  )
}
