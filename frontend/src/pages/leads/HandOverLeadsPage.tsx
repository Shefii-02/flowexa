import { useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { leadSwitchApi, staffApi } from '@/api'
import { Button } from '@/components/ui'
import { confirmDialog } from '@/lib/confirmDialog'
import { getError } from '@/utils'

export default function HandOverLeadsPage() {
  const [staff, setStaff] = useState<{ id: number; name: string }[]>([])
  const [from, setFrom] = useState('')
  const [handing, setHanding] = useState(false)
  useEffect(() => { staffApi.performance().then((r) => setStaff(r.data.performance ?? [])).catch(() => leadSwitchApi.targets().then((r) => setStaff(r.data.data ?? [])).catch(() => {})) }, [])

  const handOver = async () => {
    const who = staff.find((s) => String(s.id) === from)?.name
    if (!from || !(await confirmDialog(`Hand ALL open leads and follow-ups of ${who} to the rest of the team now?`))) return
    setHanding(true)
    try { const { data } = await leadSwitchApi.handOver(+from, 'manual hand-over'); toast.success(data.message); setFrom('') } catch (e) { toast.error(getError(e)) } finally { setHanding(false) }
  }

  return (
    <div className="space-y-5">
      <div><h1 className="text-xl font-bold text-gray-900">Hand over someone's leads</h1>
        <p className="text-sm text-gray-500">Give all open leads and follow-ups of one person to colleagues who are present and under their lead limit (language speakers first). This also happens automatically when someone is deactivated.</p></div>
      <div className="card p-4 flex gap-2 flex-wrap">
        <select className="input w-64" value={from} onChange={(e) => setFrom(e.target.value)}><option value="">Select employee…</option>{staff.map((s) => <option key={s.id} value={s.id}>{s.name}</option>)}</select>
        <Button variant="secondary" onClick={handOver} loading={handing} disabled={!from}>Hand over now</Button>
      </div>
    </div>
  )
}
