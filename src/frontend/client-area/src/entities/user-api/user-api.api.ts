import type { ActivityPage, ActivityQuery, McpCommand, RestOperation } from '@/entities/api-access/api-access.api'
import { activityParams } from '@/entities/api-access/api-access.api'
import { panelUrl } from '@/entities/mcp/mcp-url'
import { api } from '@/shared/api/client'

// The signed-in user's own API tokens in a paid edition (`/api/user-api/*`): whether each kind is on for the user, the tokens, what a
// token can be limited to, what the tokens did, and the OpenAPI document of the `<panel>/api` routes a REST token may call.

/** REST calls the panel's own `<panel>/api` routes, MCP `<panel>/mcp`; both take an `<id>|<secret>` bearer. */
export type UserApiKind = 'rest' | 'mcp'

/** `GET /user-api/status`: what the user may use now (an admin can turn either off for a plan or a user). */
export interface UserApiStatus {
  rest: { enabled: boolean }
  mcp: { enabled: boolean }
}

/**
 * A user API token; `permissions: null` is every operation or tool the user's catalogue offers, new ones too. `projects` are the Engine
 * usernames of the projects it is limited to, `null` (or left out by an older panel) every project, new ones too.
 */
export interface UserApiToken {
  id: number
  kind: UserApiKind
  name: string
  permissions: string[] | null
  projects?: string[] | null
  /** A key an AI app's OAuth approval made: its projects are the ones chosen on the consent page. */
  oauth?: boolean
  expires_at: string | null
  last_used_at: string | null
  revoked_at: string | null
  created_at: string
}

/** `POST /user-api/tokens` answers with the token and its one-time `plain_text_token` (`<id>|<secret>`). */
export interface CreatedUserApiToken extends UserApiToken {
  plain_text_token: string
}

/**
 * `expires_in` is a number and a unit (`90d`); `null` never expires. `permissions: null` gives everything. `projects` limits the token
 * to those projects (Engine usernames); `null` or left out, it reaches every project.
 */
export interface UserApiTokenCreate {
  kind: UserApiKind
  name: string
  permissions: string[] | null
  expires_in: string | null
  projects?: string[] | null
}

/** A project a token may be limited to (`GET /user-api/projects`), the same choice for both kinds. */
export interface UserApiProject {
  username: string
  name: string | null
  domain: string | null
}

/**
 * One call with a user token. MCP: `operation` is the tool, `status` `success` or `error` (with `error_message`), the path `/mcp`.
 * REST: `operation` is the matched `<METHOD> <path>` key (null when none matched), `status` the HTTP code as a string.
 * `engine_id` is 0 for a call the panel answered across servers.
 */
export interface UserApiActivity {
  id: number
  kind: UserApiKind
  token_id: number | null
  token_name: string
  engine_id: number | null
  project: string | null
  operation: string | null
  method: string | null
  path: string | null
  status: string
  error_message: string | null
  duration_ms: number | null
  ip: string | null
  created_at: string
}

/** A REST row of `GET /user-api/catalogue?kind=rest`; `panel` marks an operation the panel answers itself (projects, services). */
export interface UserApiRestOperation {
  key: string
  group: string
  method: string
  path: string
  access: string
  deletes: boolean
  summary: string | null
  panel: boolean
}

/** An MCP row of `GET /user-api/catalogue?kind=mcp`. */
export interface UserApiMcpTool {
  name: string
  toolset: string
  method: string | null
  access: string
  deletes: boolean
  summary: string | null
  panel: boolean
}

/** The address REST tokens call: the panel's own `/api`, on the same address as its `/mcp`. */
export function userApiRestUrl (): string {
  return panelUrl(api.defaults.baseURL, window.location, '/api')
}

/** The catalogue reaches only what a project-scoped token may call, so every row is project scoped. */
export function restOperationOf (row: UserApiRestOperation): RestOperation {
  return {
    key: row.key,
    group: row.group,
    method: row.method,
    path: row.path,
    access: row.access as RestOperation['access'],
    deletes: row.deletes,
    project_scoped: true,
    summary: row.summary,
  }
}

export function mcpCommandOf (row: UserApiMcpTool): McpCommand {
  return {
    name: row.name,
    toolset: row.toolset,
    access: row.access as McpCommand['access'],
    deletes: row.deletes,
    project_scoped: true,
    method: row.method,
    summary: row.summary,
  }
}

export async function getUserApiStatus (): Promise<UserApiStatus> {
  const { data } = await api.get<{ data: UserApiStatus }>('/user-api/status')
  return data.data
}

export async function listUserApiTokens (kind: UserApiKind): Promise<UserApiToken[]> {
  const { data } = await api.get<{ data: UserApiToken[] }>('/user-api/tokens', { params: { kind } })
  return data.data ?? []
}

export async function createUserApiToken (token: UserApiTokenCreate): Promise<CreatedUserApiToken> {
  const { data } = await api.post<{ data: CreatedUserApiToken }>('/user-api/tokens', {
    kind: token.kind,
    name: token.name.trim(),
    permissions: token.permissions,
    expires_in: token.expires_in,
    ...(Array.isArray(token.projects) ? { projects: token.projects } : {}),
  })
  return data.data
}

export async function listUserApiProjects (): Promise<UserApiProject[]> {
  const { data } = await api.get<{ data: UserApiProject[] }>('/user-api/projects')
  return data.data ?? []
}

export async function updateUserApiTokenPermissions (id: number, permissions: string[] | null): Promise<UserApiToken> {
  const { data } = await api.put<{ data: UserApiToken }>(`/user-api/tokens/${id}/permissions`, { permissions })
  return data.data
}

/** `null` gives the token every project of the user, new ones too. */
export async function updateUserApiTokenProjects (id: number, projects: string[] | null): Promise<UserApiToken> {
  const { data } = await api.put<{ data: UserApiToken }>(`/user-api/tokens/${id}/projects`, { projects })
  return data.data
}

export async function revokeUserApiToken (id: number): Promise<UserApiToken> {
  const { data } = await api.put<{ data: UserApiToken }>(`/user-api/tokens/${id}/revoke`)
  return data.data
}

export async function deleteUserApiToken (id: number): Promise<{ id: number }> {
  const { data } = await api.delete<{ data: { id: number } }>(`/user-api/tokens/${id}`)
  return data.data
}

export async function listUserApiActivity (kind: UserApiKind, query: ActivityQuery): Promise<ActivityPage<UserApiActivity>> {
  const { data } = await api.get<ActivityPage<UserApiActivity>>('/user-api/activity', { params: { kind, ...activityParams(query) } })
  return data
}

export async function getUserApiRestCatalogue (): Promise<RestOperation[]> {
  const { data } = await api.get<{ data: UserApiRestOperation[] }>('/user-api/catalogue', { params: { kind: 'rest' } })
  return (data.data ?? []).map(row => restOperationOf(row))
}

export async function getUserApiMcpCatalogue (): Promise<McpCommand[]> {
  const { data } = await api.get<{ data: UserApiMcpTool[] }>('/user-api/catalogue', { params: { kind: 'mcp' } })
  return (data.data ?? []).map(row => mcpCommandOf(row))
}
