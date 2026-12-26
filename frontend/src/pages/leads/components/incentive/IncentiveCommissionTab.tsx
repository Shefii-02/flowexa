// Leads Settings → Incentive & Commission: settings, ledger, leaderboard, converted-leads audit history and reports.
import { useState } from 'react'
import { usePermission } from '@/store'
import PolicySettings from './PolicySettings'
import LedgerPanel from './LedgerPanel'
import PerformancePanel from './PerformancePanel'
import AdmissionsPanel from './AdmissionsPanel'
import ReportsPanel from './ReportsPanel'

const SUBS = [['settings', 'Settings'], ['ledger', 'Ledger'], ['leaderboard', 'Leaderboard'], ['admissions', 'Converted leads'], ['reports', 'Reports']] as const

export default function IncentiveCommissionTab() {
  const canManage = usePermission('leads.manage')
  const [sub, setSub] = useState<(typeof SUBS)[number][0]>('settings')
  if (!canManage) return <div className="card p-6 text-sm text-gray-500">You need the “manage leads” permission to open the Incentive &amp; Commission settings.</div>
  return (
    <div className="space-y-4">
      <div className="flex gap-1 border-b border-gray-200">{SUBS.map(([k, l]) => <button key={k} type="button" onClick={() => setSub(k)} className={`px-3 py-1.5 text-sm -mb-px border-b-2 ${sub === k ? 'border-brand-600 text-brand-700 font-medium' : 'border-transparent text-gray-500 hover:text-gray-700'}`}>{l}</button>)}</div>
      {sub === 'settings' && <PolicySettings />}
      {sub === 'ledger' && <LedgerPanel />}
      {sub === 'leaderboard' && <PerformancePanel />}
      {sub === 'admissions' && <AdmissionsPanel />}
      {sub === 'reports' && <ReportsPanel />}
    </div>
  )
}
