# Teamzo MCP connector for Claude — design

Date: 2026-12-16 · Status: draft, awaiting approval

## 1. Intent

Teamzo users should be able to add Teamzo to **Claude** (claude.ai web, Desktop and mobile as a
custom connector, and Claude Code) and manage their work by chatting: "show today's new leads
and assign the hot ones to Ravi", "reply to the last WhatsApp from +91…", "what did the Diwali
campaign deliver?". Claude acts **as the signed-in user**, sees only that user's company, and
can do only what that user can do in the portal.

Because this follows the open MCP standard, ChatGPT connectors, Cursor and other MCP apps get
the same server for free. Claude is the target we test against.

## 2. Goals / non-goals / anti-goals

**Goals**
- One public MCP endpoint: `https://api.teamzo.io/mcp`.
- The "Add custom connector" flow in claude.ai works end to end: paste URL → Teamzo sign-in and
  consent screen → connected. No token copy-paste.
- About 30 useful tools across Leads, Contacts, WA Chat, CRM, Tasks, Calendar, Campaigns,
  Analytics, HR and Meta Ads.
- The same access rules as the portal: permissions, enabled modules, plan limits, active company.
- An owner can turn it on or off for the company, see who connected, and revoke access.
- Every tool call is logged.
- **Feature control:** an owner/admin chooses which features (tools) Claude may use for the
  whole company, switching each tool, or a whole module, on or off. A switched-off tool disappears
  from Claude's tool list and is refused if called.
- **Activity log:** a list of everything AI apps did. It shows tool calls, plus connection events
  (connected, re-connected, revoked) and changes to the company switch or feature control. Each entry
  has who, which app, what, the result and when.

**Non-goals (v1)**
- Delete tools of any kind.
- Superadmin / platform-level tools.
- Personal API tokens for MCP. OAuth covers Claude Code too; tokens can come later.
- MCP resources and prompts. Tools only.
- Changes to the mobile app.

**Anti-goals (a failure even if it "works")**
- Claude can see another company's data, or do something the user's role cannot.
- Claude sends WhatsApp messages or spends wallet balance without the user having granted
  "send" access at consent.
- Tool calls go around the logic in the existing services (billing, plan limits, assignment
  rules) by writing straight to the tables.

## 3. Constraints found in the code

- Login is a JWT SPA (`php-open-source-saver/jwt-auth`, `JwtMiddleware`). There is **no web session
  guard in use**, so Laravel Passport's session-based authorize screen does not fit.
- `JwtMiddleware` also checks: `is_active`, `sessions_revoked_at`, the company IP allowlist, the idle
  timeout, device revocation, and `canUseChannel('portal'|'mobile')`. MCP auth must apply the
  equivalent checks.
- Access rules live in route middleware: `CheckPermission` (owner/superadmin bypass, DELETE →
  `.delete` mapping), `ModuleGate`, `PlanFeatureMiddleware`, `PlanLimitMiddleware` and
  `PlanMonthlyLimitMiddleware`. Tools are not routes, so this logic has to be callable from a tool.
- A hand-rolled MCP server for Meta Ads already exists: `MetaAds/Http/Controllers/McpController.php`
  and `MetaAds/Mcp/McpToolRegistry.php` (12 tools, at `POST /meta-ads/mcp`).
- `LeadApiToken` shows the pattern to reuse for secrets: hash at rest, prefix shown, plain text shown once.
- claude.ai calls the server from Anthropic's servers, not the user's network. **A company IP
  allowlist would block it.**
- Hosts: API `APP_URL=https://api.teamzo.io`, SPA `FRONTEND_URL=https://teamzo.io`. Laravel 13.

## 4. Approaches

| | Approach | Trade-off |
|---|---|---|
| **A (picked)** | The official **`laravel/mcp`** package inside the existing backend; our own small OAuth server | Protocol, transport and schema are handled by the package. Tools call existing services in the same process. We write OAuth ourselves because Passport needs a session login. |
| B | A separate Node MCP server (official TS SDK) calling the Laravel REST API | Strong SDK, but a second service to deploy, and it duplicates about 1,580 routes. Access checks would happen twice. |
| C | Generalise the hand-rolled Meta Ads JSON-RPC controller | Fastest start, but we own every protocol change. **Fallback if `laravel/mcp` does not install on Laravel 13.** |

Picked A because it keeps one codebase, one deploy and one set of access rules.

## 5. Design

### 5.1 How a user connects (the flow)

```
claude.ai  ──POST /mcp (no token)──▶ 401 + WWW-Authenticate: Bearer resource_metadata=".../.well-known/oauth-protected-resource"
claude.ai  ──GET  /.well-known/oauth-protected-resource──▶ { authorization_servers: ["https://api.teamzo.io"] }
claude.ai  ──GET  /.well-known/oauth-authorization-server──▶ endpoints, PKCE S256, DCR
claude.ai  ──POST /oauth/register──▶ client_id                     (dynamic client registration)
browser    ──GET  /oauth/authorize?...──▶ 302 to https://teamzo.io/connect/authorize?...
SPA        user is logged in (or logs in, then returns) → consent screen:
           "Claude wants to access Teamzo as Ravi (Acme Pvt Ltd)"
           [x] Read your data   [ ] Make changes   [ ] Send messages & spend wallet
SPA        ──POST /api/v1/oauth/approve (jwt.auth)──▶ { redirect: "https://claude.ai/api/mcp/auth_callback?code=…&state=…" }
claude.ai  ──POST /oauth/token (code + code_verifier)──▶ access_token (1 h) + refresh_token (30 d, rotating)
claude.ai  ──POST /mcp  Authorization: Bearer …──▶ tools/list, tools/call
```

### 5.2 OAuth server (in-house, small)

Endpoints, all on the API host:
- `GET /.well-known/oauth-protected-resource` (RFC 9728)
- `GET /.well-known/oauth-authorization-server` (RFC 8414)
- `POST /oauth/register`: dynamic client registration (RFC 7591), public clients, rate limited.
  Redirect URIs must use `https`, except `http://localhost` / `127.0.0.1` (Claude Code).
- `GET /oauth/authorize`: validates the client, redirect_uri, PKCE (`S256` only) and `state`,
  then redirects to the SPA consent page with the same query string.
- `POST /api/v1/oauth/approve` and `/deny`: `jwt.auth`. Issues a single-use code valid for 60 s,
  bound to the user, client, redirect_uri, code_challenge and the chosen scopes.
- `POST /oauth/token`: `authorization_code` (with PKCE check) and `refresh_token` (rotation;
  reusing an old refresh token revokes the whole grant).
- `POST /oauth/revoke`

**Scopes:** `teamzo.read`, `teamzo.write` and `teamzo.send`. Write includes read. Send covers outbound
messages and wallet spend.

**Tokens:** opaque random strings with prefix `tzm_`, stored as SHA-256 hashes, like `LeadApiToken`.

### 5.3 `mcp.auth` middleware (on `/mcp`)

1. Missing or invalid bearer → `401` with the `WWW-Authenticate` header from 5.1.
2. Resolve the token → grant → user, then log that user in for the request (`auth()->setUser`),
   so existing services that read `auth()->user()` work unchanged.
3. Reject when:
   - the user is not active;
   - the grant was issued before `sessions_revoked_at` ("log out everywhere" also kills AI access);
   - the company is inactive;
   - the company has not enabled AI connectors;
   - the plan lacks the `ai_connector` feature;
   - `canUseChannel('ai')` is false (a new channel next to portal and mobile).
4. **The IP allowlist and idle timeout are not applied.** The company enable switch is the control
   instead, and its UI says so when an IP allowlist is set.
5. Update `last_used_at` on the grant. Rate limit per grant (e.g. 120 calls/min).

### 5.4 Server and tools

- `Mcp::web('/mcp', TeamzoServer::class)->middleware('mcp.auth')`. Server name is `teamzo`; the
  instructions describe Teamzo and say that nothing can be deleted.
- `app/Mcp/TeamzoServer.php` lists tools collected from each module (`App\Modules\<X>\Mcp\Tools\*`).
- **Base class `TeamzoTool`.** Each tool declares:
  - `permission` (e.g. `leads.view`)
  - `module` (the module-gate key)
  - `scope` (read / write / send)
  - optionally `planLimit` (e.g. `leads`)

  Before `handle()` runs it checks, in order: scope on the token → module enabled → permission
  (owner/superadmin bypass, same as `CheckPermission`) → plan limit. A failure returns a tool error
  with a plain message Claude can relay. Claude never receives an exception.
- **Shared gate service.** Pull the checks out of `ModuleGate`, `CheckPermission` and the `Plan*`
  middleware into one service (e.g. `App\Support\AccessGate`). Both the middleware and the tools
  call it, so the rules cannot drift apart. The middleware behaviour must stay identical.
- **Tools call existing services, never controllers or raw tables.** Where a module has its logic
  only in a controller, move that piece into a service first.
- **Annotations:** `readOnlyHint` on reads; `destructiveHint: false` everywhere;
  `openWorldHint: true` on send tools.
- **Output:** small JSON with IDs, names, dates and status, plus a `url` deep link into the portal
  where one exists. Lists return 20 items by default, 50 at most, with a cursor.

**v1 tool list (about 30)**

| Module | Tools | Scope |
|---|---|---|
| Account | `whoami` (user, role, company, enabled modules) | read |
| Leads | `search_leads`, `get_lead`, `create_lead`, `update_lead_stage`, `assign_lead`, `add_lead_note` | read / write |
| Contacts | `search_contacts`, `get_contact`, `create_contact` | read / write |
| WA Chat | `list_conversations`, `get_conversation_messages`, `send_whatsapp_message` | read / send |
| CRM | `list_deals`, `move_deal_stage` | read / write |
| Tasks | `list_tasks`, `create_task`, `complete_task` | read / write |
| Calendar | `list_events`, `create_event` | read / write |
| Campaigns | `list_campaigns`, `get_campaign_stats` | read |
| Analytics | `get_dashboard_summary` (date range) | read |
| HR | `get_attendance_today`, `list_leave_requests` | read |
| Meta Ads | the existing 12 tools, moved over; `create_*` need write | read / write |

### 5.5 Data (one migration)

- `mcp_oauth_clients`: client_id, name, redirect_uris (json), created_ip, timestamps
- `mcp_oauth_codes`: code_hash, client_id, user_id, company_id, redirect_uri, code_challenge, scopes, expires_at, used_at
- `mcp_oauth_grants`: one row per user+client connection. Columns: user_id, company_id, client_id,
  client_name, scopes, access_hash, access_expires_at, refresh_hash, refresh_expires_at,
  last_used_at, revoked_at, timestamps
- `mcp_tool_calls` (the activity log): kind (`tool_call` | `connected` | `revoked` | `settings_changed`),
  grant_id (nullable), user_id, company_id, client_name, module (nullable), tool (nullable),
  arguments (json, secrets redacted), result_summary (short text), ok, error, duration_ms, created_at
- `mcp_tool_settings`: company_id, tool, enabled (bool), updated_by, timestamps. A missing row means
  the tool is enabled.
- `companies.ai_connectors_enabled` (bool, default false)
- The `ai` channel added wherever `canUseChannel` reads its staff switches
- The plan feature key `ai_connector` added to the plan features catalogue

### 5.6 Frontend (React, `frontend/src`)

- **`/connect/authorize`** (new route). If the user is not logged in, go to login and come back.
  Shows the app name and redirect host, the user and company, and the three scope checkboxes
  (send off by default). Allow or Deny posts to approve/deny and then follows `redirect`.
- **Settings → AI Connections** (new page):
  - Owner/admin: an "Allow AI connectors" switch, with a warning when an IP allowlist is set.
  - Everyone: "How to connect", with the MCP URL and copy button, steps for claude.ai (Settings →
    Connectors → Add custom connector) and the Claude Code command
    `claude mcp add --transport http teamzo https://api.teamzo.io/mcp`.
  - "My connections" (app, scopes, connected and last used, revoke).
  - Admin: "All connections" with revoke.
  - Admin: **"Features Claude can use"**. Tools are grouped by module, with a switch on each module and on
    each tool. Each tool shows its description and a Read / Change / Send badge. Modules not in the
    plan are shown greyed out.
  - Admin: **"Activity log"**. A paginated table (time, user, app, module, action/tool, result,
    duration), filterable by user, app, module, tool, kind, result (ok/failed) and dates. A row
    opens its arguments, with secrets shown as ***. CSV export of the filtered rows.
  - Staff (non-admin): "My activity", the same table limited to their own rows.
- **Staff → Access:** an "AI apps" channel switch next to Portal and Mobile.
- **Superadmin plans:** an `ai_connector` feature toggle.

### 5.7 Old Meta Ads endpoint

Move its tools into `App\Modules\MetaAds\Mcp\Tools\*` on the new server. Keep `POST /meta-ads/mcp`
working, running on the same tool classes, and mark it deprecated in a code comment. Remove it later.

### 5.8 Testing

- Feature tests for:
  - OAuth: DCR, PKCE mismatch, code reuse, refresh rotation and reuse detection, revoke,
    `sessions_revoked_at`.
  - `mcp.auth` rejections.
  - `TeamzoTool` gates: scope, module, permission and plan limit, one test each.
  - Company isolation: a token for company A cannot read company B's lead by ID.
- Manual: MCP Inspector and Claude Code against localhost. claude.ai needs a public HTTPS URL
  (staging or a tunnel). One end-to-end run: add the connector, list leads, create a task, check
  that a send is refused without the send scope.

## 6. Decided vs. left to the builder

**Decided:**
- `laravel/mcp`, with fallback C.
- In-house OAuth with SPA consent.
- Three scopes, no deletes.
- The company switch is off by default, and the IP allowlist is not applied to MCP.
- A new `ai` staff channel.
- The plan feature gate.
- The v1 tool list above.

**Builder's call:**
- Exact service names and where each module's service lives.
- Pagination cursor format.
- Rate limit numbers.
- Redaction rules for logged arguments.
- Which few tools need logic moved out of a controller first.

**Risks:**
- `laravel/mcp` support for Laravel 13 is unverified; check it on install.
- claude.ai's callback URL and DCR behaviour should be confirmed against current Anthropic docs
  during the build.
