// Inbox: ONE list of the latest conversations across WhatsApp Cloud, Instagram, Messenger and Website chat (newest first), with the channel inboxes
// underneath for replying. WhatsApp Chat is read live from the gateway, so it stays its own page (linked below).
import { useCallback, useEffect, useState } from 'react'
import { Link, useNavigate } from 'react-router-dom'
import { api } from '@/api/client'
import { usePermissionAny } from '@/store'
import { PAGE_PERMS } from '@/lib/pagePermissions'
import { WhatsAppIcon } from '@/components/ui/BrandIcons'
import { ListSkeleton } from '@/components/ui'

type Conv = { channel: string; channel_label: string; id: number; name: string; sub: string | null; preview: string | null; unread: number; at: string | null; status: string; assignee: string | null; to: string }

const CHANNELS = [
  { to: '/wa-chat/chats', key: '', icon: <WhatsAppIcon size={28} />, name: 'WhatsApp Chat', desc: 'Chats on your linked numbers' },
  { to: '/wa-cloud/inbox', key: 'wa_cloud', icon: '☁️', name: 'WhatsApp Cloud', desc: 'Shared Business inbox' },
  { to: '/instagram/inbox', key: 'instagram', icon: '📸', name: 'Instagram', desc: 'Direct messages' },
  { to: '/messenger/inbox', key: 'messenger', icon: '💭', name: 'Messenger', desc: 'Facebook page messages' },
  { to: '/website-widget/chats', key: 'website', icon: '🌐', name: 'Website chat', desc: 'Visitors on your site' },
]
const BADGE: Record<string, string> = { wa_cloud: 'bg-teal-50 text-teal-700', instagram: 'bg-fuchsia-50 text-fuchsia-700', messenger: 'bg-blue-50 text-blue-700', website: 'bg-orange-50 text-orange-700' }

const ago = (iso: string | null) => {
  if (!iso) return ''
  const s = (Date.now() - new Date(iso).getTime()) / 1000
  if (s < 60) return 'now'
  if (s < 3600) return `${Math.floor(s / 60)}m`
  if (s < 86400) return `${Math.floor(s / 3600)}h`
  return new Date(iso).toLocaleDateString(undefined, { day: 'numeric', month: 'short' })
}

function ChannelCard({ c, n }: { c: typeof CHANNELS[number]; n?: number | null }) {
  const allowed = usePermissionAny(PAGE_PERMS[c.to])
  if (!allowed) return null
  return (
    <Link to={c.to} className="flex items-center gap-2 rounded-xl border border-gray-200 bg-white px-3 py-2 hover:border-indigo-200">
      <span className="text-xl">{c.icon}</span>
      <span className="min-w-0 flex-1"><span className="block text-sm font-medium text-gray-800">{c.name}</span><span className="block text-[11px] text-gray-400 truncate">{c.desc}</span></span>
      {!!n && <span className="min-w-[1.4rem] text-center rounded-full bg-red-500 text-white text-[11px] font-semibold px-1.5">{n}</span>}
    </Link>
  )
}

export default function InboxHubPage() {
  const nav = useNavigate()
  const [rows, setRows] = useState<Conv[] | null>(null)
  const [chips, setChips] = useState<{ key: string; label: string }[]>([])
  const [channel, setChannel] = useState('')
  const [unread, setUnread] = useState(false)
  const [search, setSearch] = useState('')
  const [counts, setCounts] = useState<Record<string, number | null>>({})

  const load = useCallback(() => {
    api.get('/inbox/conversations', { params: { channel: channel || undefined, unread: unread ? 1 : undefined, search: search || undefined } })
      .then(r => { setRows(r.data?.data ?? []); setChips(r.data?.channels ?? []) }).catch(() => setRows([]))
  }, [channel, unread, search])
  useEffect(() => { const t = setTimeout(load, search ? 250 : 0); return () => clearTimeout(t) }, [load, search])
  useEffect(() => { const t = setInterval(load, 30000); return () => clearInterval(t) }, [load])
  useEffect(() => { api.get('/inbox/counts').then(r => setCounts(r.data)).catch(() => {}) }, [])

  return (
    <div className="space-y-4 pb-10">
      <div><h1 className="page-title">📥 Inbox</h1><p className="page-sub">Every conversation in one list — newest first. Open one to reply in its channel.</p></div>

      <div className="flex flex-wrap items-center gap-2">
        <input value={search} onChange={e => setSearch(e.target.value)} placeholder="Search name, number or @username…" className="text-sm border border-gray-200 rounded-lg px-3 py-1.5 bg-white w-64" />
        <button onClick={() => setChannel('')} className={`px-3 py-1 rounded-full text-xs border ${channel === '' ? 'bg-indigo-600 border-indigo-600 text-white' : 'bg-white border-gray-200 text-gray-600'}`}>All</button>
        {chips.map(c => <button key={c.key} onClick={() => setChannel(c.key)} className={`px-3 py-1 rounded-full text-xs border ${channel === c.key ? 'bg-indigo-600 border-indigo-600 text-white' : 'bg-white border-gray-200 text-gray-600'}`}>{c.label}</button>)}
        <label className="ml-auto flex items-center gap-1.5 text-xs text-gray-600"><input type="checkbox" checked={unread} onChange={e => setUnread(e.target.checked)} />Unread only</label>
      </div>

      <div className="bg-white border border-gray-200 rounded-xl divide-y divide-gray-50">
        {rows === null && <ListSkeleton rows={4} />}
        {rows?.length === 0 && <p className="p-8 text-center text-sm text-gray-400">{unread || search || channel ? 'No conversations match.' : 'No conversations yet.'}</p>}
        {rows?.map(r => (
          <button key={`${r.channel}-${r.id}`} onClick={() => nav(r.to)} className="w-full flex items-center gap-3 px-4 py-2.5 text-left hover:bg-gray-50">
            <span className={`text-[10px] font-medium px-2 py-0.5 rounded-full whitespace-nowrap ${BADGE[r.channel] ?? 'bg-gray-100 text-gray-600'}`}>{r.channel_label}</span>
            <span className="min-w-0 flex-1">
              <span className={`block text-sm truncate ${r.unread ? 'font-semibold text-gray-900' : 'text-gray-800'}`}>{r.name}{r.sub && <span className="font-normal text-gray-400"> · {r.sub}</span>}</span>
              {r.preview && <span className="block text-xs text-gray-500 truncate">{r.preview}</span>}
            </span>
            {r.assignee && <span className="text-[11px] text-gray-400 hidden sm:block">→ {r.assignee}</span>}
            <span className="text-[11px] text-gray-400 w-10 text-right">{ago(r.at)}</span>
            {r.unread > 0 && <span className="min-w-[1.4rem] text-center rounded-full bg-red-500 text-white text-[11px] font-semibold px-1.5">{r.unread}</span>}
          </button>))}
      </div>

      <div>
        <p className="text-xs font-medium text-gray-500 mb-2">Channel inboxes</p>
        <div className="grid sm:grid-cols-2 lg:grid-cols-3 gap-2">{CHANNELS.map(c => <ChannelCard key={c.to} c={c} n={c.key ? counts[c.key] : null} />)}</div>
      </div>
    </div>
  )
}
