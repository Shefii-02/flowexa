import { useCallback, useEffect, useState } from 'react'
import toast from 'react-hot-toast'
import { Spinner } from '@/components/ui'
import { getError } from '@/utils'
import { mcpApi, type McpConnection, type McpSettings, type McpToolModule } from '@/api/mcpApi'
import { CompanySwitch, HowToConnect } from './ai-connections/OverviewSections'
import ConnectionsTable from './ai-connections/ConnectionsTable'
import FeaturesCard from './ai-connections/FeaturesCard'
import ActivityLog from './ai-connections/ActivityLog'
import ApiKeyCard from './ai-connections/ApiKeyCard'
import UsageGuide from './ai-connections/UsageGuide'

export type McpSection = 'connect' | 'guide' | 'features' | 'logs'

const SECTION_TITLES: Record<McpSection, [string, string]> = {
  connect:  ['🔗 MCP Connection', 'How to connect Claude and other AI apps to Teamzo, and who is connected.'],
  guide:    ['📖 How to use MCP', 'How to talk to Claude through the connector, what each permission means, and how to manage usage.'],
  features: ['🎛️ MCP features & controls', 'Switch the connector on or off and choose which features AI apps may use.'],
  logs:     ['📜 MCP activity logs', 'Everything AI apps did in Teamzo through the connector.'],
}

/** Sidebar → Integrations → MCP Connection: Connect (instructions + connections), Features & controls, Logs. Hidden from the menu (and replaced by the "locked" page) when the plan lacks ai_connector. */
export default function AiConnectionsPage({ section = 'connect' }: { section?: McpSection }) {
  const [settings, setSettings] = useState<McpSettings | null>(null)
  const [modules, setModules] = useState<McpToolModule[]>([])
  const [mine, setMine] = useState<McpConnection[] | null>(null)
  const [all, setAll] = useState<McpConnection[] | null>(null)
  const [notInPlan, setNotInPlan] = useState(false)
  const [failed, setFailed] = useState(false)
  const [saving, setSaving] = useState(false)
  const [logKey, setLogKey] = useState(0)   // bump to reload the activity log after a change

  const loadConnections = useCallback((admin: boolean) => {
    mcpApi.mine().then(r => setMine(r.data)).catch(() => setMine([]))
    if (admin) mcpApi.all().then(r => setAll(r.data)).catch(() => setAll([]))
  }, [])

  useEffect(() => {
    mcpApi.settings().then(r => {
      setSettings(r.data)
      loadConnections(r.data.can_manage)
      mcpApi.tools().then(t => setModules(t.data)).catch(e => toast.error(getError(e)))
    }).catch(e => {
      if (e?.response?.status === 403 && e.response.data?.error_code === 'module_not_available') setNotInPlan(true)
      else { toast.error(getError(e)); setFailed(true) }
    })
  }, [loadConnections])

  const toggle = async (enabled: boolean) => {
    if (!settings) return
    const prev = settings
    setSettings({ ...settings, enabled }); setSaving(true)
    try { setSettings((await mcpApi.setEnabled(enabled)).data); setLogKey(k => k + 1) }
    catch (e) { setSettings(prev); toast.error(getError(e)) } finally { setSaving(false) }
  }

  if (notInPlan) return <div className="card"><div className="card-body text-sm text-gray-600">AI connectors are not part of your plan.</div></div>
  if (failed) return <div className="card"><div className="card-body text-sm text-gray-600">Could not load AI connections. Refresh to try again.</div></div>
  if (!settings) return <div className="flex justify-center py-20"><Spinner /></div>
  const admin = settings.can_manage

  return (
    <div className="space-y-5">
      <div><h1 className="page-title">{SECTION_TITLES[section][0]}</h1><p className="page-sub">{SECTION_TITLES[section][1]}</p></div>
      {section === 'connect' && (<>
        {!settings.enabled && <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-800">The connector is switched off for your company. Turn it on under <b>Features &amp; controls</b> first.</div>}
        <HowToConnect mcpUrl={settings.mcp_url} />
        <ApiKeyCard mcpUrl={settings.mcp_url} onCreated={() => { loadConnections(admin); setLogKey(k => k + 1) }} />
        <ConnectionsTable title="My connections" rows={mine} onRevoke={mcpApi.revokeMine} onRevoked={() => { loadConnections(admin); setLogKey(k => k + 1) }} />
        {admin && <ConnectionsTable title="All connections" showUser rows={all} onRevoke={mcpApi.revoke} onRevoked={() => { loadConnections(admin); setLogKey(k => k + 1) }} />}
      </>)}
      {section === 'features' && (<>
        <CompanySwitch settings={settings} saving={saving} onToggle={toggle} />
        <FeaturesCard modules={modules} setModules={setModules} canManage={admin} />
      </>)}
      {section === 'guide' && <UsageGuide canManage={admin} />}
      {section === 'logs' && <ActivityLog refresh={logKey} isAdmin={admin} modules={modules} />}
    </div>
  )
}
