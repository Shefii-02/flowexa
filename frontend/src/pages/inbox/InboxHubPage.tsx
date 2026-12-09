// Inbox hub: one entry for every conversation channel — pick the channel (only the ones this person may use are shown).
import { useEffect, useState } from 'react'
import { Link } from 'react-router-dom'
import { api } from '@/api/client'
import { usePermissionAny } from '@/store'
import { PAGE_PERMS } from '@/lib/pagePermissions'

const CHANNELS = [
  { to: '/wa-chat/chats', key: '', icon: '💬', name: 'WhatsApp Chat', desc: 'Chats on your linked WhatsApp numbers', tone: 'from-green-500 to-emerald-600' },
  { to: '/wa-cloud/inbox', key: 'wa_cloud', icon: '☁️', name: 'WhatsApp Cloud', desc: 'The shared WhatsApp Business inbox', tone: 'from-teal-500 to-cyan-600' },
  { to: '/instagram/inbox', key: 'instagram', icon: '📸', name: 'Instagram', desc: 'Instagram direct messages', tone: 'from-fuchsia-500 to-pink-600' },
  { to: '/messenger/inbox', key: 'messenger', icon: '💭', name: 'Messenger', desc: 'Facebook page messages', tone: 'from-blue-500 to-indigo-600' },
  { to: '/website-widget/chats', key: 'website', icon: '🌐', name: 'Website chat', desc: 'Visitors chatting on your website', tone: 'from-orange-400 to-amber-600' },
]

function Card({ c, n }: { c: typeof CHANNELS[number]; n?: number | null }) {
  const allowed = usePermissionAny(PAGE_PERMS[c.to])
  if (!allowed) return null
  return (
    <Link to={c.to} className={`rounded-2xl bg-gradient-to-br ${c.tone} text-white p-5 shadow-sm hover:shadow-lg transition-shadow`}>
      <div className="flex items-start justify-between"><div className="text-3xl">{c.icon}</div>{!!n && <span className="min-w-[1.75rem] text-center rounded-full bg-white text-red-600 text-sm font-bold px-2 py-0.5 shadow">{n > 99 ? '99+' : n} new</span>}</div><div className="mt-2 text-lg font-bold">{c.name}</div><div className="text-sm text-white/85">{c.desc}</div><div className="mt-3 text-xs font-medium text-white/90">Open inbox →</div>
    </Link>
  )
}

export default function InboxHubPage() {
  const [counts, setCounts] = useState<Record<string, number | null>>({})
  useEffect(() => { const go = () => api.get('/inbox/counts').then(r => setCounts(r.data)).catch(() => {}); go(); const t = setInterval(go, 30000); return () => clearInterval(t) }, [])
  return (
    <div className="space-y-5 pb-10">
      <div><h1 className="page-title">📥 Inbox</h1><p className="page-sub">All your conversation channels in one place — open the one you need</p></div>
      <div className="grid sm:grid-cols-2 lg:grid-cols-3 gap-4">{CHANNELS.map(c => <Card key={c.to} c={c} n={c.key ? counts[c.key] : null} />)}</div>
    </div>
  )
}
