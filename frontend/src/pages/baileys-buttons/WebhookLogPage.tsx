// src/pages/baileys-buttons/WebhookLogPage.tsx — every event the button gateway sent for a number, and what was done with it
import { Fragment, useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { baileysButtonsApi, type BbWebhookLog } from '@/api'
import { Badge, EmptyState, Pagination, Select, TableSkeleton } from '@/components/ui'
import { getError } from '@/utils'
import NumberSelector from './NumberSelector'
import { useBbNumber } from './useBbNumber'

const VARIANT: Record<string, 'green' | 'gray' | 'red'> = { handled: 'green', ignored: 'gray', failed: 'red' }
const TYPE: Record<string, string> = { reply: 'Button reply', text: 'Typed message', status: 'Connection' }

export default function WebhookLogPage() {
  const { numbers } = useBbNumber()
  const [numberId, setNumberId] = useState<number | null>(null)   // null = all numbers
  const [outcome, setOutcome] = useState('')
  const [rows, setRows] = useState<BbWebhookLog[]>([])
  const [page, setPage] = useState(1)
  const [last, setLast] = useState(1)
  const [loading, setLoading] = useState(true)
  const [open, setOpen] = useState<number | null>(null)

  const load = useCallback(() => {
    setLoading(true)
    return baileysButtonsApi.webhookLog({ number_id: numberId ?? undefined, outcome: outcome || undefined, page })
      .then(r => { setRows(r.data.data); setLast(r.data.last_page) }).catch(e => toast.error(getError(e))).finally(() => setLoading(false))
  }, [numberId, outcome, page])
  useEffect(() => { void load() }, [load])

  return (
    <div className="space-y-5">
      <div className="flex items-start justify-between gap-4 flex-wrap">
        <div>
          <h1 className="page-title">Webhook Log — Button Number</h1>
          <p className="page-sub">Every message and connection event the number reported to Teamzo, and what was done with it. If a customer's message never reaches a flow, look here first.</p>
        </div>
        <button className="btn btn-outline text-xs" onClick={() => void load()}>↻ Refresh</button>
      </div>
      <div className="flex gap-3 flex-wrap items-end">
        <NumberSelector allowAll numbers={numbers} value={numberId} onChange={v => { setNumberId(v); setPage(1) }} />
        <div className="w-48"><Select label="Result" value={outcome} onChange={e => { setOutcome(e.target.value); setPage(1) }}
          options={[{ value: '', label: 'All' }, { value: 'handled', label: 'Handled' }, { value: 'ignored', label: 'Ignored' }, { value: 'failed', label: 'Failed' }]} /></div>
      </div>
      <div className="card"><div className="table-wrapper">
        {loading ? <TableSkeleton rows={8} cols={5} /> : rows.length === 0 ? <EmptyState icon="🧾" title="No webhook events yet" desc="Events appear here as soon as the number receives a message." /> : (
          <table className="table">
            <thead><tr><th>Event</th><th>Number</th><th>Chat</th><th>Result</th><th className="text-right">Time</th></tr></thead>
            <tbody>{rows.map(r => (
              <Fragment key={r.id}>
                <tr className="cursor-pointer" onClick={() => setOpen(open === r.id ? null : r.id)}>
                  <td className="text-sm">{TYPE[r.type] ?? r.type}</td>
                  <td className="text-xs text-gray-500">{numbers.find(n => n.id === r.number_id)?.label ?? (r.session ?? '—')}</td>
                  <td className="text-xs font-mono text-gray-500">{r.chat_id?.split('@')[0] ?? '—'}</td>
                  <td><Badge variant={VARIANT[r.outcome] ?? 'gray'}>{r.outcome}</Badge>{r.detail && <span className="text-xs text-gray-400 ml-2">{r.detail}</span>}</td>
                  <td className="text-right text-xs text-gray-400 whitespace-nowrap">{new Date(r.created_at).toLocaleString('en-IN')}</td>
                </tr>
                {open === r.id && <tr><td colSpan={5}><pre className="text-[11px] bg-gray-50 rounded p-2 overflow-auto max-h-48">{JSON.stringify(r.payload, null, 2)}</pre></td></tr>}
              </Fragment>))}
            </tbody>
          </table>
        )}
      </div></div>
      {last > 1 && <Pagination page={page} lastPage={last} total={last * 25} perPage={25} onChange={setPage} />}
    </div>
  )
}
