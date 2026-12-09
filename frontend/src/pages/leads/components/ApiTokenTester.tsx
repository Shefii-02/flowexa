// "Test a token": paste a token, press Test — it calls the real Lead API (GET /public/leads/meta) with it and says what came back —
// plus a copy-ready curl for creating a lead with that token.
import { useState } from 'react'
import toast from 'react-hot-toast'
import { Button } from '@/components/ui'

export default function ApiTokenTester({ baseUrl }: { baseUrl: string }) {
  const [token, setToken] = useState('')
  const [busy, setBusy] = useState(false)
  const [res, setRes] = useState<{ ok: boolean; status: number; text: string } | null>(null)
  const t = token.trim() || 'YOUR_TOKEN'
  const curl = `curl -X POST '${baseUrl}' \\\n  -H 'Authorization: Bearer ${t}' \\\n  -H 'Content-Type: application/json' \\\n  -d '{"name":"Test Customer","phone":"9876543210","notes":"Created from the API test"}'`

  const test = async () => {
    if (!token.trim()) { toast.error('Paste the token first.'); return }
    setBusy(true); setRes(null)
    try {
      const r = await fetch(`${baseUrl}/meta`, { headers: { Authorization: `Bearer ${token.trim()}`, Accept: 'application/json' } })
      const body = await r.json().catch(() => ({}))
      setRes({ ok: r.ok, status: r.status, text: r.ok ? 'The token works. It can read leads' + (body?.data?.categories ? ` and sees ${body.data.categories.length} categor${body.data.categories.length === 1 ? 'y' : 'ies'}.` : '.')
        : (body?.message || (r.status === 401 ? 'The token is wrong, disabled or expired.' : `The API answered ${r.status}.`)) })
    } catch { setRes({ ok: false, status: 0, text: 'Could not reach the API from this browser (network or CORS).' }) }
    finally { setBusy(false) }
  }

  return (
    <div className="rounded-xl border border-gray-200 bg-white p-4 space-y-3">
      <div><p className="font-medium text-gray-900">Test a token</p><p className="text-xs text-gray-500">Tokens are only shown once when created, so paste it here to check it. Nothing is saved.</p></div>
      <div className="flex flex-wrap gap-2">
        <input className="input flex-1 min-w-[240px] font-mono text-xs" placeholder="tzl_…" value={token} onChange={(e) => { setToken(e.target.value); setRes(null) }} />
        <Button onClick={test} loading={busy}>Test token</Button>
      </div>
      {res && <p className={`text-sm rounded-lg px-3 py-2 ${res.ok ? 'bg-green-50 text-green-800' : 'bg-red-50 text-red-700'}`}>{res.ok ? '✅' : '❌'} {res.text}</p>}
      <div>
        <div className="flex items-center justify-between"><p className="text-xs font-medium text-gray-600">Example request — create a lead</p>
          <button className="text-xs text-brand-600 hover:underline" onClick={() => { navigator.clipboard?.writeText(curl); toast.success('Copied') }}>Copy</button></div>
        <pre className="mt-1 text-[11px] bg-gray-900 text-gray-100 rounded-lg p-3 overflow-x-auto whitespace-pre-wrap break-all">{curl}</pre>
      </div>
    </div>
  )
}
