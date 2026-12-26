// src/pages/baileys-buttons/ChatsPage.tsx — WA Chat → Flow Chat Button → Chats: the conversations on the Baileys numbers (read-only for now)
import { useCallback, useEffect, useRef, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { baileysButtonsApi, type BbChat, type BbChatMessage } from '@/api'
import { Badge, Button, EmptyState } from '@/components/ui'
import { getError } from '@/utils'
import NumberSelector from './NumberSelector'
import { useBbNumber } from './useBbNumber'

const REFRESH_MS = 10000
const when = (iso: string | null) => {
  if (!iso) return ''
  const d = new Date(iso), now = new Date()
  return d.toDateString() === now.toDateString() ? d.toLocaleTimeString('en-IN', { hour: '2-digit', minute: '2-digit' }) : d.toLocaleDateString('en-IN', { day: 'numeric', month: 'short' })
}
const title = (c: BbChat) => c.contact_name || (c.phone ? `+${c.phone}` : 'Unknown')

export default function ChatsPage() {
  const { numbers } = useBbNumber()
  const [numberId, setNumberId] = useState<number | null>(null)   // null = all numbers
  const [search, setSearch] = useState('')
  const [chats, setChats] = useState<BbChat[]>([])
  const [unread, setUnread] = useState(0)
  const [loading, setLoading] = useState(true)
  const [openId, setOpenId] = useState<number | null>(null)
  const [msgs, setMsgs] = useState<BbChatMessage[]>([])
  const [more, setMore] = useState(false)
  const bottom = useRef<HTMLDivElement>(null)
  const open = chats.find(c => c.id === openId) ?? null

  const loadList = useCallback(() => baileysButtonsApi.chats.list({ number_id: numberId ?? undefined, search: search.trim() || undefined })
    .then(r => { setChats(r.data.data); setUnread(r.data.unread_total) }).catch(e => toast.error(getError(e))).finally(() => setLoading(false)), [numberId, search])

  useEffect(() => { setLoading(true); const t = setTimeout(() => { void loadList() }, 250); return () => clearTimeout(t) }, [loadList])
  useEffect(() => { const t = setInterval(() => { void loadList() }, REFRESH_MS); return () => clearInterval(t) }, [loadList])

  const loadThread = useCallback((id: number) => baileysButtonsApi.chats.messages(id).then(r => { setMsgs(r.data.messages); setMore(r.data.has_more) }).catch(() => undefined), [])
  useEffect(() => {
    if (!openId) return
    void loadThread(openId).then(() => baileysButtonsApi.chats.read(openId)).then(() => loadList())
    const t = setInterval(() => { void loadThread(openId) }, REFRESH_MS)
    return () => clearInterval(t)
  }, [openId, loadThread, loadList])
  const lastId = msgs[msgs.length - 1]?.id
  useEffect(() => { bottom.current?.scrollIntoView({ behavior: 'smooth' }) }, [lastId, openId])

  const older = async () => {
    if (!openId || !msgs.length) return
    try { const r = await baileysButtonsApi.chats.messages(openId, msgs[0].id); setMsgs(m => [...r.data.messages, ...m]); setMore(r.data.has_more) } catch (e) { toast.error(getError(e)) }
  }

  if (numbers.length === 0 && !loading) {
    return <div className="card"><EmptyState icon="📱" title="Link a number first" desc="Chats appear here once a Button Number receives messages." action={<Link to="/wa-chat/flow-button/number"><Button>Go to Button Numbers</Button></Link>} /></div>
  }

  return (
    <div className="space-y-4">
      <div className="flex items-start justify-between gap-4 flex-wrap">
        <div>
          <h1 className="page-title">Chats — Button Numbers {unread > 0 && <Badge variant="red">{unread} unread</Badge>}</h1>
          <p className="page-sub">Every customer message on your linked numbers, and what the flows and surveys sent back. Read-only for now.</p>
        </div>
        <NumberSelector allowAll numbers={numbers} value={numberId} onChange={v => { setNumberId(v); setOpenId(null) }} />
      </div>

      <div className="grid md:grid-cols-[22rem_1fr] gap-4">
        <div className="card p-0 overflow-hidden">
          <div className="p-3 border-b"><input className="input" placeholder="Search name or number…" value={search} onChange={e => setSearch(e.target.value)} /></div>
          <div className="max-h-[32rem] overflow-y-auto divide-y">
            {loading ? <div className="p-4 text-sm text-gray-500">Loading…</div> : chats.length === 0 ? <div className="p-4"><EmptyState icon="💬" title="No chats yet" desc="They appear as soon as a customer messages the number." /></div> : chats.map(c => (
              <button key={c.id} onClick={() => setOpenId(c.id)} className={`w-full text-left px-3 py-2.5 hover:bg-gray-50 ${c.id === openId ? 'bg-brand-50' : ''}`}>
                <div className="flex items-center justify-between gap-2">
                  <span className="font-medium text-sm truncate">{title(c)}</span>
                  <span className="text-[11px] text-gray-400 shrink-0">{when(c.last_message_at)}</span>
                </div>
                <div className="flex items-center justify-between gap-2 mt-0.5">
                  <span className="text-xs text-gray-500 truncate">{c.last_message_preview || '—'}</span>
                  {c.unread_count > 0 && <span className="text-[10px] font-semibold bg-green-500 text-white rounded-full px-1.5 py-0.5 shrink-0">{c.unread_count}</span>}
                </div>
                {numberId === null && c.number_label && <span className="text-[10px] text-gray-400">via {c.number_label}</span>}
              </button>
            ))}
          </div>
        </div>

        <div className="card p-0 overflow-hidden flex flex-col min-h-[24rem]">
          {!open ? <div className="m-auto p-8 text-sm text-gray-400">Select a chat to read it.</div> : (
            <>
              <div className="px-4 py-2.5 border-b">
                <div className="font-medium text-sm">{title(open)}</div>
                <div className="text-xs text-gray-400">{open.phone ? `+${open.phone}` : ''}{open.number_label ? ` · via ${open.number_label}` : ''}</div>
              </div>
              <div className="flex-1 bg-[#efeae2] p-3 space-y-2 overflow-y-auto max-h-[28rem]">
                {more && <div className="text-center"><button className="text-xs text-brand-700 hover:underline" onClick={older}>Load older messages</button></div>}
                {msgs.map(m => (
                  <div key={m.id} className={m.direction === 'out' ? 'flex justify-end' : 'flex justify-start'}>
                    <div className={`max-w-[80%] rounded-lg px-3 py-1.5 text-sm whitespace-pre-wrap shadow-sm ${m.direction === 'out' ? 'bg-[#d9fdd3]' : 'bg-white'}`}>
                      {m.direction === 'out' && <div className="text-[10px] text-gray-400">🤖 flow</div>}
                      {m.content}
                      <div className="text-[10px] text-gray-400 text-right mt-0.5">{when(m.created_at)}{m.status === 'failed' && <span className="text-red-500 ml-1">· not sent{m.failure ? `: ${m.failure}` : ''}</span>}</div>
                    </div>
                  </div>
                ))}
                <div ref={bottom} />
              </div>
              <div className="px-4 py-2 border-t text-xs text-gray-400">Replying from here is coming next. For now, reply from the phone or let a flow answer.</div>
            </>
          )}
        </div>
      </div>
    </div>
  )
}
