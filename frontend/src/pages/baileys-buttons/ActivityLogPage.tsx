// src/pages/baileys-buttons/ActivityLogPage.tsx — what happened in Flow Chat Button: flows, surveys, the number, replies, failures
import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { baileysButtonsApi, type BbActivity } from '@/api'
import { Badge, EmptyState, Pagination, Select, TableSkeleton } from '@/components/ui'
import { getError } from '@/utils'
import NumberSelector from './NumberSelector'
import { useBbNumber } from './useBbNumber'

const TYPES = [
  ['', 'All activity'], ['flow.created', 'Flow created'], ['flow.updated', 'Flow edited'], ['flow.activated', 'Flow activated'], ['flow.deactivated', 'Flow deactivated'], ['flow.deleted', 'Flow deleted'],
  ['node.created', 'Step added'], ['node.updated', 'Step edited'], ['node.deleted', 'Step deleted'],
  ['survey.created', 'Survey created'], ['survey.updated', 'Survey edited'], ['survey.activated', 'Survey activated'], ['survey.completed', 'Survey completed'], ['survey.deleted', 'Survey deleted'],
  ['session.connected', 'Number connected'], ['session.disconnected', 'Number disconnected'], ['channel.switched', 'Channel switched'],
  ['reply.received', 'Customer message'], ['send.failed', 'Send failed'],
  ['number.created', 'Number added'], ['number.updated', 'Number renamed'], ['number.reconnected', 'Number reconnecting'], ['number.deleted', 'Number deleted'],
]
const variant = (t: string): 'red' | 'green' | 'blue' | 'gray' => t === 'send.failed' ? 'red' : t.endsWith('completed') || t.endsWith('activated') ? 'green' : t.startsWith('reply') ? 'blue' : 'gray'

export default function ActivityLogPage() {
  const { numbers } = useBbNumber()
  const [numberId, setNumberId] = useState<number | null>(null)   // null = all numbers
  const [rows, setRows] = useState<BbActivity[]>([])
  const [type, setType] = useState('')
  const [from, setFrom] = useState('')
  const [to, setTo] = useState('')
  const [page, setPage] = useState(1)
  const [last, setLast] = useState(1)
  const [loading, setLoading] = useState(true)

  const load = useCallback(() => {
    setLoading(true)
    return baileysButtonsApi.activity({ number_id: numberId ?? undefined, type: type || undefined, from: from || undefined, to: to || undefined, page })
      .then(r => { setRows(r.data.data); setLast(r.data.last_page) }).catch(e => toast.error(getError(e))).finally(() => setLoading(false))
  }, [numberId, type, from, to, page])
  useEffect(() => { void load() }, [load])

  return (
    <div className="space-y-5">
      <div>
        <h1 className="page-title">Activity Log — Flow Chat Button</h1>
        <p className="page-sub">Flows, surveys, your button number, customer replies and send failures.</p>
      </div>
      <div className="flex gap-3 flex-wrap items-end">
        <NumberSelector allowAll numbers={numbers} value={numberId} onChange={v => { setNumberId(v); setPage(1) }} />
        <div className="w-56"><Select label="Type" value={type} onChange={e => { setType(e.target.value); setPage(1) }} options={TYPES.map(([value, label]) => ({ value, label }))} /></div>
        <div><label className="label">From</label><input type="date" className="input" value={from} onChange={e => { setFrom(e.target.value); setPage(1) }} /></div>
        <div><label className="label">To</label><input type="date" className="input" value={to} onChange={e => { setTo(e.target.value); setPage(1) }} /></div>
      </div>
      <div className="card"><div className="table-wrapper">
        {loading ? <TableSkeleton rows={8} cols={4} /> : rows.length === 0 ? <EmptyState icon="🧾" title="Nothing logged yet" desc="Activity shows up here as you build and use flows and surveys." /> : (
          <table className="table">
            <thead><tr><th>Event</th><th>Number</th><th>What happened</th><th className="text-right">Time</th></tr></thead>
            <tbody>{rows.map(r => (
              <tr key={r.id}>
                <td><Badge variant={variant(r.type)}>{TYPES.find(t => t[0] === r.type)?.[1] ?? r.type}</Badge></td>
                <td className="text-xs text-gray-500">{numbers.find(n => n.id === r.number_id)?.label ?? '—'}</td>
                <td className="text-sm">{r.summary}</td>
                <td className="text-right text-xs text-gray-400 whitespace-nowrap">{new Date(r.created_at).toLocaleString('en-IN')}</td>
              </tr>))}
            </tbody>
          </table>
        )}
      </div></div>
      {last > 1 && <Pagination page={page} lastPage={last} total={last * 25} perPage={25} onChange={setPage} />}
    </div>
  )
}
