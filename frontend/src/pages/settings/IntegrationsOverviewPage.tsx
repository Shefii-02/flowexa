import { useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { api } from '@/api/client'
import { usePermission } from '@/store'
import { Spinner } from '@/components/ui'

type Tile = { key: string; label: string; to: string; status: 'connected' | 'error' | 'not_connected'; detail: string | null; last_sync: string | null }
const ICON: Record<string, string> = { google_sheets: '📊', google_drive: '🗂️', google_calendar: '📅', email: '✉️', meta: '📣', whatsapp: '💬' }
const when = (i: string | null) => i ? new Date(i).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : null

/** Integrations: every connection at a glance — connected / error / not connected — each opening its own settings. (/settings/integrations used to jump straight to Google Sheets.) */
export default function IntegrationsOverviewPage() {
  const nav = useNavigate()
  const [tiles, setTiles] = useState<Tile[] | null>(null)
  const can = usePermission('integrations.view')
  useEffect(() => { if (!can) { setTiles([]); return } api.get('/integrations/status').then(r => setTiles(r.data.data)).catch(() => setTiles([])) }, [can])
  if (!tiles) return <div className="flex justify-center py-20"><Spinner /></div>
  return (
    <div className="space-y-4">
      <div><h1 className="page-title">🔌 Integrations</h1><p className="page-sub">Everything connected to your account — open one to connect, reconnect or change it.</p></div>
      <div className="grid sm:grid-cols-2 lg:grid-cols-3 gap-3">
        {tiles.map(t => (
          <button key={t.key} onClick={() => nav(t.to)} className="bg-white border border-gray-200 rounded-xl p-4 text-left hover:border-indigo-200">
            <div className="flex items-center justify-between"><span className="text-2xl">{ICON[t.key] ?? '🔌'}</span>
              <span className={`text-xs px-2 py-0.5 rounded-full ${t.status === 'connected' ? 'bg-green-50 text-green-700' : t.status === 'error' ? 'bg-red-50 text-red-700' : 'bg-gray-100 text-gray-500'}`}>{t.status === 'connected' ? 'Connected' : t.status === 'error' ? 'Needs attention' : 'Not connected'}</span></div>
            <p className="text-sm font-semibold text-gray-900 mt-2">{t.label}</p>
            <p className="text-xs text-gray-500 truncate mt-0.5">{t.detail ?? (t.status === 'not_connected' ? 'Not set up yet' : '')}</p>
            {when(t.last_sync) && <p className="text-[11px] text-gray-400 mt-1">Last sync {when(t.last_sync)}</p>}
            <p className="text-xs text-indigo-600 mt-2">{t.status === 'connected' ? 'Manage' : t.status === 'error' ? 'Reconnect' : 'Connect'} →</p>
          </button>))}
      </div>
    </div>
  )
}
