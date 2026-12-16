// src/api/mcpApi.ts — AI connector (MCP) OAuth consent API. Task 13 adds the AI Connections endpoints here.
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

// `_quiet403` keeps a refused consent on the consent screen (inline message) instead of the global Access Denied page.
const quiet = { _quiet403: true } as Record<string, unknown>

export const mcpApi = {
  client: (client_id: string, redirect_uri?: string) =>
    api.get<McpClientInfo>('/oauth/client', { params: { client_id, redirect_uri }, ...quiet }),
  approve: (d: McpAuthorizeBody) => api.post<{ redirect: string }>('/oauth/approve', d, quiet),
  deny: (d: McpAuthorizeBody) => api.post<{ redirect: string }>('/oauth/deny', d, quiet),
}
