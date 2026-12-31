import { useNavigate } from 'react-router-dom'
import { SectionHeader } from './primitives'
import { QLink } from './SalesShortMenu'
import { CommonTabs } from './CommonTabs'
import { useWorkspace } from '@/lib/workspace'
import { cn } from '@/utils'

// ── Company Admin menu ────────────────────────────────────────────────────────
// One entry per team instead of 140 links in 20 groups: each switches to that team's own view (the same switch as the header menu). The full tree is
// one click away under "Show full menu".
const TEAMS: [key: string, icon: string, label: string][] = [
  ['sales', '💼', 'Sales'], ['marketing', '📣', 'Marketing'], ['hr', '👥', 'HR'], ['accounts', '🧾', 'Accounts'], ['administrators', '🛡️', 'Administrators'], ['rnd', '🧪', 'R&D Lab'],
]

export function CompanyAdminNav() {
  const nav = useNavigate(); const ws = useWorkspace()
  const teams = TEAMS.filter(([k]) => ws.list.includes(k))
  return (
    <>
      <QLink top personal to="/dashboard" icon="🏢" label="Company overview" />
      <SectionHeader label="Teams" />
      {teams.map(([k, icon, label]) => (
        <button key={k} onClick={() => { ws.choose(k); nav('/dashboard') }} className={cn('w-full flex items-center gap-2.5 px-2 py-1.5 rounded-lg text-sm text-left transition-colors', 'text-gray-600 hover:bg-gray-50 hover:text-gray-800')}>
          <span className="text-base w-5 text-center leading-none">{icon}</span><span className="flex-1">{label}</span><span className="text-gray-300">›</span>
        </button>))}
      <QLink top personal to="/services-pricing" icon="💎" label="Services & Pricing" />
      <CommonTabs prefix="ca" />
    </>
  )
}
