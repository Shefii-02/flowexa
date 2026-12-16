# Teamzo MCP Connector Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Let a Teamzo user add `https://api.teamzo.io/mcp` to Claude as a custom connector, sign in and consent through Teamzo, and then manage leads, chats, CRM, tasks and more by chat, with the same access rules as the portal.

**Architecture:**
- The `laravel/mcp` package serves one MCP server (`TeamzoServer`) at `/mcp`. Its tools are thin classes on a `TeamzoTool` base, which checks scope, module, permission and plan through a shared `AccessGate` before calling the existing module services.
- A small in-house OAuth 2.1 server (PKCE, dynamic client registration, rotating refresh tokens) hands out opaque `tzm_` tokens.
- Consent happens in the React SPA, which is already logged in with JWT.

**Tech Stack:** Laravel 13, PHP 8.3, `laravel/mcp`, PHPUnit 12 (sqlite `:memory:`, tests create their own tables in `setUp` — see `tests/Feature/PlanLimitsTest.php`), React + TypeScript + react-router (`frontend/src`).

**Spec:** `docs/superpowers/specs/2026-12-16-teamzo-mcp-connector-design.md`

## Global Constraints

- MCP URL: `${APP_URL}/mcp` (prod `https://api.teamzo.io/mcp`). SPA consent page: `${FRONTEND_URL}/connect/authorize`.
- Scopes: exactly `teamzo.read`, `teamzo.write` and `teamzo.send`. Write implies read. Send means outbound messages or wallet spend and is unchecked by default on consent.
- Tokens: opaque, prefix `tzm_`, stored only as SHA-256 hashes. Access token 3600 s, refresh 30 days, rotating. Reusing a rotated refresh token revokes the whole grant. Auth code is single-use with a 60 s life.
- PKCE: `S256` only. Redirect URIs must be `https://…`, or `http://localhost` / `http://127.0.0.1` on any port.
- No delete tools. No superadmin tools. No resources or prompts.
- `companies.ai_connectors_enabled` defaults to `false`. The IP allowlist and idle timeout are **not** applied on `/mcp`.
- New staff channel `ai`: `users.ai_access`, default `true`. Owner and superadmin always pass.
- Plan gating is a new module key **`ai_connector`** in `App\Support\Modules::REGISTRY`, group `common`. *Plan-writer's call:* the spec said "plan feature `ai_connector`"; a module key reuses `Entitlements` (plans and add-ons) and the existing superadmin plan editor, so no plan column is needed.
- Tools call module services (e.g. `LeadService`), never controllers or raw `DB::table` writes.
- Lists return 20 items by default, 50 at most, with an opaque `cursor` (base64 of the page number).
- Feature control: `mcp_tool_settings(company_id, tool, enabled)`. A missing row means enabled. A disabled tool is hidden from `tools/list` and refused on `tools/call` with "This feature is switched off for your company."
- Activity log kinds are exactly `tool_call`, `connected`, `revoked` and `settings_changed`.
- Every tool call is written to `mcp_tool_calls`. Argument keys matching `/token|secret|password|key/i` are stored as `"***"`.

## Review Focus

1. **Cross-company ID guessing:** a company-A token calling `get_lead` with a company-B lead id must get "not found", never the lead. Test in Task 6.
2. **Narrow staff ("own leads only"):** a staff user without `leads.view_all` gets only their own leads from `search_leads`, the same as the portal. Test in Task 6.
3. **Access removed after connecting:** a role permission removed, the company switch turned off, `ai_access` turned off, or "log out everywhere" must each refuse the *next* call. Nothing is cached on the token. Tests in Tasks 4 and 5.
4. **Stolen refresh token replay:** using an already-rotated refresh token revokes the grant, and the current access token stops working. Test in Task 3.
5. **Redirect swap:** a token request whose `redirect_uri` differs from the authorize step is refused with `invalid_grant`. Test in Task 3.

---

### Task 1: Package, data model, module key, `ai` channel

**Files:**
- Modify: `backend/composer.json` (add `laravel/mcp`)
- Create: `backend/database/migrations/2027_01_03_000001_create_mcp_connector_tables.php`
- Create: `backend/app/Models/McpOAuthClient.php`, `McpOAuthCode.php`, `McpOAuthGrant.php`, `McpToolCall.php`
- Modify: `backend/app/Support/Modules.php` (REGISTRY entry `ai_connector`)
- Modify: `backend/app/Models/User.php:133` (`canUseChannel`)
- Modify: `backend/app/Models/Company.php` (fillable/cast `ai_connectors_enabled`)
- Test: `backend/tests/Feature/Mcp/AiChannelTest.php`

**Interfaces:**
- Produces:
  - tables `mcp_oauth_clients`, `mcp_oauth_codes`, `mcp_oauth_grants`, `mcp_tool_calls`, `mcp_tool_settings`, with columns exactly as in spec §5.5;
  - `McpToolSetting::isEnabled(int $companyId, string $tool): bool` (missing row ⇒ true; memoised per request);
  - `McpActivity::record(string $kind, array $attrs): void` (static helper on the `McpToolCall` model, or a small class in `app/Mcp/McpActivity.php`) that writes one log row with redaction applied;
  - `companies.ai_connectors_enabled bool default false`, `users.ai_access bool default true`;
  - `User::canUseChannel('ai'): bool`;
  - `McpOAuthGrant::scopes` cast to array;
  - `McpOAuthGrant::hasScope(string $scope): bool` (write ⇒ read);
  - `McpOAuthGrant::isActive(): bool` (not revoked).

- [ ] **Step 1: Check that the package installs.** Run `cd backend && composer require laravel/mcp`. Expected: installs on Laravel 13. **If Composer refuses the framework version, stop and report.** The fallback (spec approach C) is a plan change: Task 5 would grow `MetaAds/Http/Controllers/McpController.php` into the server instead.
- [ ] **Step 2: Write the failing test** `AiChannelTest`:
  - `test_staff_with_ai_access_off_cannot_use_ai_channel`: user with role staff and `ai_access=false` → `canUseChannel('ai')` is false.
  - `test_owner_always_can`: owner with `ai_access=false` → true.
  - `test_portal_and_mobile_unchanged`: `portal_access=false` → `canUseChannel('portal')` false, `canUseChannel('ai')` true.
- [ ] **Step 3: Run** `php artisan test tests/Feature/Mcp/AiChannelTest.php`. Expected: FAIL (`ai_access` unknown, or `ai` falls through to `portal_access`).
- [ ] **Step 4: Implement.**
  - Migration with all five tables plus the two columns (`mcp_tool_settings` unique on `(company_id, tool)`). Index `mcp_oauth_grants.access_hash` and `refresh_hash` (unique), and `mcp_tool_calls (company_id, created_at)`.
  - The four models.
  - `canUseChannel` as a `match` over `mobile` / `ai` / default portal.
  - REGISTRY entry: `'ai_connector' => ['AI connectors (Claude)', '🧠', 'common', 'Connect Claude and other AI apps through MCP', ['mcp-connections']]`.
- [ ] **Step 5: Run the test.** Expected: PASS. Then run `php artisan test` to check that nothing else broke.
- [ ] **Step 6: Commit** with `feat(mcp): connector tables, ai channel, ai_connector module`.

### Task 2: OAuth discovery and dynamic client registration

**Files:**
- Create: `backend/app/Mcp/OAuth/OAuthMetadataController.php`, `ClientRegistrationController.php`
- Create: `backend/routes/mcp.php` (loaded from `bootstrap/app.php` with **no** `api` prefix, so the paths sit at the host root)
- Modify: `backend/bootstrap/app.php`
- Test: `backend/tests/Feature/Mcp/OAuthDiscoveryTest.php`

**Interfaces:**
- Produces routes:
  - `GET /.well-known/oauth-protected-resource` → `{resource: APP_URL/mcp, authorization_servers: [APP_URL], scopes_supported: [3 scopes]}`;
  - `GET /.well-known/oauth-authorization-server` → `{issuer, authorization_endpoint: APP_URL/oauth/authorize, token_endpoint: APP_URL/oauth/token, registration_endpoint, revocation_endpoint, response_types_supported:["code"], grant_types_supported:["authorization_code","refresh_token"], code_challenge_methods_supported:["S256"], token_endpoint_auth_methods_supported:["none"], scopes_supported}`;
  - `POST /oauth/register` → 201 `{client_id, client_name, redirect_uris, token_endpoint_auth_method:"none"}`.

- [ ] **Step 1: Write the failing tests.**
  - `test_protected_resource_metadata` and `test_authorization_server_metadata`: assert the exact JSON fields above.
  - `test_register_accepts_https_and_localhost`, using redirect URIs `https://claude.ai/api/mcp/auth_callback` and `http://localhost:33418/callback` → 201, `client_id` is a 32-character string.
  - `test_register_rejects_http_non_localhost` (`http://evil.com/cb`) → 400 `{error:"invalid_redirect_uri"}`.
  - `test_register_is_rate_limited`: the 11th call in a minute from one IP → 429.
- [ ] **Step 2: Run.** Expected: FAIL with 404.
- [ ] **Step 3: Implement** both controllers and `routes/mcp.php`. Use the throttle `10,1` on register. `client_name` defaults to `"AI app"`. Store `created_ip`.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** with `feat(mcp): oauth discovery + client registration`.

### Task 3: Authorize, consent API, token, refresh, revoke

**Files:**
- Create: `backend/app/Mcp/OAuth/McpOAuthService.php`
- Create: `backend/app/Mcp/OAuth/AuthorizeController.php` (`GET /oauth/authorize`), `TokenController.php` (`POST /oauth/token`, `POST /oauth/revoke`), `ConsentController.php` (`POST /api/v1/oauth/approve`, `POST /api/v1/oauth/deny`, `GET /api/v1/oauth/client` under `jwt.auth`)
- Modify: `backend/routes/mcp.php`, `backend/routes/api.php` (the three consent routes inside the `jwt.auth` group, outside `module.gate`)
- Test: `backend/tests/Feature/Mcp/OAuthFlowTest.php`

**Interfaces:**
- Consumes: Task 1 models.
- Produces `McpOAuthService` with these methods:
  - `validateAuthorizeRequest(array $q): McpOAuthClient`. Requires `response_type=code`, `client_id`, a `redirect_uri` from the registered list, `code_challenge`, `code_challenge_method=S256` and `state`, and accepts an optional `scope`. Throws `OAuthException($error, $description)`.
  - `issueCode(User $u, McpOAuthClient $c, string $redirectUri, string $challenge, array $scopes): string` (plain code; stores the hash).
  - `exchangeCode(string $code, string $clientId, string $redirectUri, string $verifier): array`. Returns `{access_token, token_type:"Bearer", expires_in:3600, refresh_token, scope}`.
  - `refresh(string $refreshToken, string $clientId): array` (same shape).
  - `revoke(string $token): void`.
  - `resolveAccessToken(string $bearer): ?McpOAuthGrant` (active, not expired).
- `OAuthException` → JSON `{error, error_description}`, status 400.
- Re-connecting the same user and client replaces the existing grant row (one row per user+client).
- `GET /oauth/authorize` → 302 to `FRONTEND_URL/connect/authorize?<same query>` after validation. On an invalid client or redirect, show a plain 400 page (never redirect to an unvalidated URI).
- `POST /api/v1/oauth/approve` body `{client_id, redirect_uri, code_challenge, code_challenge_method, state, scopes: string[]}` → `{redirect: "<redirect_uri>?code=…&state=…"}`. Deny → `{redirect: "<redirect_uri>?error=access_denied&state=…"}`. Approve refuses with 403 `{error_code:"ai_connectors_disabled"}` when the company switch is off, and 403 `{error_code:"ai_access_disabled"}` when `canUseChannel('ai')` is false.
- `GET /api/v1/oauth/client?client_id=` → `{client_name, redirect_host}` for the consent screen.

- [ ] **Step 1: Write the failing tests.** Use a helper that builds a verifier and challenge pair.
  - `test_full_code_flow_issues_tokens`: register → approve as a JWT user with `scopes:["teamzo.read","teamzo.write"]` → exchange → 200 with a `tzm_` access token, `expires_in` 3600, and `scope` `"teamzo.read teamzo.write"`.
  - `test_wrong_verifier_is_invalid_grant`.
  - `test_code_is_single_use`: second exchange → `invalid_grant`.
  - `test_code_expires_after_60s`: `travel(61)->seconds()` → `invalid_grant`.
  - `test_redirect_uri_mismatch_is_invalid_grant` (Review Focus 5).
  - `test_refresh_rotates`: the new refresh token differs and the old access token no longer resolves.
  - `test_reused_refresh_token_revokes_grant` (Review Focus 4): after rotation, the old refresh token → `invalid_grant`, `grant.revoked_at` is set, and the newest access token no longer resolves.
  - `test_approve_refused_when_company_switch_off`.
  - `test_approve_refused_when_ai_access_off`.
  - `test_authorize_redirects_to_spa_with_query`.
  - `test_authorize_with_unregistered_redirect_does_not_redirect` → 400.
- [ ] **Step 2: Run** `php artisan test tests/Feature/Mcp/OAuthFlowTest.php`. Expected: FAIL.
- [ ] **Step 3: Implement** `McpOAuthService` and the three controllers. On approve, write a `connected` activity row. On `/oauth/revoke`, write a `revoked` row.
  - PKCE check: `rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=') === $challenge`, compared with `hash_equals`.
  - Tokens: `'tzm_' . Str::random(48)`.
  - Rotation: keep the previous refresh hash in `meta.prev_refresh_hash`, so reuse can be detected.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** with `feat(mcp): oauth code flow with pkce and rotating refresh`.

### Task 4: `AccessGate` and the `TeamzoTool` base

**Files:**
- Create: `backend/app/Support/AccessGate.php`
- Create: `backend/app/Mcp/TeamzoTool.php`
- Modify: `backend/app/Modules/Auth/Http/Middleware/CheckPermission.php`, `backend/app/Http/Middleware/ModuleGate.php`, `backend/app/Http/Middleware/PlanLimitMiddleware.php`, so they call `AccessGate` (behaviour unchanged)
- Test: `backend/tests/Feature/Mcp/AccessGateTest.php`, `backend/tests/Feature/Mcp/TeamzoToolGateTest.php`

**Interfaces:**
- Produces `AccessGate`, each method returning `null` when allowed, otherwise `['message'=>string,'error_code'=>string]`:
  - `AccessGate::module(User $u, string $moduleKey): ?array` (superadmin passes; otherwise `Entitlements::has`);
  - `AccessGate::permission(User $u, array $anyOf, bool $isDelete = false): ?array` (owner/superadmin bypass; same `.manage`→`.delete` mapping as today);
  - `AccessGate::planLimit(User $u, string $resource): ?array` (wraps `PlanLimits::context` + `violation`).
- Produces `abstract class TeamzoTool extends \Laravel\Mcp\Server\Tool`:
  - `protected string $scope = 'teamzo.read'`;
  - `protected ?string $module = null`;
  - `protected array $permissions = []` (any-of);
  - `protected ?string $planLimit = null`;
  - `final public function handle(Request $request): Response` runs the gates in order (feature enabled for company via `McpToolSetting::isEnabled` → scope → module → permission → planLimit), then `run()`, catches `ModelNotFoundException` → `Response::error('Not found.')`, and writes a `McpToolCall` row (tool, redacted args, ok, error, duration_ms);
  - `abstract protected function run(Request $request, User $user): array|Response`;
  - helpers `protected function grant(): McpOAuthGrant` (from `request()->attributes->get('mcp_grant')`), `protected function page(Request $r): array{page:int,per_page:int}`, `protected function paginated(LengthAwarePaginator $p, callable $shape): array` → `{items, next_cursor|null, total}`, and `protected function portalUrl(string $path): string` (`FRONTEND_URL . $path`).
- An array returned from `run()` is wrapped as a JSON text response. *Verify the exact `Response` factory names (`Response::text`, `Response::error`, and `Response::json` if present) against the installed `laravel/mcp`.*

- [ ] **Step 1: Write the failing tests.**
  - `AccessGateTest`: one case per method for allow, deny and owner bypass, plus `test_delete_maps_manage_to_delete`, mirroring current `CheckPermission` behaviour.
  - `TeamzoToolGateTest`, using an inline test tool with `scope='teamzo.write'`, `module='leads'`, `permissions=['leads.manage']`:
    - `test_read_only_grant_refused_for_write_tool` (error text contains "permission to make changes");
    - `test_module_not_in_plan_refused`;
    - `test_permission_missing_refused`;
    - `test_permission_removed_after_connect_refused_on_next_call` (Review Focus 3: same grant, revoke the role permission, call again → refused);
    - `test_success_logs_tool_call_with_redacted_args` (`api_key` arg stored as `***`, `kind` = `tool_call`, `module` set).
    - `test_tool_switched_off_for_company_refused` (error text "This feature is switched off for your company.").
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement** `AccessGate`, switch the three middleware over to it, and implement `TeamzoTool`.
- [ ] **Step 4: Run** the new tests **and** the full suite. `LeadAssignmentAuthorizationTest` and `PlanLimitsTest` must stay green.
- [ ] **Step 5: Commit** with `feat(mcp): shared AccessGate and TeamzoTool base`.

### Task 5: `mcp.auth`, the `/mcp` server, `whoami`

**Files:**
- Create: `backend/app/Mcp/Http/McpAuthenticate.php` (alias `mcp.auth` in `bootstrap/app.php`)
- Create: `backend/app/Mcp/TeamzoServer.php`
- Create: `backend/app/Mcp/Tools/WhoAmI.php`
- Modify: `backend/routes/mcp.php` (`Mcp::web('/mcp', TeamzoServer::class)->middleware(['mcp.auth', 'throttle:mcp'])`), and a `RateLimiter::for('mcp', …)` of 120/min keyed by grant id
- Test: `backend/tests/Feature/Mcp/McpAuthTest.php`

**Interfaces:**
- Consumes: `McpOAuthService::resolveAccessToken`, `TeamzoTool`.
- Produces:
  - `McpAuthenticate` sets `auth()->setUser($user)` and `$request->attributes->set('mcp_grant', $grant)`, and touches `last_used_at`;
  - when no or a bad token is sent: 401, header `WWW-Authenticate: Bearer resource_metadata="${APP_URL}/.well-known/oauth-protected-resource"`;
  - `TeamzoServer` has name `teamzo`, version `1.0.0`, and instructions *"Tools for managing this Teamzo company: leads, contacts, WhatsApp chats, CRM deals, tasks, calendar, campaigns, analytics and HR. You act as the signed-in user with their permissions. Nothing can be deleted."*; `$tools` lists every tool class (later tasks append to it);
  - `WhoAmI` (read, no module) → `{user:{id,name,email,role}, company:{id,name}, scopes, modules:[enabled module keys]}`.

- [ ] **Step 1: Write the failing tests.**
  - `test_no_token_401_with_resource_metadata_header`.
  - `test_valid_token_tools_list_includes_whoami` (POST JSON-RPC `tools/list`).
  - `test_tools_list_hides_tools_switched_off_for_company`. `whoami` is always on and cannot be switched off. *Implement the hiding by overriding the package's tool listing, or by a `shouldRegister()`-style hook if `laravel/mcp` offers one; check the installed version.*
  - `test_whoami_returns_user_and_company`.
  - Refusals, each 401 or 403 with an `error_code`:
    - `test_inactive_user_refused`;
    - `test_company_switch_off_refused` (Review Focus 3);
    - `test_ai_access_off_refused`;
    - `test_grant_issued_before_sessions_revoked_at_refused` ("log out everywhere");
    - `test_inactive_company_refused`;
    - `test_module_ai_connector_not_in_plan_refused`.
  - `test_ip_allowlist_not_applied`: company IP allowlist set, request from another IP → 200.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run.** Expected: PASS. Manual check: run `npx @modelcontextprotocol/inspector` against `http://localhost/mcp` with a token from the Task 3 flow; `whoami` should return.
- [ ] **Step 5: Commit** with `feat(mcp): /mcp server with token auth and whoami`.

### Task 6: Leads and Contacts tools

**Files:**
- Create: `backend/app/Modules/Lead/Mcp/Tools/{SearchLeads,GetLead,CreateLead,UpdateLeadStage,AssignLead,AddLeadNote}.php`
- Create: `backend/app/Modules/Contact/Mcp/Tools/{SearchContacts,GetContact,CreateContact}.php`
- Modify: `backend/app/Mcp/TeamzoServer.php` (`$tools`)
- Test: `backend/tests/Feature/Mcp/LeadToolsTest.php`, `ContactToolsTest.php`

**Interfaces:**
- Lead tools call `LeadService` (`list`, `show`, `create`, `update`, `assign`, `addNote`) with `viewAll = $user->hasPermission('leads.view_all')`, the same rule the lead controllers use today. *Confirm the exact permission key the controller uses and match it.*
- `search_leads`: args `query?`, `stage?`, `assigned_to?`, `from?`, `to?`, `cursor?`, `per_page?`. Each item is `{id,name,phone,stage,priority,assigned_to,source,created_at,url}`.
- `create_lead`: `planLimit='leads'`.
- The Contacts tools use the service behind the CRM contacts controller (module `crm`, permissions `contacts.view` / `contacts.manage`). If the logic only lives in the controller, extract a `ContactService` method first, with the controller calling it.

- [ ] **Step 1: Write the failing tests.**
  - `test_search_leads_returns_own_company_only`.
  - `test_get_lead_of_other_company_is_not_found` (Review Focus 1).
  - `test_staff_without_view_all_sees_only_own_leads` (Review Focus 2).
  - `test_create_lead_respects_plan_limit`.
  - `test_update_lead_stage_needs_write_scope`.
  - `test_assign_lead_records_assignment` (same side effects as the portal: `LeadObserver` fires).
  - Contacts: `test_search_contacts_scoped`, `test_create_contact`.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement** the nine tools.
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** with `feat(mcp): leads and contacts tools`.

### Task 7: WA Chat tools (send scope)

**Files:**
- Create: `backend/app/Modules/WaChat/Mcp/Tools/{ListConversations,GetConversationMessages,SendWhatsappMessage}.php`
- Possibly create: `backend/app/Modules/WaChat/Services/WaChatSendService.php`, if the portal's send path lives only in a controller (extract it and have the controller call it)
- Test: `backend/tests/Feature/Mcp/WaChatToolsTest.php`

**Interfaces:**
- Module `wa_chat`.
- The read tools respect the per-staff session visibility (`wa_chat.sessions.view_all` / `StaffAccountAccess`), as the inbox does.
- `send_whatsapp_message`: args `conversation_id` **or** (`session_id` + `phone`), and `text` (max 4096 characters). Scope `teamzo.send`, permission the same one the portal's send route uses. It sends through the same path as the portal, so wallet billing (`WaChatBilling` / `billedAs`) applies. Returns `{message_id, status}`.

- [ ] **Step 1: Write the failing tests.**
  - `test_send_refused_without_send_scope` (write grant → refused, message mentions "send messages").
  - `test_send_goes_through_billing_path`: mock the send service, assert it was called with the company and the text.
  - `test_list_conversations_hides_sessions_staff_cannot_see`.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** with `feat(mcp): wa chat tools`.

### Task 8: CRM, Tasks and Calendar tools

**Files:**
- Create under `backend/app/Modules/Crm/Mcp/Tools/`: `ListDeals`, `MoveDealStage`
- Create under the module that owns tasks and calendar (find the `tasks` and `calendar` route groups in `routes/api.php`): `ListTasks`, `CreateTask`, `CompleteTask`, `ListEvents`, `CreateEvent`
- Test: `backend/tests/Feature/Mcp/CrmTaskToolsTest.php`

**Interfaces:**
- Use each route group's module and permission keys exactly, e.g. deals use `contacts.view` + `company.wide`. The `company.wide` rule (managers/admins only) must also be enforced in `ListDeals`; add `AccessGate::companyWide(User): ?array` mirroring `CompanyWide` middleware.
- `create_event` requires `start` (ISO 8601) and `title`, and takes optional `end`, `attendee_ids`, `lead_id`.

- [ ] **Step 1: Write the failing tests:** `test_list_deals_refused_for_non_company_wide_staff`, `test_move_deal_stage`, `test_create_task_assigned_to_self_by_default`, `test_complete_task`, `test_list_events_in_range`.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement** the tools (and `AccessGate::companyWide`).
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** with `feat(mcp): crm, tasks, calendar tools`.

### Task 9: Campaigns, Analytics and HR tools (read-only)

**Files:**
- Create: `backend/app/Modules/Campaign/Mcp/Tools/{ListCampaigns,GetCampaignStats}.php`, `backend/app/Modules/Analytics/Mcp/Tools/GetDashboardSummary.php`, `backend/app/Modules/Hr/Mcp/Tools/{GetAttendanceToday,ListLeaveRequests}.php`
- Test: `backend/tests/Feature/Mcp/ReadOnlyToolsTest.php`

**Interfaces:**
- All are `teamzo.read`.
- HR tools respect `User::hrScopeIds()` (team-only roles see only their team).
- `get_dashboard_summary` takes `from`/`to` (default the last 7 days) and returns the same numbers the dashboard's analytics endpoint returns.

- [ ] **Step 1: Write the failing tests:** `test_hr_team_scope_limits_attendance`, `test_campaign_stats_shape`, `test_dashboard_summary_defaults_to_last_7_days`.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** with `feat(mcp): campaign, analytics, hr tools`.

### Task 10: Move Meta Ads tools onto the server

**Files:**
- Create: `backend/app/Modules/MetaAds/Mcp/Tools/*.php` (one class per tool in `McpToolRegistry::tools()`, same names and schemas)
- Modify: `backend/app/Modules/MetaAds/Mcp/McpToolRegistry.php`, so `list()` and `call()` delegate to the new classes. `POST /meta-ads/mcp` keeps working; add a `@deprecated use /mcp` comment on `McpController`.
- Test: `backend/tests/Feature/Mcp/MetaAdsToolsTest.php`

**Interfaces:**
- Module `meta_ads`. `create_campaign`, `set_campaign_status`, `create_ad_set`, `sync_campaign_insights` and `plan_campaign_with_ai` use `teamzo.write`; the others use read.

- [ ] **Step 1: Write the failing tests:** `test_meta_ads_tools_listed_on_teamzo_server` (12 names), `test_old_endpoint_still_lists_same_tools`, `test_create_campaign_needs_write`.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** with `refactor(meta-ads): serve mcp tools from teamzo server`.

### Task 11: Connection management API

**Files:**
- Create: `backend/app/Mcp/Http/McpConnectionsController.php`
- Modify: `backend/routes/api.php`, adding a `mcp-connections` prefix inside the `jwt.auth` + `module.gate` group (the prefix maps to module `ai_connector` via the Task 1 REGISTRY entry)
- Modify: the staff update endpoint and its validation to accept `ai_access` (same place `portal_access` is handled)
- Test: `backend/tests/Feature/Mcp/McpConnectionsApiTest.php`

**Interfaces (all JSON):**
- `GET /mcp-connections/settings` → `{enabled, mcp_url, ip_allowlist_active}`.
- `PUT /mcp-connections/settings {enabled}`: owner, or `settings.manage`.
- `GET /mcp-connections/mine` → `[{id, client_name, scopes, created_at, last_used_at}]`.
- `DELETE /mcp-connections/mine/{id}`: revoke. Only your own grants; a user does not need a delete permission to revoke their own connection.
- `GET /mcp-connections` and `DELETE /mcp-connections/{id}`: all of the company's grants, with user name. Needs `company.wide` + `settings.manage`.
- `GET /mcp-connections/tools` → `[{module, module_label, in_plan, tools:[{name, description, scope, enabled}]}]` (from `TeamzoServer`'s tool list, excluding `whoami`). Any user may read it; admins see the switches.
- `PUT /mcp-connections/tools {changes: [{tool, enabled}]}` (owner, or `settings.manage`) upserts `mcp_tool_settings` and writes one `settings_changed` row. Unknown tool names → 422.
- `GET /mcp-connections/activity?user_id&client&module&tool&kind&ok&from&to&page&per_page` → paginated `{data:[{id, kind, created_at, user:{id,name}, client_name, module, tool, ok, error, result_summary, duration_ms}]}`. Admins (`company.wide` + `settings.manage`) get the whole company; anyone else gets only their own rows. `GET /mcp-connections/activity/{id}` adds `arguments`. `GET /mcp-connections/activity/export` gives CSV of the same filter, admins only.
- Toggling the company switch writes a `settings_changed` row. Revoking (mine or admin) writes a `revoked` row.

- [ ] **Step 1: Write the failing tests:** `test_staff_cannot_toggle_company_switch`, `test_revoke_own_grant_kills_token`, `test_cannot_revoke_other_users_grant_via_mine`, `test_admin_lists_all_grants`, `test_activity_is_company_scoped`, `test_staff_update_sets_ai_access`, `test_switching_off_tool_hides_and_refuses_it`, `test_tools_catalogue_grouped_by_module`, `test_unknown_tool_in_settings_is_422`, `test_staff_sees_only_own_activity`, `test_activity_filters_by_kind_and_ok`, `test_settings_change_is_logged`, `test_activity_export_csv_admin_only`.
- [ ] **Step 2: Run.** Expected: FAIL.
- [ ] **Step 3: Implement.**
- [ ] **Step 4: Run.** Expected: PASS.
- [ ] **Step 5: Commit** with `feat(mcp): connection management api`.

### Task 12: Frontend: login return-to and the consent screen

**Files:**
- Modify: `frontend/src/pages/auth/LoginPage.tsx:69`. After login, navigate to `?next=` when it starts with `/` and not `//`; otherwise keep the current default.
- Create: `frontend/src/pages/connect/ConnectAuthorizePage.tsx`
- Create: `frontend/src/api/mcpApi.ts`
- Modify: `frontend/src/App.tsx` (route `/connect/authorize` **outside** `DashboardLayout`; it checks auth itself)

**Interfaces:**
- Consumes `GET /oauth/client`, `POST /oauth/approve` and `POST /oauth/deny` from Task 3.
- When not logged in → `navigate('/login?next=' + encodeURIComponent(location.pathname + location.search))`.
- The screen shows:
  - **"{client_name} wants to access Teamzo"**;
  - "as {user name} · {company name}";
  - the redirect host in small text;
  - three checkboxes: "Read your data" (on, locked), "Make changes (create and update; nothing is ever deleted)" (on), "Send WhatsApp messages and spend wallet balance" (off);
  - Allow and Deny buttons.
- Allow/Deny → `window.location.href = res.redirect`. A 403 `ai_connectors_disabled` shows: "AI connectors are turned off for your company. Ask your owner to turn them on in Settings → AI connections."

- [ ] **Step 1: Implement** the API client, the page, the route and the login `next` handling.
- [ ] **Step 2: Type-check and build:** `cd frontend && npx tsc --noEmit && npm run build`. Expected: no errors.
- [ ] **Step 3: Manual check** in the browser pane, against local backend + frontend: start the flow with a hand-built `/oauth/authorize` URL (client from `/oauth/register`). While logged out you land on login, then on consent; Allow lands on the redirect URI with `code` and `state`.
- [ ] **Step 4: Commit** with `feat(mcp): consent screen and login return-to`.

### Task 13: Frontend: AI Connections page and Staff Access switch

**Files:**
- Create: `frontend/src/pages/settings/AiConnectionsPage.tsx`
- Modify: `frontend/src/App.tsx` (route `settings/ai-connections`), the settings index/nav (`frontend/src/pages/settings/SettingsPage.tsx`) with an "AI connections" link, `frontend/src/pages/staff/StaffAccessPage.tsx` (an "AI apps (Claude)" switch bound to `ai_access`, next to the portal/mobile switches), and `frontend/src/types/index.ts` (`ai_access?: boolean`)
- Modify: `frontend/src/api/mcpApi.ts`

**Interfaces:**
- Consumes the Task 11 endpoints.
- Sections, in order:
  1. Company switch (owner/admin only), with a warning when `ip_allowlist_active`: "Claude connects from Anthropic's servers, so your IP allowlist does not apply to AI connections. Turning this on is the control."
  2. How to connect: the MCP URL with a copy button; claude.ai steps (Settings → Connectors → Add custom connector → paste URL → sign in to Teamzo); a Claude Code command block `claude mcp add --transport http teamzo <mcp_url>`.
  3. My connections, with Revoke.
  4. All connections (admin), with Revoke.
  5. **Features Claude can use** (admin edits, others view): tools grouped by module, with a module switch and a switch per tool, a Read/Change/Send badge and the description. Modules not in the plan are greyed out with "Not in your plan".
  6. **Activity log**: a table of time, user, app, module, action, result and duration. Filters: user, app, module, tool, kind, result and date range. A row opens a drawer with the arguments. "Export CSV" is admin only. Non-admins see "My activity" only.
- The page is hidden when the plan lacks `ai_connector`, the same way other module pages are hidden.

- [ ] **Step 1: Implement.**
- [ ] **Step 2: Type-check and build:** `npx tsc --noEmit && npm run build`. Expected: no errors.
- [ ] **Step 3: Manual check** in the browser pane: toggle the switch, see your grant from Task 12 and revoke it, and confirm the Staff Access switch saves.
- [ ] **Step 4: Commit** with `feat(mcp): ai connections settings page and staff ai switch`.

### Task 14: End-to-end with Claude

- [ ] **Step 1:** Run `cd backend && php artisan test`. Expected: all green.
- [ ] **Step 2: Claude Code, local:**
  1. Run `claude mcp add --transport http teamzo-local http://localhost/mcp` (adjust the port).
  2. Run `/mcp` → authenticate → the browser shows the consent screen → Allow.
  3. Ask "who am I in Teamzo" and "list my 5 newest leads". Expected: correct data.
- [ ] **Step 3: claude.ai** (needs a public HTTPS URL: staging, or a tunnel to local):
  1. Add a custom connector, sign in, allow read + write only.
  2. Ask Claude to create a task. Expected: it works.
  3. Ask it to send a WhatsApp. Expected: refused with the send-scope message.
  4. Confirm the activity log shows the connect event and all three calls. Switch off `create_task` in Features, confirm Claude no longer offers it, and confirm the switch change is logged.
- [ ] **Step 4:** Check Anthropic's current docs for the claude.ai OAuth callback URL and DCR behaviour, and adjust the redirect rules if they differ (spec risk).
- [ ] **Step 5:** Record in memory: what ran, what did not (production migration, deploy).
