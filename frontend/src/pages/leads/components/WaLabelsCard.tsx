// A contact's WhatsApp labels — the coloured tags of the WhatsApp Business number — one block per WA Chat number the contact has a chat on.
// Ticking or un-ticking a label changes it on WhatsApp itself (through the chat gateway), so the phone and Teamzo always agree. Teamzo's own contact
// labels and the lead categories sit next to this card; they are separate things.
import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { contactApi } from '@/api'
import { WhatsAppIcon } from '@/components/ui/BrandIcons'
import { getError } from '@/utils'
import { ListSkeleton } from '@/components/ui'

type Lbl = { id: string; name: string; color: string | null }
type Block = { session: { id: number; name: string; status: string }; chat_id: string | null; labels: Lbl[]; applied: string[]; error: string | null }

export default function WaLabelsCard({ contactId }: { contactId: number }) {
  const [blocks, setBlocks] = useState<Block[] | null>(null)
  const [msg, setMsg] = useState('')
  const [busy, setBusy] = useState<number | null>(null)       // the session being saved
  const [adding, setAdding] = useState<number | null>(null)   // the session whose "new label" box is open
  const [name, setName] = useState('')

  const load = useCallback(() => {
    contactApi.waLabels(contactId)
      .then(r => { setBlocks(r.data.sessions ?? []); setMsg(r.data.available === false ? (r.data.message ?? '') : '') })
      .catch(e => { setBlocks([]); setMsg(getError(e)) })
  }, [contactId])
  useEffect(() => { setBlocks(null); load() }, [load])

  const save = async (b: Block, ids: string[], newNames: string[] = []) => {
    setBusy(b.session.id)
    try {
      const r = await contactApi.setWaLabels(contactId, { session_id: b.session.id, label_ids: ids, new_names: newNames })
      setBlocks(bs => (bs ?? []).map(x => x.session.id === b.session.id ? { ...x, applied: r.data.applied ?? ids, labels: r.data.labels ?? x.labels } : x))
      setAdding(null); setName('')
    } catch (e) { toast.error(getError(e)) } finally { setBusy(null) }
  }

  return (
    <div className="card p-5 md:col-span-2">
      <div className="mb-1 flex items-center gap-2">
        <WhatsAppIcon size={20} />
        <p className="text-sm font-semibold text-gray-800">WhatsApp labels</p>
      </div>
      <p className="text-[11px] text-gray-400 mb-3">Tags on this customer's chat inside WhatsApp, per number. Tap to add or remove — it changes on WhatsApp too.</p>

      {blocks === null ? <ListSkeleton rows={4} />
        : msg ? <p className="text-xs text-gray-500">{msg}</p>
        : blocks.length === 0 ? <p className="text-xs text-gray-400">This customer has no chat on any of your WhatsApp Chat numbers yet.</p>
        : (
          <div className="space-y-4">
            {blocks.map(b => (
              <div key={b.session.id} className="rounded-lg border border-gray-100 p-3">
                <p className="mb-2 text-xs font-medium text-gray-600">{b.session.name}</p>
                {b.error ? <p className="text-xs text-red-600">{b.error}</p> : (
                  <div className="flex flex-wrap items-center gap-1.5">
                    {b.labels.map(l => {
                      const on = b.applied.includes(l.id), col = l.color ?? '#6b7280'
                      return (
                        <button key={l.id} disabled={busy === b.session.id} title={on ? 'Tap to remove from this chat' : 'Tap to add to this chat'}
                          onClick={() => save(b, on ? b.applied.filter(x => x !== l.id) : [...b.applied, l.id])}
                          className="text-xs px-2.5 py-1 rounded-full border transition-colors"
                          style={{ borderColor: col, background: on ? col : 'transparent', color: on ? '#fff' : col, fontWeight: on ? 700 : 500 }}>
                          {on ? '✓ ' : ''}{l.name}
                        </button>
                      )
                    })}
                    {b.labels.length === 0 && <span className="text-xs text-gray-400">No labels on this number yet.</span>}
                    {adding === b.session.id ? (
                      <span className="flex items-center gap-1">
                        <input className="input !py-1 !w-36 text-xs" autoFocus maxLength={100} placeholder="New label name" value={name} onChange={e => setName(e.target.value)}
                          onKeyDown={e => { if (e.key === 'Enter' && name.trim()) save(b, b.applied, [name.trim()]) }} />
                        <button className="text-xs text-brand-600" disabled={!name.trim() || busy === b.session.id} onClick={() => save(b, b.applied, [name.trim()])}>Add</button>
                        <button className="text-xs text-gray-400" onClick={() => { setAdding(null); setName('') }}>✕</button>
                      </span>
                    ) : <button className="text-xs text-brand-600 hover:underline" onClick={() => { setAdding(b.session.id); setName('') }}>+ New label</button>}
                  </div>
                )}
              </div>
            ))}
          </div>
        )}
    </div>
  )
}
