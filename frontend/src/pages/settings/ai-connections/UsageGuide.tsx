import { useEffect, useMemo, useState } from 'react'
import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { ScopeBadge } from './shared'
import { GUIDE_SECTIONS } from './guideContent'
import { COVERED, GUIDE_GROUPS, LIMITS, NOT_COVERED } from './coverage'

async function copy(text: string) {
  try { await navigator.clipboard.writeText(text); toast.success('Copied. Paste it into Claude.') } catch { toast.error('Could not copy. Select the text and copy it by hand.') }
}

const Step = ({ n, title, children }: { n: number; title: string; children: React.ReactNode }) => (
  <div className="flex gap-3">
    <span className="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand-100 text-xs font-semibold text-brand-700">{n}</span>
    <div className="text-sm text-gray-600"><p className="font-medium text-gray-800">{title}</p>{children}</div>
  </div>
)


type NavLinkItem = { id: string; label: string; icon?: string; count?: number }
type NavBlock = { heading: string; items: NavLinkItem[] }

const jump = (id: string) => document.getElementById(id)?.scrollIntoView({ behavior: 'smooth', block: 'start' })

/** Side navigation for the guide: a sticky list on wide screens, a jump menu on phones. The link of the section being read is highlighted. */
function GuideNav({ blocks }: { blocks: NavBlock[] }) {
  const ids = useMemo(() => blocks.flatMap(b => b.items.map(i => i.id)), [blocks])
  const [active, setActive] = useState(ids[0] ?? '')

  useEffect(() => {
    if (typeof IntersectionObserver === 'undefined') return
    const seen = new Map<string, number>()
    const pick = () => { const top = [...seen.entries()].sort((a, b) => a[1] - b[1])[0]; if (top) setActive(top[0]) }
    const io = new IntersectionObserver(entries => {
      entries.forEach(e => { if (e.isIntersecting) seen.set(e.target.id, e.boundingClientRect.top); else seen.delete(e.target.id) })
      pick()
    }, { rootMargin: '-80px 0px -65% 0px' })
    ids.forEach(id => { const el = document.getElementById(id); if (el) io.observe(el) })
    return () => io.disconnect()
  }, [ids])

  return (
    <>
      {/* phones and tablets: one jump menu */}
      <div className="lg:hidden card"><div className="card-body">
        <label className="label" htmlFor="guide-jump">Jump to</label>
        <select id="guide-jump" className="select w-full" value={active} onChange={e => { setActive(e.target.value); jump(e.target.value) }}>
          {blocks.map(b => <optgroup key={b.heading} label={b.heading}>{b.items.map(i => <option key={i.id} value={i.id}>{i.icon ? `${i.icon} ` : ''}{i.label}</option>)}</optgroup>)}
        </select>
      </div></div>

      {/* wide screens: sticky side list */}
      <nav aria-label="Guide sections" className="hidden lg:block lg:sticky lg:top-20 lg:self-start lg:max-h-[calc(100vh-6rem)] lg:overflow-y-auto pr-1">
        <div className="space-y-4 text-sm">
          {blocks.map(b => (
            <div key={b.heading}>
              <p className="px-2 pb-1 text-[11px] font-semibold uppercase tracking-wide text-gray-400">{b.heading}</p>
              <ul className="space-y-0.5">
                {b.items.map(i => (
                  <li key={i.id}>
                    <a href={`#${i.id}`} onClick={e => { e.preventDefault(); setActive(i.id); jump(i.id) }} aria-current={active === i.id ? 'true' : undefined}
                      className={`flex items-center gap-2 rounded-lg px-2 py-1.5 text-[13px] transition-colors ${active === i.id ? 'bg-brand-100 font-medium text-brand-700' : 'text-gray-600 hover:bg-gray-50 hover:text-gray-800'}`}>
                      {i.icon && <span aria-hidden>{i.icon}</span>}
                      <span className="min-w-0 flex-1 truncate">{i.label}</span>
                      {i.count !== undefined && <span className="shrink-0 text-[10px] text-gray-400">{i.count}</span>}
                    </a>
                  </li>
                ))}
              </ul>
            </div>
          ))}
        </div>
      </nav>
    </>
  )
}

/** "How to use" page: what the connector is, how to talk to it, what each permission means, and how a company admin manages it. */
export default function UsageGuide({ canManage }: { canManage: boolean }) {
  const [q, setQ] = useState('')
  const query = q.trim().toLowerCase()
  // search: a section stays when its title matches (all its commands show) or when some of its commands match (only those show)
  const sections = useMemo(() => GUIDE_SECTIONS.map(sec => {
    if (!query) return sec
    if (sec.title.toLowerCase().includes(query)) return sec
    const commands = sec.commands.filter(c => c.say.toLowerCase().includes(query) || (c.note ?? '').toLowerCase().includes(query))
    return commands.length ? { ...sec, commands, steps: undefined } : null
  }).filter((x): x is NonNullable<typeof x> => !!x), [query])
  const shown = new Set(sections.map(s => s.id))
  const byId = new Map(sections.map(s => [s.id, s]))
  // sections the groups do not list still get shown (under "More"), so a new section is never lost
  const grouped = new Set(GUIDE_GROUPS.flatMap(g => g.ids))
  const orphans = sections.filter(s => !grouped.has(s.id))

  const short = (t: string) => t.split(':')[0]
  const navBlocks: NavBlock[] = [
    { heading: 'Start here', items: [
      { id: 'mcp-what', label: 'What it does', icon: '💡' }, { id: 'mcp-steps', label: 'Using it, step by step', icon: '👣' },
      { id: 'mcp-coverage', label: 'What you can manage', icon: '🧭' }, { id: 'mcp-commands', label: 'Search commands', icon: '🔎' },
    ] },
    ...GUIDE_GROUPS.map(g => ({ heading: g.title, items: g.ids.filter(id => shown.has(id)).map(id => { const sec = byId.get(id)!; return { id: `mcp-${id}`, label: short(sec.title), icon: sec.icon, count: sec.commands.length } }) })).filter(b => b.items.length),
    ...(orphans.length ? [{ heading: 'More', items: orphans.map(o => ({ id: `mcp-${o.id}`, label: short(o.title), icon: o.icon, count: o.commands.length })) }] : []),
    { heading: 'Reference', items: [
      { id: 'mcp-not-covered', label: 'Not covered yet', icon: '🚧' }, { id: 'mcp-limits', label: 'Limits to know', icon: '⚠️' },
      { id: 'mcp-permissions', label: 'What each permission means', icon: '🔐' }, { id: 'mcp-manage', label: 'Managing usage', icon: '🛠️' }, { id: 'mcp-trouble', label: 'If something does not work', icon: '🩺' },
    ] },
  ]

  return (
    <div className="lg:grid lg:grid-cols-[230px_minmax(0,1fr)] lg:gap-6 space-y-5 lg:space-y-0">
      <GuideNav blocks={navBlocks} />
      <div className="space-y-5 min-w-0">
      <div id="mcp-what" className="card scroll-mt-20"><div className="card-header"><h3 className="card-title">What it does</h3></div>
        <div className="card-body text-sm text-gray-600 space-y-2">
          <p>The MCP connector lets Claude (and other AI apps that support MCP) work inside Teamzo <b>as you</b>. It can only see and do what your own role allows, and only the features your company has switched on.</p>
          <p>Every request is checked again on our side, so removing a permission, switching a feature off or revoking a connection takes effect straight away.</p>
        </div>
      </div>

      <div id="mcp-steps" className="card scroll-mt-20"><div className="card-header"><h3 className="card-title">Using it, step by step</h3></div>
        <div className="card-body space-y-4">
          <Step n={1} title="Connect once">
            Add the connector in Claude using the URL on the <Link className="text-brand-600 underline" to="/settings/ai-connections">Connect page</Link>, then sign in to Teamzo and approve.
          </Step>
          <Step n={2} title="Ask in plain words">
            Start a chat in Claude and ask for what you need, for example:
            <pre className="mt-1 rounded-lg bg-gray-900 text-gray-100 text-xs p-3 whitespace-pre-wrap">{`Who am I in Teamzo, and what can you do for me here?
Show today's new leads and assign the unassigned ones to Priya.
Create a task "Call Rahul" for tomorrow 11 AM.
Summarise my dashboard for this week.`}</pre>
            Claude picks the right tool itself. The <code>whoami</code> tool tells you your user, role, company and what this connection may use.
          </Step>
          <Step n={3} title="Claude asks for what is missing">
            When you create or change something and a detail is missing (a template, a phone number, an account, a name), Claude asks you for it and offers your own options to pick from. It does not guess. Answer in plain words and it continues.
          </Step>
          <Step n={4} title="Use the features that are switched on">
            Claude can only use the features listed (and ticked) under <Link className="text-brand-600 underline" to="/settings/ai-connections/features">Features &amp; controls</Link>. Ask for something that is switched off and Claude will say it has no access.
          </Step>
          <Step n={5} title="Check what happened">
            Every action is recorded under <Link className="text-brand-600 underline" to="/settings/ai-connections/logs">Activity logs</Link>, with who, when and which feature.
          </Step>
        </div>
      </div>

      <div id="mcp-coverage" className="card scroll-mt-20"><div className="card-header"><h3 className="card-title">What you can ask Claude to manage</h3></div>
        <div className="card-body space-y-1.5 text-sm text-gray-600">
          {COVERED.map(c => <p key={c.area}><b className="text-gray-800">{c.area}:</b> {c.what}.</p>)}
          <p className="pt-1 text-xs text-gray-500">Not everything is covered yet. See <a className="text-brand-600 underline" href="#mcp-not-covered">Not covered yet</a> and <a className="text-brand-600 underline" href="#mcp-limits">Limits to know</a> below.</p>
        </div>
      </div>

      <div id="mcp-commands" className="card scroll-mt-20"><div className="card-header"><h3 className="card-title">Commands by feature</h3></div>
        <div className="card-body space-y-3 text-sm text-gray-600">
          <p>Say these in plain words in Claude. Click a command to copy it, then change the names and numbers to yours. You never type tool names: Claude picks the right one itself.</p>
          <input className="input" type="search" value={q} onChange={e => setQ(e.target.value)} placeholder="Search commands, e.g. invoice, template, assign, delete …" aria-label="Search commands" />
          <div className="space-y-2">
            {GUIDE_GROUPS.map(g => {
              const ids = g.ids.filter(id => shown.has(id))
              if (!ids.length) return null
              return (
                <div key={g.title} className="flex flex-wrap items-center gap-1.5">
                  <span className="mr-1 text-xs font-semibold text-gray-500">{g.icon} {g.title}</span>
                  {ids.map(id => <a key={id} href={`#mcp-${id}`} className="rounded-full border border-gray-200 bg-white px-2.5 py-1 text-xs text-gray-600 hover:bg-gray-50">{byId.get(id)!.icon} {byId.get(id)!.title}</a>)}
                </div>
              )
            })}
            {orphans.length > 0 && <div className="flex flex-wrap items-center gap-1.5"><span className="mr-1 text-xs font-semibold text-gray-500">More</span>{orphans.map(o => <a key={o.id} href={`#mcp-${o.id}`} className="rounded-full border border-gray-200 bg-white px-2.5 py-1 text-xs text-gray-600 hover:bg-gray-50">{o.icon} {o.title}</a>)}</div>}
          </div>
          {query && sections.length === 0 && <p className="text-xs text-gray-500">Nothing matches "{q}". Try a shorter word, or ask Claude "What can I manage in …?".</p>}
        </div>
      </div>

      {[...GUIDE_GROUPS.flatMap(g => g.ids), ...orphans.map(o => o.id)].filter(id => shown.has(id)).map(id => byId.get(id)!).map(sec => (
        <div key={sec.id} id={`mcp-${sec.id}`} className="card scroll-mt-20">
          <div className="card-header"><h3 className="card-title">{sec.icon} {sec.title}</h3></div>
          <div className="card-body space-y-3">
            <p className="text-sm text-gray-600">{sec.intro}</p>
            <p className="text-xs text-gray-400">Needs: {sec.needs}</p>
            {sec.steps && (
              <div className="rounded-lg border border-gray-200 p-3">
                <p className="text-sm font-medium text-gray-800 mb-1">Step by step</p>
                <ol className="list-decimal pl-5 space-y-1 text-sm text-gray-600">{sec.steps.map((st, i) => <li key={i}>{st}</li>)}</ol>
                {sec.columns && <p className="mt-2 text-xs text-gray-500">{sec.columns}</p>}
              </div>
            )}
            <ul className="space-y-2">
              {sec.commands.map((c, i) => (
                <li key={i}>
                  <button type="button" onClick={() => copy(c.say)} title="Click to copy"
                    className="w-full text-left rounded-lg border border-gray-200 bg-gray-50 px-3 py-2 text-sm text-gray-800 hover:border-brand-300 hover:bg-brand-50">
                    <span className="text-gray-400">“</span>{c.say}<span className="text-gray-400">”</span>
                  </button>
                  {c.note && <p className="mt-1 pl-1 text-xs text-gray-500">{c.note}</p>}
                </li>
              ))}
            </ul>
          </div>
        </div>
      ))}

      <div id="mcp-not-covered" className="card scroll-mt-20"><div className="card-header"><h3 className="card-title">Not covered yet</h3></div>
        <div className="card-body space-y-3 text-sm text-gray-600">
          <p>These cannot be done through the AI connector yet. Use the portal for them.</p>
          {NOT_COVERED.map(g => (
            <div key={g.area}>
              <p className="font-medium text-gray-800">{g.area}</p>
              <ul className="list-disc pl-5 space-y-0.5">{g.items.map((it, i) => <li key={i}>{it}</li>)}</ul>
            </div>
          ))}
        </div>
      </div>

      <div id="mcp-limits" className="card scroll-mt-20"><div className="card-header"><h3 className="card-title">Limits to know</h3></div>
        <div className="card-body text-sm text-gray-600">
          <ul className="list-disc pl-5 space-y-1.5">{LIMITS.map((l, i) => <li key={i}>{l}</li>)}</ul>
        </div>
      </div>

      <div id="mcp-permissions" className="card scroll-mt-20"><div className="card-header"><h3 className="card-title">What each permission means</h3></div>
        <div className="card-body space-y-2 text-sm text-gray-600">
          <p className="flex items-center gap-2"><ScopeBadge scope="teamzo.read" /> Look things up. Nothing is changed.</p>
          <p className="flex items-center gap-2"><ScopeBadge scope="teamzo.write" /> Create or change records, such as notes, tasks or lead details.</p>
          <p className="flex items-center gap-2"><ScopeBadge scope="teamzo.send" /> Send messages to customers or staff. Approve this only if you want Claude to send on your behalf.</p>
          <p className="flex items-center gap-2"><ScopeBadge scope="teamzo.delete" /> Delete things such as templates, campaigns or surveys. Off by default: you must tick it when connecting, your company must switch the delete feature on, and your own Teamzo role must allow deleting.</p>
        </div>
      </div>

      <div id="mcp-manage" className="card scroll-mt-20"><div className="card-header"><h3 className="card-title">Managing usage</h3></div>
        <div className="card-body space-y-2 text-sm text-gray-600">
          <ul className="list-disc pl-5 space-y-1">
            <li><b>Stop one app or device:</b> Connect page → My connections → <b>Revoke</b>. That app is signed out immediately.</li>
            {canManage ? (<>
              <li><b>Stop everything at once:</b> Features &amp; controls → turn off <i>Allow AI connectors</i>. Connections stay listed but nothing works.</li>
              <li><b>Limit what AI may do:</b> Features &amp; controls → switch off the features you do not want AI apps to use.</li>
              <li><b>Remove someone else's connection:</b> Connect page → All connections → <b>Revoke</b>.</li>
              <li><b>Audit usage:</b> Activity logs → filter by person or feature. Entries are kept for 180 days.</li>
            </>) : (
              <li>Your company admin controls which features are available and can see all connections and the full activity log.</li>
            )}
          </ul>
        </div>
      </div>

      <div id="mcp-trouble" className="card scroll-mt-20"><div className="card-header"><h3 className="card-title">If something does not work</h3></div>
        <div className="card-body text-sm text-gray-600">
          <ul className="list-disc pl-5 space-y-1">
            <li><b>"Can't connect" or "no authorization server":</b> the server routes for <code>/mcp</code> and <code>/.well-known</code> are not set up. Ask your admin or developer to follow the deploy guide.</li>
            <li><b>Connected but Claude says it has no access:</b> the feature is switched off, or your role does not allow it.</li>
            <li><b>It stopped working suddenly:</b> the company switch was turned off, the connection was revoked, or your plan no longer includes AI connectors.</li>
          </ul>
        </div>
      </div>
      </div>
    </div>
  )
}
