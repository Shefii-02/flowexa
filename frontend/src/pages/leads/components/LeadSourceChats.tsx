// The lead's Chat tab: an inner tab per AVAILABLE source — WhatsApp Chat · WhatsApp Cloud · Website chat · Instagram · Messenger (Meta) · Other — opening on the lead's own source.
// Clicking a tab shows that channel's card (its latest messages); its "Open chat" opens the whole conversation in a right-hand drawer.
//   WhatsApp Chat / WhatsApp Cloud  → the chat card + drawer from LeadChat, passed in as `nodes`
//   Instagram · Website chat        → shown when the customer has conversations there (or the lead came from there)
//   Messenger (Meta ads / Facebook) → a note card: Messenger chats are not stored in Teamzo
//   Other                           → what staff logged by hand: messages, WhatsApp, e-mails and other notes on the lead
import { useEffect, useState, type ReactNode } from 'react'
import { leadActivityApi, leadApi } from '@/api'
import { Drawer } from '@/components/ui'
import { getError } from '@/utils'

type Thread = { id: number; label: string; last: string | null; last_at: string | null }
type Msg = { id: number; from: 'them' | 'us'; text: string; at: string | null; via?: string | null; failed?: boolean }
type Summary = { channels: { instagram: { available: boolean; list?: Thread[] }; website: { available: boolean; list?: Thread[] }; facebook: { note: string } }; suggested: string | null }
type Channel = 'instagram' | 'website'
type Group = 'wa_chat' | 'wa_cloud' | Channel | 'messenger' | 'other'

const when = (iso?: string | null) => iso ? new Date(iso).toLocaleString('en-IN', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : ''
const META: Record<Channel, { icon: string; title: string; tone: string }> = {
  instagram: { icon: '📸', title: 'Instagram chat', tone: 'border-pink-200 bg-pink-50 text-pink-800' },
  website: { icon: '🌐', title: 'Website chat', tone: 'border-sky-200 bg-sky-50 text-sky-800' },
}

/** Which channel the lead came in through: decides which card is shown first. */
export function sourceGroup(source?: string | null): Group {
  switch (source) {
    case 'wa_chat': return 'wa_chat'
    case 'whatsapp_cloud': return 'wa_cloud'
    case 'instagram': case 'instagram_dm': return 'instagram'
    case 'website': case 'website_widget': case 'widget': return 'website'
    case 'meta_ads': case 'facebook': return 'messenger'
    default: return 'other'   // manual · API · flow · import …
  }
}

function Bubbles({ msgs }: { msgs: Msg[] }) {
  return (
    <div className="flex flex-col gap-1.5 rounded-lg p-2" style={{ background: '#efeae2' }}>
      {msgs.map((m) => (
        <div key={m.id} className={`max-w-[85%] rounded-lg px-2.5 py-1.5 text-[13px] shadow-sm ${m.from === 'us' ? 'self-end bg-[#d9fdd3]' : 'self-start bg-white'}`}>
          {m.via && <div className="text-[10px] font-semibold uppercase text-green-800">{m.via === 'ai' ? 'AI' : m.via}</div>}
          <div className="whitespace-pre-wrap break-words">{m.text || '—'}</div>
          <div className="text-right text-[10px] text-gray-500">{m.failed ? 'not delivered · ' : ''}{when(m.at)}</div>
        </div>
      ))}
    </div>
  )
}

function ChannelCard({ leadId, channel, threads, primary }: { leadId: number; channel: Channel; threads: Thread[]; primary: boolean }) {
  const m = META[channel]
  const [conv, setConv] = useState<number | null>(null)
  const [msgs, setMsgs] = useState<Msg[] | null>(null)
  const [open, setOpen] = useState(false)
  const [err, setErr] = useState<string | null>(null)

  useEffect(() => {
    let off = false
    setMsgs(null)
    leadApi.chats(leadId, { channel, conversation: conv ?? undefined }).then((r) => { if (!off) { setMsgs(r.data.messages ?? []); setConv(r.data.conversation ?? null) } })
      .catch((e) => { if (!off) { setMsgs([]); setErr(getError(e)) } })
    return () => { off = true }
  }, [leadId, channel, conv === null ? 'first' : conv]) // eslint-disable-line react-hooks/exhaustive-deps

  const last = threads.reduce<Thread | null>((a, t) => (!a || (t.last_at ?? '') > (a.last_at ?? '') ? t : a), null)
  return (
    <div className="card p-5" data-testid={`chat-card-${channel}`}>
      <div className="mb-3 flex items-center justify-between gap-2">
        <p className="text-sm font-semibold text-gray-800">{m.icon} {m.title}
          <span className="ml-1 text-xs font-normal text-gray-400">· {threads.length} conversation{threads.length === 1 ? '' : 's'}{last?.last_at ? ` · last ${when(last.last_at)}` : ''}</span>
          {primary && <span className="ml-2 rounded-full bg-brand-100 px-1.5 py-0.5 text-[10px] font-semibold text-brand-700">came from here</span>}
        </p>
        <button type="button" className={`rounded-lg border px-2.5 py-1 text-xs font-medium ${m.tone}`} onClick={() => setOpen(true)}>Open chat ›</button>
      </div>
      {msgs === null ? <p className="text-xs text-gray-400">Loading…</p>
        : msgs.length === 0 ? <p className="text-xs text-gray-400">{err ?? 'No messages yet.'}</p>
        : <Bubbles msgs={msgs.slice(-4)} />}

      <Drawer open={open} onClose={() => setOpen(false)} title={`${m.icon} ${m.title}`} size="lg">
        <div className="space-y-3">
          {threads.length > 1 && (
            <select className="select !w-auto text-xs" value={conv ?? ''} onChange={(e) => setConv(Number(e.target.value))} aria-label="Conversation">
              {threads.map((t) => <option key={t.id} value={t.id}>{t.label} · {when(t.last_at)}</option>)}
            </select>
          )}
          {msgs === null ? <p className="text-sm text-gray-400">Loading…</p> : msgs.length === 0 ? <p className="text-sm text-gray-400">No messages yet.</p> : <Bubbles msgs={msgs} />}
          <p className="text-[11px] text-gray-400">Read-only here — reply from the {channel === 'instagram' ? 'Instagram inbox' : 'website chat inbox'}.</p>
        </div>
      </Drawer>
    </div>
  )
}

type Logged = { id: number; kind: string; direction?: string | null; notes: string | null; by: string | null; happened_at: string }
const LOGGED_KINDS = ['message', 'whatsapp', 'email', 'other']
const KIND_LABEL: Record<string, string> = { message: 'Message', whatsapp: 'WhatsApp', email: 'E-mail', other: 'Note' }

/** "Other": the conversations staff wrote down by hand — messages, WhatsApp, e-mails, other notes. */
function OtherCard({ rows, primary, source }: { rows: Logged[]; primary: boolean; source?: string | null }) {
  const [open, setOpen] = useState(false)
  const List = ({ items }: { items: Logged[] }) => (
    <div className="space-y-2">
      {items.map((a) => (
        <div key={a.id} className="rounded-lg border border-gray-100 bg-white p-2.5 text-[13px]">
          <div className="flex items-center justify-between text-[11px] text-gray-400"><span className="font-semibold uppercase text-gray-500">{KIND_LABEL[a.kind] ?? a.kind}{a.direction ? ` · ${a.direction}` : ''}</span><span>{a.by ? `${a.by} · ` : ''}{when(a.happened_at)}</span></div>
          <div className="mt-1 whitespace-pre-wrap break-words text-gray-800">{a.notes}</div>
        </div>))}
    </div>
  )
  return (
    <div className="card p-5" data-testid="chat-card-other">
      <div className="mb-3 flex items-center justify-between gap-2">
        <p className="text-sm font-semibold text-gray-800">✉️ Other messages <span className="ml-1 text-xs font-normal text-gray-400">· {rows.length} logged by staff{rows[0] ? ` · last ${when(rows[0].happened_at)}` : ''}</span>
          {primary && <span className="ml-2 rounded-full bg-brand-100 px-1.5 py-0.5 text-[10px] font-semibold text-brand-700">came from {String(source ?? 'here').replace(/_/g, ' ')}</span>}</p>
        <button type="button" className="rounded-lg border border-gray-200 bg-gray-50 px-2.5 py-1 text-xs font-medium text-gray-700" onClick={() => setOpen(true)} disabled={rows.length === 0}>Open chat ›</button>
      </div>
      {rows.length === 0 ? <p className="text-xs text-gray-400">Nothing logged by hand yet — calls and messages you log on this lead appear here.</p> : <List items={rows.slice(0, 3)} />}
      <Drawer open={open} onClose={() => setOpen(false)} title="✉️ Other messages" size="lg"><List items={rows} /></Drawer>
    </div>
  )
}

const TAB_LABEL: Record<Group, { icon: string; label: string }> = {
  wa_chat: { icon: '💬', label: 'WhatsApp Chat' }, wa_cloud: { icon: '📥', label: 'WhatsApp Cloud' }, website: { icon: '🌐', label: 'Website widget' },
  instagram: { icon: '📸', label: 'Instagram' }, messenger: { icon: '💬', label: 'Messenger' }, other: { icon: '✉️', label: 'Other' },
}
const ORDER: Group[] = ['wa_chat', 'wa_cloud', 'website', 'instagram', 'messenger', 'other']

export default function LeadSourceChats({ leadId, source, nodes }: { leadId: number; source?: string | null; nodes: { wa_chat?: ReactNode; wa_cloud?: ReactNode } }) {
  const [sum, setSum] = useState<Summary | null>(null)
  const [logged, setLogged] = useState<Logged[] | null>(null)
  const [active, setActive] = useState<Group | null>(null)
  useEffect(() => {
    let off = false
    leadApi.chats(leadId).then((r) => { if (!off) setSum(r.data) }).catch(() => { /* the channel tabs just stay out */ })
    leadActivityApi.list(leadId).then((r) => { if (!off) setLogged(((r.data?.data ?? []) as Logged[]).filter((a) => LOGGED_KINDS.includes(a.kind) && a.notes && !/\(logged automatically\)$/.test(a.notes))) }).catch(() => { if (!off) setLogged([]) })
    return () => { off = true }
  }, [leadId])

  const group = sourceGroup(source)
  // the AVAILABLE sources: the channels this customer has, plus the one the lead came from
  const available: { key: Group; count: number | null; node: ReactNode }[] = []
  const add = (key: Group, count: number | null, node: ReactNode) => available.push({ key, count, node })
  if (nodes.wa_chat) add('wa_chat', null, nodes.wa_chat)
  if (nodes.wa_cloud) add('wa_cloud', null, nodes.wa_cloud)
  if (sum) {
    const web = sum.channels.website.list ?? [], ig = sum.channels.instagram.list ?? []
    if (sum.channels.website.available || group === 'website') add('website', web.length, <ChannelCard leadId={leadId} channel="website" threads={web} primary={group === 'website'} />)
    if (sum.channels.instagram.available || group === 'instagram') add('instagram', ig.length, <ChannelCard leadId={leadId} channel="instagram" threads={ig} primary={group === 'instagram'} />)
    if (group === 'messenger') add('messenger', null, (
      <div className="card p-5" data-testid="chat-card-messenger"><p className="mb-2 text-sm font-semibold text-gray-800">💬 Messenger <span className="ml-1 rounded-full bg-brand-100 px-1.5 py-0.5 text-[10px] font-semibold text-brand-700">came from here</span></p>
        <p className="rounded-md border border-gray-200 bg-gray-50 px-2 py-1.5 text-[12px] text-gray-600">{sum.channels.facebook.note}</p></div>))
  }
  if (logged && (logged.length > 0 || group === 'other')) add('other', logged.length, <OtherCard rows={logged} primary={group === 'other'} source={source} />)
  available.sort((x, y) => ORDER.indexOf(x.key) - ORDER.indexOf(y.key))

  if (available.length === 0) return null
  const current = available.find((x) => x.key === active) ?? available.find((x) => x.key === group) ?? available[0]   // opens on the lead's own source
  return (
    <div className="space-y-3">
      <div className="flex flex-wrap gap-1.5" role="tablist" aria-label="Chat source">
        {available.map((x) => (
          <button key={x.key} role="tab" aria-selected={current.key === x.key} onClick={() => setActive(x.key)}
            className={`rounded-full border px-3 py-1 text-xs font-medium ${current.key === x.key ? 'border-brand-600 bg-brand-600 text-white' : 'border-gray-200 bg-white text-gray-600 hover:bg-gray-50'}`}>
            {TAB_LABEL[x.key].icon} {TAB_LABEL[x.key].label}{x.count !== null && <span className="ml-1 opacity-70">({x.count})</span>}{x.key === group && <span className="ml-1 opacity-70" title="The lead came from here">●</span>}
          </button>))}
      </div>
      <div key={current.key}>{current.node}</div>
    </div>
  )
}
