import { Link } from 'react-router-dom'
import toast from 'react-hot-toast'
import { ScopeBadge } from './shared'
import { GUIDE_SECTIONS } from './guideContent'

async function copy(text: string) {
  try { await navigator.clipboard.writeText(text); toast.success('Copied. Paste it into Claude.') } catch { toast.error('Could not copy. Select the text and copy it by hand.') }
}

const Step = ({ n, title, children }: { n: number; title: string; children: React.ReactNode }) => (
  <div className="flex gap-3">
    <span className="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-brand-100 text-xs font-semibold text-brand-700">{n}</span>
    <div className="text-sm text-gray-600"><p className="font-medium text-gray-800">{title}</p>{children}</div>
  </div>
)

/** "How to use" page: what the connector is, how to talk to it, what each permission means, and how a company admin manages it. */
export default function UsageGuide({ canManage }: { canManage: boolean }) {
  return (
    <div className="space-y-5">
      <div className="card"><div className="card-header"><h3 className="card-title">What it does</h3></div>
        <div className="card-body text-sm text-gray-600 space-y-2">
          <p>The MCP connector lets Claude (and other AI apps that support MCP) work inside Teamzo <b>as you</b>. It can only see and do what your own role allows, and only the features your company has switched on.</p>
          <p>Every request is checked again on our side, so removing a permission, switching a feature off or revoking a connection takes effect straight away.</p>
        </div>
      </div>

      <div className="card"><div className="card-header"><h3 className="card-title">Using it, step by step</h3></div>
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
          <Step n={3} title="Use the features that are switched on">
            Claude can only use the features listed (and ticked) under <Link className="text-brand-600 underline" to="/settings/ai-connections/features">Features &amp; controls</Link>. Ask for something that is switched off and Claude will say it has no access.
          </Step>
          <Step n={4} title="Check what happened">
            Every action is recorded under <Link className="text-brand-600 underline" to="/settings/ai-connections/logs">Activity logs</Link>, with who, when and which feature.
          </Step>
        </div>
      </div>

      <div className="card"><div className="card-header"><h3 className="card-title">Commands by feature</h3></div>
        <div className="card-body space-y-3 text-sm text-gray-600">
          <p>Say these in plain words in Claude. Click a command to copy it, then change the names and numbers to yours. You never type tool names: Claude picks the right one itself.</p>
          <div className="flex flex-wrap gap-1.5">
            {GUIDE_SECTIONS.map(sec => (
              <a key={sec.id} href={`#mcp-${sec.id}`} className="rounded-full border border-gray-200 bg-white px-2.5 py-1 text-xs text-gray-600 hover:bg-gray-50">{sec.icon} {sec.title}</a>
            ))}
          </div>
        </div>
      </div>

      {GUIDE_SECTIONS.map(sec => (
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

      <div className="card"><div className="card-header"><h3 className="card-title">What each permission means</h3></div>
        <div className="card-body space-y-2 text-sm text-gray-600">
          <p className="flex items-center gap-2"><ScopeBadge scope="teamzo.read" /> Look things up. Nothing is changed.</p>
          <p className="flex items-center gap-2"><ScopeBadge scope="teamzo.write" /> Create or change records, such as notes, tasks or lead details.</p>
          <p className="flex items-center gap-2"><ScopeBadge scope="teamzo.send" /> Send messages to customers or staff. Approve this only if you want Claude to send on your behalf.</p>
        </div>
      </div>

      <div className="card"><div className="card-header"><h3 className="card-title">Managing usage</h3></div>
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

      <div className="card"><div className="card-header"><h3 className="card-title">If something does not work</h3></div>
        <div className="card-body text-sm text-gray-600">
          <ul className="list-disc pl-5 space-y-1">
            <li><b>"Can't connect" or "no authorization server":</b> the server routes for <code>/mcp</code> and <code>/.well-known</code> are not set up. Ask your admin or developer to follow the deploy guide.</li>
            <li><b>Connected but Claude says it has no access:</b> the feature is switched off, or your role does not allow it.</li>
            <li><b>It stopped working suddenly:</b> the company switch was turned off, the connection was revoked, or your plan no longer includes AI connectors.</li>
          </ul>
        </div>
      </div>
    </div>
  )
}
