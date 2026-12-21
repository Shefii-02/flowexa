import { useState } from 'react'
import toast from 'react-hot-toast'
import { Badge, Button, ConfirmModal, EmptyState } from '@/components/ui'
import { getError } from '@/utils'
import { mcpApi, type McpConnection } from '@/api/mcpApi'
import { ScopeBadge, when } from './shared'

/** "My connections" and (with `showUser`) "All connections". Strings come from other apps, so they render as text only. */
export default function ConnectionsTable({ title, rows, showUser, onRevoke, onRevoked }: {
  title: string; rows: McpConnection[] | null; showUser?: boolean
  onRevoke: (id: number) => Promise<unknown>; onRevoked: () => void
}) {
  const [target, setTarget] = useState<McpConnection | null>(null)
  const [busy, setBusy] = useState(false)
  const copyKey = async (c: McpConnection) => {
    try { await navigator.clipboard.writeText((await mcpApi.showKey(c.id)).data.key); toast.success('API key copied.') }
    catch (e) { toast.error(getError(e)) }
  }
  const confirm = async () => {
    if (!target) return
    setBusy(true)
    try { await onRevoke(target.id); toast.success('Connection revoked.'); setTarget(null); onRevoked() }
    catch (e) { toast.error(getError(e)) } finally { setBusy(false) }
  }
  return (
    <div className="card">
      <div className="card-header"><h3 className="card-title">{title}</h3></div>
      {rows && rows.length === 0 ? <EmptyState icon="🔌" title="No connections yet" desc="Apps appear here once someone signs in through the connect steps above, or you create an API key." /> : (
        <div className="table-wrapper">
          <table className="table">
            <thead><tr>{showUser && <th>User</th>}<th>App</th><th>Access</th><th>Connected</th><th>Last used</th><th /></tr></thead>
            <tbody>
              {(rows ?? []).map(c => (
                <tr key={c.id}>
                  {showUser && <td>{c.user?.name ?? <span className="text-gray-400">Deleted user</span>}</td>}
                  <td className="font-medium">{c.client_name}{c.type === 'api_key' && <Badge className="ml-2">API key</Badge>}</td>
                  <td><div className="flex flex-wrap gap-1">{c.scopes.map(s => <ScopeBadge key={s} scope={s} />)}</div></td>
                  <td className="text-xs text-gray-500">{when(c.created_at)}</td>
                  <td className="text-xs text-gray-500">{c.last_used_at ? when(c.last_used_at) : <Badge>Never</Badge>}</td>
                  <td className="text-right whitespace-nowrap">
                    {!showUser && c.can_copy && <Button size="sm" variant="secondary" className="mr-2" onClick={() => copyKey(c)}>Copy key</Button>}
                    <Button size="sm" variant="danger" onClick={() => setTarget(c)}>Revoke</Button>
                  </td>
                </tr>))}
            </tbody>
          </table>
        </div>)}
      <ConfirmModal open={!!target} title="Revoke this connection?" confirmLabel="Revoke" loading={busy} confirmVariant="danger"
        message={<>{target?.client_name}{showUser && target?.user ? ` (${target.user.name})` : ''} will stop working straight away and has to be connected again.</>}
        onConfirm={confirm} onCancel={() => setTarget(null)} />
    </div>
  )
}
