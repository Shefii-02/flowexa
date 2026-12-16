# Deploying the Teamzo MCP connector (Claude and other AI apps)

The connector lets Claude (claude.ai, Claude Desktop, Claude Code) and other MCP apps work in Teamzo as the signed-in user.
It needs a few things outside the code. Check every item below before you announce the connector.

## 1. Web server: send the root-level routes to Laravel

The connector's routes sit at the **root of the API host**, not under `/api`. The web server must hand all of these to
Laravel's `public/index.php`:

| Path | Purpose |
|---|---|
| `/.well-known/oauth-protected-resource` | discovery (RFC 9728) |
| `/.well-known/oauth-authorization-server` | discovery (RFC 8414) |
| `/oauth/register`, `/oauth/authorize`, `/oauth/token`, `/oauth/revoke` | OAuth 2.1 with PKCE and dynamic client registration |
| `/mcp` | the MCP server itself (streamable HTTP, bearer token) |

nginx example, inside the API host's `server { … }` block:

```nginx
# MCP connector: discovery, OAuth and /mcp go to Laravel.
location ^~ /.well-known/oauth- {
    try_files $uri /index.php?$query_string;
}
location ^~ /oauth/ {
    try_files $uri /index.php?$query_string;
}
location = /mcp {
    try_files $uri /index.php?$query_string;
}

# A common "deny dotfiles" rule. It must not catch /.well-known, or discovery returns 403
# and Claude reports that it can't find the authorization server.
location ~ /\.(?!well-known) {
    deny all;
}
```

Watch for these:

- A rule such as `location ~ /\. { deny all; }` blocks `/.well-known/*`. Exclude `.well-known` as shown above. Some
  control panels and hosts add a rule like this by default.
- If another `location /.well-known/` block exists (for example for Let's Encrypt `acme-challenge`), keep it. The
  `^~ /.well-known/oauth-` prefix above is more specific and only covers the OAuth documents.
- Turn off response buffering for `/mcp` if a proxy sits in front of Laravel (`proxy_buffering off;` or
  `fastcgi_buffering off;`), so streamed responses are not held back.
- Pass the `Authorization` header through to PHP. Most PHP-FPM setups do this already. If `/mcp` always answers 401
  `token_missing` with a valid token, the header is being dropped.

Check after deploying:

```bash
curl -s https://<API host>/.well-known/oauth-protected-resource      # JSON, not 403/404 or the SPA's HTML
curl -s https://<API host>/.well-known/oauth-authorization-server    # JSON with authorization_endpoint, token_endpoint, registration_endpoint
curl -si -X POST https://<API host>/mcp | head -n 20                # 401 with a WWW-Authenticate: Bearer resource_metadata="…" header
```

## 2. Environment

| Variable | Value |
|---|---|
| `APP_URL` | The **public origin of the API host**, for example `https://api.teamzo.io`, with no path and no trailing slash. It is the OAuth issuer and appears in the discovery documents and the `WWW-Authenticate` header. If it is wrong, AI apps follow the wrong URLs. |
| `FRONTEND_URL` | The **SPA origin**, for example `https://app.teamzo.io`. `/oauth/authorize` redirects here, to `/connect/authorize`, for the consent screen. Tool results also link here. |

Run `php artisan config:cache` after you change either one.

## 3. Database

Run the migration on the real MySQL database:

```bash
php artisan migrate --path=database/migrations/2027_01_03_000001_create_mcp_connector_tables.php
```

It creates `mcp_oauth_clients`, `mcp_oauth_codes`, `mcp_oauth_grants`, `mcp_tool_calls` and `mcp_tool_settings`. It also
adds `companies.ai_connectors_enabled` (default **false**) and `users.ai_access` (default true). The test suite never runs
this migration on MySQL, so check that it completed.

## 4. Plans and switches (superadmin and company owners)

The connector is off until three switches are on:

1. **The plan includes the module.** Its key is `ai_connector` ("AI connectors (Claude)"). A plan whose `modules` list is
   `null` includes every module. A plan with an **explicit modules list** (see `Plan::enabledModules()`) must have
   `ai_connector` added in Superadmin → Plans. Without it, consent and `/mcp` both refuse with `module_not_available`.
2. **The company switch.** Every company starts with `ai_connectors_enabled = false`. The owner turns it on in
   Settings → AI connections (`/settings/ai-connections`).
3. **The staff switch.** `users.ai_access` is on by default. Admins can turn it off per person in Staff → Access.

The company must also be active. A suspended or cancelled company, or one whose plan or trial ended past the grace period,
is refused with `company_inactive`.

## 5. Scheduler

`mcp:prune` runs daily at 03:45 from `routes/console.php`. It deletes authorization codes older than 1 day, app
registrations older than 30 days that never became a connection, and AI activity older than 180 days. The cron entry
for `php artisan schedule:run` must already be in place, as it is for the other scheduled jobs. To run it by hand, use
`php artisan mcp:prune`.

## 6. Browser-based MCP clients only: `mcp.allowed_origins`

laravel/mcp checks the `Origin` header on `/mcp`. Requests with no `Origin` header pass, so server-side clients pass:
claude.ai's connector backend, Claude Desktop and Claude Code. So do `localhost`, `127.0.0.1` and `APP_URL`'s own origin.
Set `mcp.allowed_origins` only if an MCP client calls `/mcp` **directly from a web page** on another origin. Publish the
config with `php artisan vendor:publish --tag=mcp-config` and list exact origins, never `*`.

## 7. claude.ai callback URL

claude.ai registers itself through dynamic client registration with its own callback URL. At the time of writing this
is `https://claude.ai/api/mcp/auth_callback`. A `claude.com` host may also be used. Before launch, check the current URL
in Anthropic's custom-connector documentation. Then connect once and confirm that the consent screen shows
"After you allow, Teamzo will send you back to **claude.ai**" (or `claude.com`), with no "Unverified app" notice. Any
redirect host outside claude.ai, claude.com (and their subdomains), localhost and 127.0.0.1 shows that notice. The list
is `TRUSTED_REDIRECT_HOSTS` in `frontend/src/api/mcpApi.ts`.

## 8. Testing the connector

With an account whose company has the module and the switch on:

**Claude Code**

```bash
claude mcp add --transport http teamzo <APP_URL>/mcp
```

Then run `/mcp` inside Claude Code and pick **teamzo** → Authenticate. A browser opens the Teamzo consent screen. Sign
in if asked, choose the permissions and press Allow. Ask Claude "who am I in Teamzo?". It should call `whoami`.

**claude.ai**

Go to Settings → Connectors → **Add custom connector**. Name it Teamzo and use `<APP_URL>/mcp` as the URL. Press Connect,
approve on the Teamzo consent screen, and you return to claude.ai. Each tool call appears in the activity log on Settings →
AI connections in Teamzo.

If something fails, check these first:

- 401 `token_missing` on every call: the `Authorization` header is dropped (section 1).
- Discovery 403 or 404, or the SPA's HTML: the web-server routing or the dotfile rule (section 1).
- Consent says "not part of your plan" or "turned off": the switches (section 4).
- Redirects go to the wrong host: `APP_URL` or `FRONTEND_URL` (section 2).
