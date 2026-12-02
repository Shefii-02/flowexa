// The Lead API documentation: setup, authentication, every call with a curl example, the answers it gives, and the errors.
import { useState } from 'react'
import toast from 'react-hot-toast'

function Code({ children, lang = 'bash' }: { children: string; lang?: string }) {
  return (
    <div className="relative">
      <pre className="overflow-x-auto rounded-lg bg-gray-900 p-3 text-xs leading-relaxed text-green-200" data-lang={lang}>{children}</pre>
      <button className="absolute right-2 top-2 rounded bg-white/10 px-2 py-0.5 text-[10px] text-white hover:bg-white/20" onClick={() => navigator.clipboard?.writeText(children).then(() => toast.success('Copied.'))}>Copy</button>
    </div>
  )
}

const Method = ({ m }: { m: string }) => <span className={`mr-2 rounded px-2 py-0.5 text-[11px] font-bold ${m === 'GET' ? 'bg-blue-100 text-blue-700' : m === 'POST' ? 'bg-green-100 text-green-700' : 'bg-amber-100 text-amber-700'}`}>{m}</span>

function Endpoint({ m, path, scope, title, children }: { m: string; path: string; scope: string; title: string; children: React.ReactNode }) {
  return (
    <section className="card p-5 space-y-3" id={`${m}-${path}`}>
      <div className="flex flex-wrap items-center gap-2"><h3 className="font-semibold text-gray-900">{title}</h3><span className="ml-auto text-[11px] text-gray-400">needs <code>{scope}</code></span></div>
      <p className="text-sm"><Method m={m} /><code className="text-gray-800">{path}</code></p>
      {children}
    </section>
  )
}

export default function LeadApiDocs({ baseUrl }: { baseUrl: string }) {
  const [tab, setTab] = useState<'curl' | 'js' | 'php'>('curl')
  const H = `-H "Authorization: Bearer YOUR_TOKEN" -H "Accept: application/json"`
  const createCurl = `curl -X POST "${baseUrl}" \\\n  ${H} \\\n  -H "Content-Type: application/json" \\\n  -d '{\n    "name": "Anita Menon",\n    "phone": "9895012345",\n    "email": "anita@example.com",\n    "category": "UGC NET",\n    "priority": "high",\n    "notes": "Asked about the weekend batch",\n    "reference": "FORM-2041"\n  }'`
  const createJs = `const res = await fetch("${baseUrl}", {\n  method: "POST",\n  headers: {\n    "Authorization": "Bearer YOUR_TOKEN",\n    "Content-Type": "application/json",\n    "Accept": "application/json",\n  },\n  body: JSON.stringify({ name: "Anita Menon", phone: "9895012345", category: "UGC NET" }),\n});\nconst { data, duplicate } = await res.json();`
  const createPhp = `$ch = curl_init("${baseUrl}");\ncurl_setopt_array($ch, [\n  CURLOPT_POST => true,\n  CURLOPT_RETURNTRANSFER => true,\n  CURLOPT_HTTPHEADER => ["Authorization: Bearer YOUR_TOKEN", "Content-Type: application/json", "Accept: application/json"],\n  CURLOPT_POSTFIELDS => json_encode(["name" => "Anita Menon", "phone" => "9895012345", "category" => "UGC NET"]),\n]);\n$body = json_decode(curl_exec($ch), true);`

  return (
    <div className="space-y-5" data-testid="lead-api-docs">
      <section className="card p-5 space-y-3">
        <h2 className="text-base font-semibold text-gray-900">1 · Set up access</h2>
        <ol className="list-decimal space-y-1 pl-5 text-sm text-gray-700">
          <li>Open <b>Leads → API Integration → Access tokens</b> and press <b>+ New access token</b>.</li>
          <li>Name it after the system that will use it, choose <b>Read</b> and/or <b>Create &amp; update</b>, and set the defaults (source, category, priority, who gets the lead).</li>
          <li>Copy the token that appears — it is shown <b>only once</b>. We keep just a scrambled copy; if it is lost, press <b>New token</b> to replace it.</li>
          <li>Give it to the other system and send it on every call as a bearer token.</li>
        </ol>
        <Code>{`Base URL:      ${baseUrl}\nAuthorization: Bearer tzl_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx\nContent-Type:  application/json\nAccept:        application/json`}</Code>
        <ul className="list-disc space-y-0.5 pl-5 text-xs text-gray-500">
          <li>Always use <b>HTTPS</b>. Never put the token in a web page or app that visitors can read — call from your server, or from a tool like Zapier or Make.</li>
          <li>Limit: <b>120 calls per minute</b> per token (HTTP 429 when exceeded). Every call is listed under <b>Recent calls</b>.</li>
          <li>Tokens can be disabled, set to expire, or revoked at any time. The calls act as the person who created the token.</li>
        </ul>
      </section>

      <section className="card p-5 space-y-3">
        <h2 className="text-base font-semibold text-gray-900">2 · Calls at a glance</h2>
        <div className="overflow-x-auto"><table className="table text-sm">
          <thead><tr><th>Call</th><th>Path</th><th>Needs</th><th>What it does</th></tr></thead>
          <tbody>
            {([['GET', '/meta', 'read', 'The stages, priorities, categories and sources you can use'], ['GET', '/', 'read', 'List leads (filters + paging)'], ['GET', '/{id}', 'read', 'One lead'],
              ['POST', '/', 'write', 'Create a lead (an open lead for the same phone is returned instead of a duplicate)'], ['PATCH', '/{id}', 'write', 'Change stage, priority, category, notes or owner'], ['POST', '/{id}/notes', 'write', 'Add a note to a lead']] as const).map(([m, p, s, d]) => (
              <tr key={m + p}><td><Method m={m} /></td><td><code>{p}</code></td><td className="text-xs">leads:{s}</td><td className="text-gray-600">{d}</td></tr>
            ))}
          </tbody></table></div>
      </section>

      <Endpoint m="POST" path="/public/leads" scope="leads:write" title="Create a lead">
        <p className="text-sm text-gray-600">Only <code>phone</code> is required. A 10-digit number gets the token’s country code. If that phone already has an open lead, nothing new is made: you get <code>200</code> with <code>"duplicate": true</code> and the existing lead — safe to retry.</p>
        <div className="overflow-x-auto"><table className="table text-xs"><thead><tr><th>Field</th><th>Type</th><th>Notes</th></tr></thead><tbody>
          {[['phone *', 'string', 'Digits, with or without + / spaces. Country code included (e.g. 919895012345)'], ['name', 'string', ''], ['email', 'string', ''], ['source', 'string', 'Defaults to the token’s source'], ['origin', 'string', 'Shown as the lead origin, e.g. “Landing page A”. Defaults to the token name'],
            ['category', 'string', 'Must already exist (see /meta)'], ['priority', 'string', 'A priority key from /meta'], ['notes', 'string', 'Up to 1000 characters'], ['assigned_to', 'integer', 'User id. Leave out to use your assignment rules'], ['reference', 'string', 'Your own id, added to the notes as “Ref: …”']].map(([f, t, n]) => (
            <tr key={f}><td><code>{f}</code></td><td>{t}</td><td className="text-gray-600">{n}</td></tr>))}
        </tbody></table></div>
        <div className="flex gap-2 text-xs">{(['curl', 'js', 'php'] as const).map((k) => <button key={k} onClick={() => setTab(k)} className={`rounded-full border px-3 py-1 ${tab === k ? 'border-brand-500 bg-brand-50 text-brand-700' : 'border-gray-200 text-gray-500'}`}>{k === 'js' ? 'JavaScript' : k === 'php' ? 'PHP' : 'curl'}</button>)}</div>
        <Code>{tab === 'curl' ? createCurl : tab === 'js' ? createJs : createPhp}</Code>
        <p className="text-xs font-medium text-gray-500">Response — 201 Created</p>
        <Code lang="json">{`{\n  "message": "Lead created.",\n  "duplicate": false,\n  "data": {\n    "id": 4821, "name": "Anita Menon", "phone": "919895012345", "email": "anita@example.com",\n    "stage": "new", "priority": "high", "category": "UGC NET", "categories": ["UGC NET"],\n    "source": "api", "origin": "Website enquiry form", "notes": "Asked about the weekend batch\\nRef: FORM-2041",\n    "assigned_to": { "id": 12, "name": "Sona" }, "sale_value": null,\n    "created_at": "2026-12-05T10:42:11+05:30", "enrolled_at": null, "lost_at": null\n  }\n}`}</Code>
        <p className="text-xs text-gray-500">If the company has switched this lead source off, you get <code>202</code> with <code>"held": true</code> — the contact waits for review under Leads → Review &amp; held leads.</p>
      </Endpoint>

      <Endpoint m="GET" path="/public/leads" scope="leads:read" title="List leads">
        <p className="text-sm text-gray-600">Newest first, 20 per page (up to 100). Filters go in the query string.</p>
        <div className="overflow-x-auto"><table className="table text-xs"><thead><tr><th>Parameter</th><th>Meaning</th></tr></thead><tbody>
          {[['stage', 'a stage key (from /meta)'], ['priority', 'a priority key'], ['category', 'category name'], ['source', 'source key'], ['assigned_to', 'user id'], ['unassigned=1', 'only leads nobody owns'], ['open=1', 'only leads not enrolled / lost'],
            ['search', 'name or phone'], ['created_from, created_to', 'YYYY-MM-DD'], ['closed_from, closed_to', 'when it was enrolled / lost'], ['per_page, page', 'paging']].map(([a, b]) => <tr key={a}><td><code>{a}</code></td><td className="text-gray-600">{b}</td></tr>)}
        </tbody></table></div>
        <Code>{`curl "${baseUrl}?stage=new&created_from=2026-12-01&per_page=50" \\\n  ${H}`}</Code>
        <Code lang="json">{`{\n  "data": [ { "id": 4821, "name": "Anita Menon", "stage": "new", "...": "..." } ],\n  "meta": { "page": 1, "per_page": 50, "total": 132, "last_page": 3 }\n}`}</Code>
      </Endpoint>

      <Endpoint m="GET" path="/public/leads/{id}" scope="leads:read" title="Get one lead">
        <Code>{`curl "${baseUrl}/4821" \\\n  ${H}`}</Code>
        <p className="text-xs text-gray-500">Returns <code>{`{ "data": { …lead… } }`}</code>, or <code>404</code> if the lead is not in your company.</p>
      </Endpoint>

      <Endpoint m="PATCH" path="/public/leads/{id}" scope="leads:write" title="Update a lead">
        <p className="text-sm text-gray-600">Send only what changes: <code>stage</code>, <code>priority</code>, <code>category</code>, <code>notes</code>, <code>sale_value</code>, <code>assigned_to</code>. Closing a lead (enrolled / lost) or reopening one needs a <code>reason</code>.</p>
        <Code>{`curl -X PATCH "${baseUrl}/4821" \\\n  ${H} -H "Content-Type: application/json" \\\n  -d '{ "stage": "lost", "reason": "Chose another institute" }'`}</Code>
      </Endpoint>

      <Endpoint m="POST" path="/public/leads/{id}/notes" scope="leads:write" title="Add a note">
        <Code>{`curl -X POST "${baseUrl}/4821/notes" \\\n  ${H} -H "Content-Type: application/json" \\\n  -d '{ "content": "Paid the registration fee on the website" }'`}</Code>
      </Endpoint>

      <Endpoint m="GET" path="/public/leads/meta" scope="leads:read" title="Stages, priorities, categories, sources">
        <p className="text-sm text-gray-600">Call this once to learn the exact values your company accepts — stages and priorities are the ones set under Lead Stages / Lead Priorities.</p>
        <Code>{`curl "${baseUrl}/meta" \\\n  ${H}`}</Code>
      </Endpoint>

      <section className="card p-5 space-y-3">
        <h2 className="text-base font-semibold text-gray-900">Errors</h2>
        <div className="overflow-x-auto"><table className="table text-xs"><thead><tr><th>Status</th><th>When</th></tr></thead><tbody>
          {[['401', 'No token, a wrong token, or the token is disabled / expired'], ['403', 'The token lacks the permission the call needs (read / write)'], ['404', 'That lead does not exist in your company'], ['422', 'A field is invalid — the body lists them under "errors"'], ['429', 'More than 120 calls in a minute — wait for Retry-After seconds']].map(([s, w]) => <tr key={s}><td><code>{s}</code></td><td className="text-gray-600">{w}</td></tr>)}
        </tbody></table></div>
        <Code lang="json">{`{ "message": "Validation failed", "errors": { "category": ["Unknown category “Foo”. Use GET /public/leads/meta for the list."] } }`}</Code>
      </section>

      <section className="card p-5 space-y-2">
        <h2 className="text-base font-semibold text-gray-900">Where do the leads go?</h2>
        <p className="text-sm text-gray-600">A lead sent through the API shows in <b>Leads</b> (source = the token’s source, origin = its name). It follows your <b>Assignment Rules</b> unless the call or token names an owner, and appears in the dashboard, reports and exports like any other lead. Use <b>Leads → Lead Sources</b> to switch the source off if you ever need to pause intake.</p>
      </section>
    </div>
  )
}
