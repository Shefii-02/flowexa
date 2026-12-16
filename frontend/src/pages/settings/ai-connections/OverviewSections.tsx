import { Button } from '@/components/ui'
import toast from 'react-hot-toast'
import type { McpSettings } from '@/api/mcpApi'
import { Switch } from './shared'

async function copy(text: string) {
  try { await navigator.clipboard.writeText(text); toast.success('Copied.') } catch { toast.error('Could not copy. Select the text and copy it by hand.') }
}

/** 1. Company switch. Admins toggle it; everyone else reads the status. */
export function CompanySwitch({ settings, saving, onToggle }: { settings: McpSettings; saving: boolean; onToggle: (v: boolean) => void }) {
  return (
    <div className="card">
      <div className="card-body space-y-3">
        {settings.can_manage ? (
          <div className="flex items-center justify-between gap-4">
            <div>
              <p className="text-sm font-semibold text-gray-900">Allow AI connectors (Claude and other AI apps)</p>
              <p className="text-xs text-gray-500 mt-0.5">When off, every connected app stops working at once. Existing connections stay listed.</p>
            </div>
            <Switch checked={settings.enabled} onChange={onToggle} disabled={saving} label="Allow AI connectors" />
          </div>
        ) : (
          <p className="text-sm text-gray-700">AI connectors are <strong>{settings.enabled ? 'on' : 'off'}</strong> for your company.</p>
        )}
        {settings.ip_allowlist_active && (
          <p className="text-xs rounded-lg border border-amber-200 bg-amber-50 text-amber-800 px-3 py-2">
            Claude connects from Anthropic's servers, so your IP allowlist does not apply to AI connections. Turning this on is the control.
          </p>
        )}
      </div>
    </div>
  )
}

/** 2. How to connect. */
export function HowToConnect({ mcpUrl }: { mcpUrl: string }) {
  const cmd = `claude mcp add --transport http teamzo ${mcpUrl}`
  return (
    <div className="card">
      <div className="card-header"><h3 className="card-title">How to connect</h3></div>
      <div className="card-body space-y-4">
        <div>
          <label className="label">MCP URL</label>
          <div className="flex gap-2">
            <input readOnly className="input font-mono text-xs" value={mcpUrl} onFocus={e => e.currentTarget.select()} />
            <Button variant="secondary" onClick={() => copy(mcpUrl)}>Copy</Button>
          </div>
        </div>
        <div>
          <p className="text-sm font-medium text-gray-800 mb-1">In claude.ai</p>
          <ol className="list-decimal pl-5 text-sm text-gray-600 space-y-0.5">
            <li>Open Claude → Settings → Connectors</li>
            <li>Click Add custom connector</li>
            <li>Paste the URL above and click Add</li>
            <li>Sign in to Teamzo and choose what Claude may do</li>
          </ol>
        </div>
        <div>
          <p className="text-sm font-medium text-gray-800 mb-1">In Claude Code</p>
          <div className="flex gap-2 items-start">
            <pre className="flex-1 overflow-x-auto rounded-lg bg-gray-900 text-gray-100 text-xs p-3 whitespace-pre-wrap break-all">{cmd}</pre>
            <Button variant="secondary" onClick={() => copy(cmd)}>Copy</Button>
          </div>
        </div>
        <p className="text-xs text-gray-500">Other AI apps that support MCP connectors can use the same URL.</p>
      </div>
    </div>
  )
}
