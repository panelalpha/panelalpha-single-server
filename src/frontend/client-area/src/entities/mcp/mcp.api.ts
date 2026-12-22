import { type ActivityPage, activityParams, type ActivityQuery } from '@/entities/api-access/api-access.api'
import { api } from '@/shared/api/client'

// A plain get/post/put/delete wrapper, XSRF is global (no `fetchCsrfCookie()`).

/**
 * One row of `GET /mcp-tokens` (`McpTokenController`): dates are ISO strings, `revoked_at` is `null` while the token is active.
 * `commands` (`null`: every command the panel allows) and `expires_at` come from the Engine; an older panel leaves them out.
 * An Engine token's `id` is its id on its Engine (`engine_id`): two Engines (Multi) may number a token alike, so such a token is its
 * Engine and its id. A token made now is the user's MCP key, listed without `engine_id` and named by its id alone; an older panel
 * leaves `engine_id` out everywhere.
 */
export interface McpToken {
  id: number
  engine_id?: number | null
  name: string
  commands?: string[] | null
  /** The Engine usernames of the projects the token is limited to; `null` (or left out by an older panel) every project. */
  projects?: string[] | null
  /** A key an AI app's OAuth approval made: its projects are the ones chosen on the consent page. */
  oauth?: boolean
  last_used_at: string | null
  expires_at?: string | null
  revoked_at: string | null
  created_at: string
}

/** `POST /mcp-tokens` answers with the token plus its one-time `plain_text_token`. */
export interface CreatedMcpToken extends McpToken {
  plain_text_token: string
}

/**
 * One call of an MCP tool through the panel's `/mcp`: by an MCP key (`user_token`, its id as the list names it), or by an Engine
 * token made before (`mcp_token`) or an older OAuth connection (`oauth_grant`).
 */
export interface McpTokenActivity {
  id: number
  token_id: number | null
  token_type: 'user_token' | 'mcp_token' | 'oauth_grant'
  token_name: string
  engine_id: number | string | null
  project: string | null
  /** None for a call refused before it named a tool (an address the key may not use). */
  tool: string | null
  status: 'success' | 'error'
  error_message: string | null
  duration_ms: number | null
  created_at: string
}

/** `?engine_id=` of a token route when the token's Engine is known; none keeps the request as an older panel takes it. */
function engineConfig (engineId?: number | null): { params: { engine_id: number } } | undefined {
  return engineId === null || engineId === undefined ? undefined : { params: { engine_id: engineId } }
}

export async function listTokens (): Promise<McpToken[]> {
  const { data } = await api.get<{ data: McpToken[] }>('/mcp-tokens')
  return data.data ?? []
}

/**
 * `commands` limits the token to those MCP commands (Community); left out, it gets all of them.
 * `expiresIn` (`90d`, `null` for never) is sent only when given. `projects` (Engine usernames) limits the token to those projects;
 * left out or `null`, it reaches every project.
 */
export async function createToken (name: string, commands?: string[], expiresIn?: string | null, projects?: string[] | null): Promise<CreatedMcpToken> {
  const body: Record<string, unknown> = { name: name.trim() }
  if (commands !== undefined) {
    body.commands = commands
  }
  if (expiresIn !== undefined) {
    body.expires_in = expiresIn
  }
  if (Array.isArray(projects)) {
    body.projects = projects
  }
  const { data } = await api.post<{ data: CreatedMcpToken }>('/mcp-tokens', body)
  return data.data
}

/** `null` gives the token every command the panel allows. `engineId` is the token's Engine as the list names it. */
export async function updateTokenCommands (id: number, commands: string[] | null, engineId?: number | null): Promise<McpToken> {
  const config = engineConfig(engineId)
  const url = `/mcp-tokens/${id}/commands`
  const { data } = await (config ? api.put<{ data: McpToken }>(url, { commands }, config) : api.put<{ data: McpToken }>(url, { commands }))
  return data.data
}

/** `null` gives the token every project of the user, new ones too. `engineId` is the token's Engine as the list names it. */
export async function updateTokenProjects (id: number, projects: string[] | null, engineId?: number | null): Promise<McpToken> {
  const config = engineConfig(engineId)
  const url = `/mcp-tokens/${id}/projects`
  const { data } = await (config ? api.put<{ data: McpToken }>(url, { projects }, config) : api.put<{ data: McpToken }>(url, { projects }))
  return data.data
}

/** `engineId` is the token's Engine as the list names it (Multi answers 422 for an id two of the user's Engines have). */
export async function revokeToken (id: number, engineId?: number | null): Promise<void> {
  const config = engineConfig(engineId)
  await (config ? api.put(`/mcp-tokens/${id}/revoke`, undefined, config) : api.put(`/mcp-tokens/${id}/revoke`))
}

/** `engineId` is the token's Engine as the list names it. */
export async function deleteToken (id: number, engineId?: number | null): Promise<void> {
  const config = engineConfig(engineId)
  await (config ? api.delete(`/mcp-tokens/${id}`, config) : api.delete(`/mcp-tokens/${id}`))
}

/** `engine_id` of the query names the Engine its `token_ids` are on. */
export async function listTokenActivity (query: ActivityQuery): Promise<ActivityPage<McpTokenActivity>> {
  const { data } = await api.get<ActivityPage<McpTokenActivity>>('/mcp-tokens/activity', { params: activityParams(query) })
  return data
}

/**
 * The MCP client's OAuth request Passport's `GET /oauth/authorize` keeps in the session (Community:
 * `GET /community/mcp-oauth/authorization`, `OAuthConsentController`): who asks, where the browser goes back to,
 * and the two tokens Passport's own `POST`/`DELETE /oauth/authorize` form needs.
 */
/** The access levels the consent page offers, widest first (`McpOAuthPermissions::ACCESS`). */
export type McpOAuthAccess = 'full' | 'no_delete' | 'read'

/** A project the connection may be limited to (`McpProjectScope::choices`). */
export interface McpOAuthProject {
  username: string
  name: string | null
  domain: string | null
}

/** A group of the Engine's tools, with how many each access level leaves in it. */
export interface McpOAuthArea {
  key: string
  tools: Record<McpOAuthAccess, number>
}

/** One tool the connection may be given (Community: any the Engine serves), with the area it is filed under. */
export interface McpOAuthCommand {
  name: string
  toolset: string
  access: 'read' | 'write' | 'secret'
  deletes: boolean
  project_scoped: boolean
  area: string
  method?: string | null
  summary?: string | null
}

/**
 * What the connection gets: `projects` null is every project (new ones too), `areas` null when the Engine offers no tool choice.
 * `commands` narrows the access level and the areas to single tools; left out, every tool they leave.
 */
export interface McpOAuthChoice {
  projects: string[] | null
  access: McpOAuthAccess
  areas: string[] | null
  commands?: string[] | null
}

export interface McpOAuthAuthorization {
  client_name: string
  redirect_uri: string
  redirect_host: string
  scopes: string[]
  auth_token: string
  csrf_token: string
  projects: McpOAuthProject[]
  /** Null on an Engine before 2.3.1, which cannot limit a token's tools. */
  permissions: { access: McpOAuthAccess[], areas: McpOAuthArea[] } | null
  /** The single tools on offer; absent or null when the panel offers no pick of them. */
  commands?: McpOAuthCommand[] | null
  /** What the user allowed this client last time, else everything. */
  chosen: McpOAuthChoice
  /** Community: `false` while MCP is turned off in Settings; `permissions` and `commands` are null then and approving is refused. */
  mcp_enabled?: boolean
}

export async function getOAuthAuthorization (): Promise<McpOAuthAuthorization> {
  const { data } = await api.get<{ data: McpOAuthAuthorization }>('/community/mcp-oauth/authorization')
  return data.data
}

/** Keep the choice for the pending request before approving it (`OAuthConsentController::store`, 204). */
export async function saveOAuthChoice (authToken: string, choice: McpOAuthChoice): Promise<void> {
  const body: Record<string, unknown> = { auth_token: authToken, projects: choice.projects, access: choice.access }
  if (choice.areas !== null) {
    body.areas = choice.areas
  }
  if (Array.isArray(choice.commands)) {
    body.commands = choice.commands
  }
  await api.post('/community/mcp-oauth/authorization', body)
}
