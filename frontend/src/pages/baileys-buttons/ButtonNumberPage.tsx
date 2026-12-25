// src/pages/baileys-buttons/ButtonNumberPage.tsx — the company's linked WhatsApp numbers (WA Chat → Flow Chat Button → Button Number)
import { useCallback, useEffect, useRef, useState } from 'react'
import toast from 'react-hot-toast'
import { baileysButtonsApi, type BbNumber } from '@/api'
import { Badge, Button, ConfirmModal, EmptyState, Input, Modal } from '@/components/ui'
import { WhatsAppIcon } from '@/components/ui/BrandIcons'
import { getError } from '@/utils'
import { useBbNumber } from './useBbNumber'

const STATE: Record<string, { label: string; variant: 'green' | 'yellow' | 'gray' | 'red' }> = {
  open: { label: 'Connected', variant: 'green' }, qr: { label: 'Waiting for link', variant: 'yellow' }, connecting: { label: 'Connecting…', variant: 'yellow' },
  logged_out: { label: 'Logged out', variant: 'red' }, none: { label: 'Not connected', variant: 'gray' },
}
/** 919876543210 → +91 98765 43210 (Indian numbers grouped, others left as +digits) */
export const fmtPhone = (p: string) => /^91\d{10}$/.test(p) ? `+91 ${p.slice(2, 7)} ${p.slice(7)}` : `+${p}`
const fmtCode = (c: string) => c.length === 8 ? `${c.slice(0, 4)}-${c.slice(4)}` : c

/** After a number is added / reconnected: shows the pairing code (and the QR as a fallback) until WhatsApp links. */
function LinkPanel({ number, onLinked }: { number: BbNumber; onLinked: () => void }) {
  const [live, setLive] = useState<BbNumber>(number)
  const [busy, setBusy] = useState(false)
  const [showQr, setShowQr] = useState(false)
  const linked = useRef(false)

  useEffect(() => {
    const t = setInterval(() => {
      baileysButtonsApi.numbers.get(number.id).then(r => {
        setLive(r.data.number)
        if (r.data.number.state === 'open' && !linked.current) { linked.current = true; toast.success('Number connected.'); onLinked() }
      }).catch(() => undefined)
    }, 3000)
    return () => clearInterval(t)
  }, [number.id, onLinked])

  const newCode = async () => {
    setBusy(true)
    try { setLive((await baileysButtonsApi.numbers.reconnect(number.id)).data.number) } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  if (live.state === 'open') return <p className="text-sm text-green-700">Connected as {live.phone ? fmtPhone(live.phone) : live.label}.</p>
  return (
    <div className="space-y-4">
      {live.pairing_code ? (
        <div className="text-center space-y-2">
          <p className="text-sm text-gray-600">On the phone with <b>{number.phone ? fmtPhone(number.phone) : 'this number'}</b>: WhatsApp → <b>Linked devices</b> → <b>Link a device</b> → <b>Link with phone number instead</b>, then enter this code:</p>
          <div className="text-3xl font-mono font-semibold tracking-widest bg-gray-50 border rounded-lg py-3 select-all">{fmtCode(live.pairing_code)}</div>
        </div>
      ) : <p className="text-sm text-gray-500 text-center">Getting a link code…</p>}
      <div className="flex justify-center gap-2">
        <Button size="sm" variant="secondary" disabled={busy} onClick={newCode}>New code</Button>
        {live.qr && <Button size="sm" variant="secondary" onClick={() => setShowQr(v => !v)}>{showQr ? 'Hide QR' : 'Use a QR instead'}</Button>}
      </div>
      {showQr && live.qr && <div className="flex flex-col items-center gap-1"><img src={live.qr} alt="WhatsApp QR code" className="w-48 h-48 border rounded" /><p className="text-xs text-gray-500">Linked devices → Link a device → scan.</p></div>}
      <p className="text-xs text-gray-400 text-center">This page updates by itself once WhatsApp links the number. The code expires after a few minutes.</p>
    </div>
  )
}

export default function ButtonNumberPage() {
  const { numbers, loading, limit, reload } = useBbNumber()
  const [add, setAdd] = useState<{ label: string; phone: string } | null>(null)
  const [linking, setLinking] = useState<BbNumber | null>(null)
  const [rename, setRename] = useState<BbNumber | null>(null)
  const [del, setDel] = useState<BbNumber | null>(null)
  const [busy, setBusy] = useState(false)

  const onLinked = useCallback(() => { void reload() }, [reload])   // stable, so the link panel's own poll isn't reset on every render

  // keep the cards fresh while something is still connecting (the link panel polls its own number while it is open)
  useEffect(() => {
    if (linking || !numbers.some(n => ['qr', 'connecting'].includes(n.state))) return
    const t = setInterval(() => { void reload() }, 4000)
    return () => clearInterval(t)
  }, [numbers, reload, linking])

  const create = async () => {
    if (!add?.label.trim() || !add.phone.trim()) { toast.error('Enter a label and the WhatsApp number'); return }
    setBusy(true)
    try { const r = await baileysButtonsApi.numbers.create({ label: add.label.trim(), phone: add.phone.trim() }); setAdd(null); setLinking(r.data.number); void reload() }
    catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const reconnect = async (n: BbNumber) => {
    try { setLinking((await baileysButtonsApi.numbers.reconnect(n.id)).data.number) } catch (e) { toast.error(getError(e)) }
  }
  const saveRename = async () => {
    if (!rename?.label.trim()) return
    setBusy(true)
    try { await baileysButtonsApi.numbers.rename(rename.id, rename.label.trim()); setRename(null); void reload() } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  const remove = async () => {
    if (!del) return
    setBusy(true)
    try { await baileysButtonsApi.numbers.remove(del.id); toast.success('Number removed.'); setDel(null); void reload() } catch (e) { toast.error(getError(e)); setDel(null) } finally { setBusy(false) }
  }

  const full = numbers.length >= limit
  return (
    <div className="p-6 max-w-4xl space-y-5">
      <div className="flex items-start justify-between gap-4 flex-wrap">
        <div>
          <h1 className="text-xl font-semibold">Button Numbers</h1>
          <p className="text-sm text-gray-500 mt-1">Link normal WhatsApp numbers to send reply buttons and lists from them, without the Cloud API. Each number has its own flows, surveys and logs. Unofficial connection — keep volumes modest.</p>
        </div>
        <div className="text-right">
          <Button disabled={full} onClick={() => setAdd({ label: '', phone: '' })}>+ Add number</Button>
          <p className="text-xs text-gray-400 mt-1">{numbers.length} of {limit} numbers</p>
        </div>
      </div>

      {loading ? <div className="text-sm text-gray-500">Loading…</div> : numbers.length === 0 ? (
        <div className="card"><EmptyState icon="📱" title="No number linked yet" desc="Add the WhatsApp number you want to send buttons from. You'll get a code to enter in WhatsApp."
          action={<Button onClick={() => setAdd({ label: '', phone: '' })}>+ Add number</Button>} /></div>
      ) : (
        <div className="grid gap-4 sm:grid-cols-2">
          {numbers.map(n => {
            const st = STATE[n.state] ?? STATE.none
            return (
              <div key={n.id} className="card p-5 space-y-4">
                <div className="flex items-center gap-3">
                  <div className="w-11 h-11 rounded-full bg-green-100 flex items-center justify-center shrink-0"><WhatsAppIcon size={24} /></div>
                  <div className="flex-1 min-w-0">
                    <div className="font-semibold truncate">{n.label}</div>
                    <div className="text-sm text-gray-600">{n.phone ? fmtPhone(n.phone) : '—'}</div>
                    {n.name && <div className="text-xs text-gray-400 truncate">{n.name}</div>}
                  </div>
                  <Badge variant={st.variant}>{st.label}</Badge>
                </div>
                <div className="text-xs text-gray-500">{n.flows_count} flow{n.flows_count === 1 ? '' : 's'} · {n.surveys_count} survey{n.surveys_count === 1 ? '' : 's'}</div>
                <div className="flex gap-2 flex-wrap">
                  {n.state !== 'open' && <Button size="sm" onClick={() => reconnect(n)}>{n.state === 'logged_out' ? 'Reconnect' : 'Link now'}</Button>}
                  <Button size="sm" variant="secondary" onClick={() => setRename(n)}>Rename</Button>
                  <Button size="sm" variant="secondary" onClick={() => setDel(n)}>Delete</Button>
                </div>
              </div>
            )
          })}
        </div>
      )}

      <Modal open={!!add} onClose={() => setAdd(null)} title="Add a number" size="md"
        footer={<><Button variant="secondary" onClick={() => setAdd(null)}>Cancel</Button><Button onClick={create} loading={busy}>Get link code</Button></>}>
        {add && (
          <div className="space-y-4">
            <Input label="Name for this number *" value={add.label} placeholder="Sales, Support …" onChange={e => setAdd({ ...add, label: e.target.value })} />
            <div>
              <Input label="WhatsApp number *" value={add.phone} placeholder="91 98765 43210" onChange={e => setAdd({ ...add, phone: e.target.value })} />
              <p className="text-xs text-gray-400 mt-1">With the country code. The number you enter must be the one whose WhatsApp you'll link.</p>
            </div>
          </div>
        )}
      </Modal>

      <Modal open={!!linking} onClose={() => { setLinking(null); void reload() }} title={linking ? `Link ${linking.label}` : ''} size="md">
        {linking && <LinkPanel number={linking} onLinked={onLinked} />}
      </Modal>

      <Modal open={!!rename} onClose={() => setRename(null)} title="Rename number" size="sm"
        footer={<><Button variant="secondary" onClick={() => setRename(null)}>Cancel</Button><Button onClick={saveRename} loading={busy}>Save</Button></>}>
        {rename && <Input label="Name" value={rename.label} onChange={e => setRename({ ...rename, label: e.target.value })} />}
      </Modal>

      <ConfirmModal open={!!del} title="Delete this number?" confirmLabel="Delete" loading={busy} onCancel={() => setDel(null)} onConfirm={remove}
        message={<>This unlinks <b>{del?.label}</b> and deletes its draft flows, surveys and conversations. A number with an active flow or survey can't be deleted until those are switched off.</>} />
    </div>
  )
}
