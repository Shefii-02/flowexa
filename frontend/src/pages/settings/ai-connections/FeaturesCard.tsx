import { useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { Badge } from '@/components/ui'
import { getError } from '@/utils'
import { mcpApi, type McpToolModule } from '@/api/mcpApi'
import { ScopeBadge, Switch, humanize } from './shared'
import { exampleFor } from './guideContent'

/** 5. Features Claude can use: tools grouped by module. Admins switch a module or a single tool; changes apply at once and roll back on error. */
export default function FeaturesCard({ modules, setModules, canManage }: {
  modules: McpToolModule[]; setModules: (fn: (m: McpToolModule[]) => McpToolModule[]) => void; canManage: boolean
}) {
  const [pending, setPending] = useState<Set<string>>(new Set())

  const apply = async (changes: { tool: string; enabled: boolean }[]) => {
    const want = new Map(changes.map(c => [c.tool, c.enabled]))
    const before = new Map<string, boolean>()
    modules.forEach(m => m.tools.forEach(t => { if (want.has(t.name)) before.set(t.name, t.enabled) }))
    const set = (vals: Map<string, boolean>) => setModules(ms => ms.map(m => ({ ...m, tools: m.tools.map(t => vals.has(t.name) ? { ...t, enabled: vals.get(t.name)! } : t) })))
    set(want)
    setPending(p => new Set([...p, ...want.keys()]))
    try { await mcpApi.setTools(changes) }
    catch (e) { set(before); toast.error(getError(e)) }
    finally { setPending(p => { const n = new Set(p); want.forEach((_, k) => n.delete(k)); return n }) }
  }

  return (
    <div className="space-y-3">
      <div>
        <h2 className="text-base font-semibold text-gray-900">Features Claude can use</h2>
        <p className="text-xs text-gray-500">Each feature shows a sample command you can say to Claude. <Link className="text-brand-600 underline" to="/settings/ai-connections/guide">Full guide with all commands →</Link></p>
        <p className="text-xs text-gray-500">{canManage ? 'Choose which actions connected AI apps may use for your company. People still only reach what their own role allows.' : 'The actions connected AI apps may use for your company. Only an admin can change these.'}</p>
      </div>
      {modules.map(m => {
        const locked = !m.in_plan
        const allOn = m.tools.length > 0 && m.tools.every(t => t.enabled)
        return (
          <div key={m.module} className={`card ${locked ? 'opacity-60' : ''}`}>
            <div className="card-header">
              <div className="flex items-center gap-2"><h3 className="card-title">{m.module_label}</h3>{locked && <Badge variant="gray" className="normal-case">Not in your plan</Badge>}</div>
              {canManage && <Switch checked={allOn} disabled={locked || m.tools.some(t => pending.has(t.name))} label={`All ${m.module_label} features`}
                onChange={v => apply(m.tools.map(t => ({ tool: t.name, enabled: v })))} />}
            </div>
            <div className="divide-y divide-gray-100">
              {m.tools.map(t => (
                <div key={t.name} className="flex items-start justify-between gap-4 px-4 py-2.5">
                  <div className="min-w-0">
                    <div className="flex items-center gap-2"><p className="text-sm font-medium text-gray-900">{t.label || humanize(t.name)}</p><ScopeBadge scope={t.scope} /></div>
                    <p className="text-xs text-gray-500 mt-0.5">{t.description}</p>
                    {exampleFor(t.name) && <p className="text-xs text-gray-400 mt-1">Try saying: <span className="italic text-gray-500">“{exampleFor(t.name)}”</span></p>}
                  </div>
                  {canManage
                    ? <Switch checked={t.enabled} disabled={locked || pending.has(t.name)} label={t.label || humanize(t.name)} onChange={v => apply([{ tool: t.name, enabled: v }])} />
                    : <Badge variant={t.enabled && !locked ? 'green' : 'gray'}>{t.enabled && !locked ? 'On' : 'Off'}</Badge>}
                </div>))}
            </div>
          </div>)
      })}
    </div>
  )
}
