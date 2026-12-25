// src/pages/baileys-buttons/ButtonNumberPage.tsx — connect the normal WhatsApp number that sends flow buttons / lists (Baileys button gateway)
import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { baileysApi } from '@/api'
import { Badge, Button, ConfirmModal } from '@/components/ui'
import { WhatsAppIcon } from '@/components/ui/BrandIcons'
import { getError } from '@/utils'

type Info = { channel: 'cloud' | 'baileys'; session?: string; state: string; qr: string | null; phone?: string | null; name?: string | null }

/** 919876543210 → +91 98765 43210 (Indian numbers grouped, others left as +digits) */
const fmtPhone = (p: string) => /^91\d{10}$/.test(p) ? `+91 ${p.slice(2, 7)} ${p.slice(7)}` : `+${p}`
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

  return (
    <div className="p-6 max-w-2xl space-y-5">
      <div>
        <h1 className="text-xl font-semibold">Button Number</h1>
        <p className="text-sm text-gray-500 mt-1">Link a normal WhatsApp number to send reply buttons and lists from it, without the Cloud API. Your chats, history and media stay in WA Chat. Unofficial connection — keep volumes modest.</p>
      </div>

      {open && info.phone ? (
        <div className="card p-5 flex items-center gap-4">
          <div className="w-12 h-12 rounded-full bg-green-100 flex items-center justify-center shrink-0"><WhatsAppIcon size={26} /></div>
          <div className="flex-1 min-w-0">
            <div className="text-lg font-semibold tracking-wide">{fmtPhone(info.phone)}</div>
            <div className="text-sm text-gray-500 truncate">{info.name || 'WhatsApp number'}</div>
          </div>
          <div className="flex flex-col items-end gap-2 shrink-0">
            <Badge variant={st.variant}>{st.label}</Badge>
            <Button variant="danger" size="sm" disabled={busy} onClick={() => setConfirm(true)}>Disconnect</Button>
          </div>
        </div>
      ) : (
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
      )}

      <ConfirmModal
        open={confirm} title="Disconnect the button number?" message="The number is unlinked from this device and Button Number flows stop sending."
        onCancel={() => setConfirm(false)} confirmLabel="Disconnect" onConfirm={() => { setConfirm(false); void act(() => baileysApi.disconnect(), 'Disconnected.') }}
      />
    </div>
  )
}
