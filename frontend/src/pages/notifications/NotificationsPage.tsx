// The full list of this person's notifications. Every notification leads to its own page; this is where one with nothing more specific lands,
// and a place to read the whole message.
import { useCallback, useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import toast from 'react-hot-toast'
import { notificationApi } from '@/api'
import { notificationTarget, NOTIFICATIONS_PAGE } from '@/lib/notificationTarget'
import { Spinner } from '@/components/ui'
import { cn, fmt, getError } from '@/utils'

type Item = { id: number; type: string; category: string; title: string; message: string | null; body?: string | null; data: Record<string, any> | null; created_at: string; read_at: string | null }
type Tab = 'all' | 'lead' | 'other'
const ICON: Record<string, string> = { lead: '🎯', team: '💬', hr: '🕒', campaign: '📢', billing: '💳', system: '⚙️', other: '🔔' }
const TABS: [Tab, string][] = [['all', 'All'], ['lead', 'Leads'], ['other', 'Other']]

export default function NotificationsPage() {
  const navigate = useNavigate()
  const [tab, setTab] = useState<Tab>('all')
  const [items, setItems] = useState<Item[]>([])
  const [loading, setLoading] = useState(true)
  const [open, setOpen] = useState<number | null>(null)

  const load = useCallback(() => {
    setLoading(true)
    notificationApi.list({ category: tab, per_page: 100 }).then(r => setItems(r.data.data ?? [])).catch(e => toast.error(getError(e))).finally(() => setLoading(false))
  }, [tab])
  useEffect(() => { load() }, [load])

  const targetOf = (n: Item) => notificationTarget({ ...(n.data ?? {}), type: n.data?.type ?? n.type, category: n.category })
  const click = (n: Item) => {
    if (!n.read_at) { setItems(l => l.map(x => x.id === n.id ? { ...x, read_at: new Date().toISOString() } : x)); notificationApi.read([n.id]).catch(() => {}) }
    const to = targetOf(n)
    if (to === NOTIFICATIONS_PAGE) setOpen(o => (o === n.id ? null : n.id))   // nothing more specific: show the whole message here
    else navigate(to)
  }
  const markAll = async () => { try { await notificationApi.read(); setItems(l => l.map(x => ({ ...x, read_at: x.read_at ?? new Date().toISOString() }))) } catch (e) { toast.error(getError(e)) } }

  return (
    <div className="max-w-3xl space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        <div><h1 className="text-lg font-semibold text-gray-900">Notifications</h1><p className="text-xs text-gray-500">Click one to open the page it is about.</p></div>
        <button onClick={markAll} className="text-xs text-brand-600 hover:underline">Mark all read</button>
      </div>
      <div className="flex gap-1.5">
        {TABS.map(([id, label]) => <button key={id} onClick={() => setTab(id)} className={cn('px-3 py-1 rounded-full text-xs', tab === id ? 'bg-brand-600 text-white' : 'bg-gray-100 text-gray-600 hover:bg-gray-200')}>{label}</button>)}
      </div>
      {loading ? <div className="flex justify-center py-12"><Spinner /></div> : items.length === 0 ? <p className="text-sm text-gray-400 text-center py-12">No notifications.</p> : (
        <div className="card divide-y divide-gray-100">
          {items.map(n => (
            <button key={n.id} onClick={() => click(n)} className={cn('w-full text-left px-4 py-3 flex gap-3 hover:bg-gray-50', !n.read_at && 'bg-brand-50/40')}>
              <span className="text-lg leading-none mt-0.5">{ICON[n.category] ?? '🔔'}</span>
              <span className="min-w-0 flex-1">
                <span className="flex items-center gap-2"><span className="text-sm font-medium text-gray-900">{n.title}</span>{!n.read_at && <span className="w-2 h-2 rounded-full bg-brand-600" />}</span>
                {(n.message || n.body) && <span className={cn('block text-xs text-gray-500 mt-0.5', open === n.id ? 'whitespace-pre-wrap' : 'line-clamp-2')}>{n.message ?? n.body}</span>}
                <span className="block text-[11px] text-gray-400 mt-0.5">{fmt.datetime(n.created_at)}</span>
              </span>
              <span className="text-gray-300 self-center">›</span>
            </button>
          ))}
        </div>
      )}
    </div>
  )
}
