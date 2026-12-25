// A small "which number" picker for the Flow Chat Button pages.
import type { BbNumber } from '@/api'

const dot = (state: string) => state === 'open' ? '🟢' : state === 'qr' || state === 'connecting' ? '🟡' : '⚪'

export default function NumberSelector({ numbers, value, onChange, allowAll }: { numbers: BbNumber[]; value: number | null; onChange: (id: number | null) => void; allowAll?: boolean }) {
  return (
    <div>
      <label className="label">Number</label>
      <select className="select min-w-[14rem]" value={value ?? ''} onChange={e => onChange(e.target.value ? Number(e.target.value) : null)}>
        {allowAll && <option value="">All numbers</option>}
        {numbers.map(n => <option key={n.id} value={n.id}>{dot(n.state)} {n.label}{n.phone ? ` · +${n.phone}` : ''}</option>)}
      </select>
    </div>
  )
}
