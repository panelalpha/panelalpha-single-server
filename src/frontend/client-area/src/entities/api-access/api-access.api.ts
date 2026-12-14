import { api } from '@/shared/api/client'

/** How far a tool or an operation reaches: `secret` is a read that hands out a credential. */
export type ApiAccessLevel = 'read' | 'write' | 'secret'

/** One MCP command of the Engine (`GET /mcp-tokens/commands`); `method` and `summary` are absent on an older Engine. */
export interface McpCommand {
  name: string
  toolset: string
  access: ApiAccessLevel
  deletes: boolean
  project_scoped: boolean
  method?: string | null
  summary?: string | null
}

/** One REST operation a key can be limited to (the user API's: the panel's own, `panel`, and the Engine's); `key` is `<METHOD> <path>`. */
export interface RestOperation {
  key: string
  group: string
  method: string
  path: string
  access: ApiAccessLevel
  deletes: boolean
  project_scoped: boolean
  summary?: string | null
}

/**
 * The API switches of the Community panel and the Engine's catalogue every token picks from.
 * `enabled` false: the panel's `/mcp` or REST proxy refuses every call; `active_tokens` counts the tokens neither revoked nor expired.
 */
export interface ApiAccess {
  mcp: { enabled: boolean, active_tokens: number }
  rest: { catalog_available: boolean, enabled: boolean, active_tokens: number }
  catalog: { mcp: McpCommand[], rest: RestOperation[] }
  rest_base_url: string
}

/** What `PUT /community/api-access` takes: only the fields that change, a field left out stays as it is. */
export interface ApiAccessUpdate {
  rest_enabled?: boolean
  mcp_enabled?: boolean
}

/** The page envelope of the panel's activity logs, newest first, 20 a page. */
export interface ActivityPage<T> {
  data: T[]
  meta: { current_page: number, last_page: number, per_page: number, total: number }
}

/** Which calls to list: `token_ids` are the ids the token list answers (an OAuth connection is listed too); none is every call. */
export interface ActivityQuery {
  page: number
  token_ids?: number[]
  /** The Engine the MCP `token_ids` are on (Multi numbers each Engine's tokens apart). */
  engine_id?: number
}

/** The query params of an activity page: an empty id list is left out, and the Engine with it. */
export function activityParams (query: ActivityQuery): Record<string, unknown> {
  const params: Record<string, unknown> = { page: query.page }
  if (query.token_ids?.length) {
    params.token_ids = query.token_ids
    if (query.engine_id !== undefined) {
      params.engine_id = query.engine_id
    }
  }
  return params
}

export async function getApiAccess (): Promise<ApiAccess> {
  const { data } = await api.get<ApiAccess>('/community/api-access')
  return data
}

/**
 * Connect AI's token dialog reads the commands at the address every edition serves (`GET /connect-ai/api-access`):
 * `/community/*` is the Community panel's own and answers 404 on a paid edition.
 */
export async function getTokenCommandChoice (): Promise<ApiAccess> {
  const { data } = await api.get<ApiAccess>('/connect-ai/api-access')
  return data
}

export async function updateApiAccess (update: ApiAccessUpdate): Promise<ApiAccess> {
  const body: ApiAccessUpdate = {}
  if (update.rest_enabled !== undefined) {
    body.rest_enabled = update.rest_enabled
  }
  if (update.mcp_enabled !== undefined) {
    body.mcp_enabled = update.mcp_enabled
  }
  const { data } = await api.put<ApiAccess>('/community/api-access', body)
  return data
}
