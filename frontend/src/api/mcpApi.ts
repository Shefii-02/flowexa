// src/api/mcpApi.ts — AI connector (MCP): OAuth consent plus the AI Connections settings page.
import api from './client'

export interface McpAuthorizeBody {
  client_id: string
  redirect_uri: string
  code_challenge: string
  code_challenge_method: string
  state: string
  scopes: string[]
}

export interface McpClientInfo { client_name: string; redirect_host: string }

/**
 * Redirect hosts the consent screen treats as known AI apps. claude.ai and claude.com also cover their subdomains; localhost and
 * 127.0.0.1 are local MCP clients (Claude Code, Claude Desktop). Any other host gets the amber "Unverified app" warning.
 */
export const TRUSTED_REDIRECT_HOSTS = ['claude.ai', 'claude.com', 'localhost', '127.0.0.1'] as const

const SUBDOMAIN_TRUSTED = new Set<string>(['claude.ai', 'claude.com'])

export function isTrustedRedirectHost(host: string): boolean {
  const h = host.trim().toLowerCase().replace(/\.$/, '')
  if (!h) return false
  return TRUSTED_REDIRECT_HOSTS.some((t) => h === t || (SUBDOMAIN_TRUSTED.has(t) && h.endsWith('.' + t)))
}

// `_quiet403` keeps a refused consent on the consent screen (inline message) instead of the global Access Denied page.
const quiet = { _quiet403: true } as Record<string, unknown>

export const mcpApi = {
  client: (client_id: string, redirect_uri?: string) =>
    api.get<McpClientInfo>('/oauth/client', { params: { client_id, redirect_uri }, ...quiet }),
  approve: (d: McpAuthorizeBody) => api.post<{ redirect: string }>('/oauth/approve', d, quiet),
  deny: (d: McpAuthorizeBody) => api.post<{ redirect: string }>('/oauth/deny', d, quiet),

  // ── AI Connections page ──
  settings: () => api.get<McpSettings>('/mcp-connections/settings', quiet),
  setEnabled: (enabled: boolean) => api.put<McpSettings>('/mcp-connections/settings', { enabled }),
  tools: () => api.get<McpToolModule[]>('/mcp-connections/tools', quiet),
  setTools: (changes: { tool: string; enabled: boolean }[]) => api.put<{ message: string; changed: { tool: string; enabled: boolean }[] }>('/mcp-connections/tools', { changes }),
  mine: () => api.get<McpConnection[]>('/mcp-connections/mine', quiet),
  createKey: (d: { name: string; scopes: string[]; expires_in_days?: number }) => api.post<{ key: string; connection: McpConnection }>('/mcp-connections/keys', d),
  showKey: (id: number) => api.get<{ key: string }>(`/mcp-connections/mine/${id}/key`),
  revokeMine: (id: number) => api.delete(`/mcp-connections/mine/${id}`),
  all: () => api.get<McpConnection[]>('/mcp-connections'),
  revoke: (id: number) => api.delete(`/mcp-connections/${id}`),
  activity: (params: McpActivityFilters & { page?: number; per_page?: number }) => api.get<McpActivityPage>('/mcp-connections/activity', { params, ...quiet }),
  activityRow: (id: number) => api.get<McpActivityDetail>(`/mcp-connections/activity/${id}`),
  exportActivity: (params: McpActivityFilters) => api.get<Blob>('/mcp-connections/activity/export', { params, responseType: 'blob' }),
}

export interface McpSettings { enabled: boolean; mcp_url: string; ip_allowlist_active: boolean; can_manage: boolean }
export interface McpTool { name: string; label?: string | null; description: string; scope: string; enabled: boolean }
export interface McpToolModule { module: string; module_label: string; in_plan: boolean; tools: McpTool[] }
export interface McpConnection {
  id: number; client_name: string; type?: 'oauth' | 'api_key'; can_copy?: boolean; expires_at?: string | null; scopes: string[]; created_at: string; last_used_at: string | null
  user?: { id: number; name: string } | null
}
export interface McpActivityFilters { user_id?: string; client?: string; module?: string; tool?: string; kind?: string; ok?: string; from?: string; to?: string }
export interface McpActivityRow {
  id: number; kind: 'tool_call' | 'connected' | 'revoked' | 'settings_changed'; created_at: string
  user: { id: number; name: string } | null; client_name: string | null; module: string | null; tool: string | null
  ok: boolean; error: string | null; result_summary: string | null; duration_ms: number | null
}
export interface McpActivityDetail extends McpActivityRow { arguments: unknown }
export interface McpActivityPage { data: McpActivityRow[]; meta: { current_page: number; last_page: number; per_page: number; total: number } }
