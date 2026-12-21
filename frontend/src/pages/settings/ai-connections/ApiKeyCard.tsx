import { useState } from 'react'
import toast from 'react-hot-toast'
import { Button, Input } from '@/components/ui'
import { getError } from '@/utils'
import { mcpApi } from '@/api/mcpApi'
import { SCOPE_LABEL } from './shared'

const SCOPES = ['teamzo.read', 'teamzo.write', 'teamzo.send'] as const

async function copy(text: string) {
  try { await navigator.clipboard.writeText(text); toast.success('Copied.') } catch { toast.error('Could not copy. Select the text and copy it by hand.') }
}

/** For AI apps that ask for an API key instead of a browser login. The key is shown once; only its hash is stored. */
export default function ApiKeyCard({ mcpUrl, onCreated }: { mcpUrl: string; onCreated: () => void }) {
  const [name, setName] = useState('')
  const [scopes, setScopes] = useState<string[]>(['teamzo.read'])
  const [days, setDays] = useState('')
  const [busy, setBusy] = useState(false)
  const [key, setKey] = useState<string | null>(null)

  const toggle = (s: string) => setScopes(v => v.includes(s) ? v.filter(x => x !== s) : [...v, s])
  const create = async () => {
    if (!name.trim()) { toast.error('Give the key a name, for example the app that will use it.'); return }
    setBusy(true)
    try {
      const r = await mcpApi.createKey({ name: name.trim(), scopes, ...(days ? { expires_in_days: Number(days) } : {}) })
      setKey(r.data.key); setName(''); onCreated()
    } catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }

  return (
    <div className="card">
      <div className="card-header"><h3 className="card-title">API key (for apps that ask for one)</h3></div>
      <div className="card-body space-y-4">
        <p className="text-sm text-gray-600">Use this when an app asks for an API key or an Authorization header instead of opening a browser login. The key acts as you, with the access you choose below.</p>
        {key ? (
          <div className="space-y-2 rounded-lg border border-amber-200 bg-amber-50 p-3">
            <p className="text-sm font-medium text-amber-900">Copy your key now. It is shown only once.</p>
            <div className="flex gap-2">
              <input readOnly className="input font-mono text-xs" value={key} onFocus={e => e.currentTarget.select()} />
              <Button variant="secondary" onClick={() => copy(key)}>Copy</Button>
            </div>
            <p className="text-xs text-amber-800">URL: <span className="font-mono">{mcpUrl}</span> · Header: <span className="font-mono">Authorization: Bearer {'<key>'}</span></p>
            <Button size="sm" variant="secondary" onClick={() => setKey(null)}>Done</Button>
          </div>
        ) : (
          <div className="space-y-3">
            <div className="grid gap-3 sm:grid-cols-2">
              <Input label="Key name" value={name} maxLength={100} placeholder="e.g. Muse desktop" onChange={e => setName(e.target.value)} />
              <Input label="Expires after (days, optional)" type="number" min={1} max={730} value={days} placeholder="Never" onChange={e => setDays(e.target.value)} />
            </div>
            <div className="flex flex-wrap gap-4 text-sm text-gray-700">
              {SCOPES.map(s => (
                <label key={s} className="flex items-center gap-1.5">
                  <input type="checkbox" checked={s === 'teamzo.read' || scopes.includes(s)} disabled={s === 'teamzo.read'} onChange={() => toggle(s)} />
                  {SCOPE_LABEL[s]}
                </label>))}
            </div>
            <Button loading={busy} onClick={create}>Create API key</Button>
          </div>)}
      </div>
    </div>
  )
}
