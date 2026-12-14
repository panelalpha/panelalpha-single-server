import type { Translate } from '@/shared/i18n/translate'
import type { StatusLabelStatus } from '@/shared/ui/status-label/status-label'
import type { ActivityQuery, ApiAccess } from '@/entities/api-access/api-access.api'
import type { AccessToken, ApiKind } from '@/entities/api-access/token-api'
import type { McpTokenActivity } from '@/entities/mcp/mcp.api'
import { humanise, operationLabelKey, riskGroup, riskStatus, toolLabelKey } from '@/entities/api-access/risk-groups'
import { sameToken } from '@/entities/api-access/token-api'
import { listTokenActivity } from '@/entities/mcp/mcp.api'

/**
 * Who made a call: a token as its list names it; `grant` is an OAuth connection (Connect AI's MCP log only).
 * An MCP token or connection is on the Engine its call went to (`engine_id`; none on an older row or a REST call).
 */
export interface TokenRef {
  type: 'token' | 'grant'
  id: number
  engine_id?: number | null
}

/** One row of the activity log of either kind; the fields of the other kind are `null`. */
export interface ActivityEntry {
  id: number
  token: TokenRef | null
  tokenName: string
  server: string | null
  project: string | null
  createdAt: string
  tool: string | null
  error: string | null
  method: string | null
  path: string | null
  operation: string | null
  status: string
  durationMs: number | null
}

export interface ActivityResult {
  entries: ActivityEntry[]
  lastPage: number
}

export type ActivityColumn = 'time' | 'token' | 'server' | 'tool' | 'project' | 'status' | 'error' | 'method' | 'path' | 'operation' | 'duration'

/**
 * The filter value: every call, or the calls of one listed token (an OAuth connection is listed as one too), `@` its Engine when
 * known (two Engines may number a token alike).
 */
export type ActivityFilter = 'all' | `token:${number}` | `token:${number}@${number}`

export interface ActivityFilterOption {
  value: ActivityFilter
  title: string
}

export const ACTIVITY_COLUMNS: Record<ApiKind, readonly ActivityColumn[]> = {
  mcp: ['time', 'token', 'tool', 'project', 'status', 'error'],
  rest: ['time', 'token', 'method', 'path', 'operation', 'status', 'duration'],
}

function serverOf (engineId: number | string | null): string | null {
  return engineId === null || engineId === undefined ? null : String(engineId)
}

/** The Engine of an MCP call as a number; none when the row names none. */
function engineOf (engineId: number | string | null): number | null {
  const engine = engineId === null || engineId === undefined ? Number.NaN : Number(engineId)
  return Number.isInteger(engine) ? engine : null
}

/** An Engine token's call goes to the token's own Engine, so the row's Engine is the token's; a key is on no Engine. */
export function mcpEntry (row: McpTokenActivity): ActivityEntry {
  const engine = row.token_type === 'user_token' ? null : engineOf(row.engine_id)
  return {
    id: row.id,
    token: row.token_id === null
      ? null
      : { type: row.token_type === 'oauth_grant' ? 'grant' : 'token', id: row.token_id, ...(engine === null ? {} : { engine_id: engine }) },
    tokenName: row.token_name,
    server: serverOf(row.engine_id),
    project: row.project,
    createdAt: row.created_at,
    tool: row.tool,
    error: row.error_message,
    method: null,
    path: null,
    operation: null,
    status: row.status,
    durationMs: row.duration_ms,
  }
}

export function filterOf (ref: Pick<TokenRef, 'id' | 'engine_id'>): ActivityFilter {
  return ref.engine_id === null || ref.engine_id === undefined ? `token:${ref.id}` : `token:${ref.id}@${ref.engine_id}`
}

/** The query of one page: every call, or `token_ids` with the one listed id (and `engine_id`, its Engine, when known). */
export function activityQuery (filter: ActivityFilter, page: number): ActivityQuery {
  if (filter === 'all') {
    return { page }
  }
  const [id, engine] = filter.slice('token:'.length).split('@')
  return engine === undefined ? { page, token_ids: [Number(id)] } : { page, token_ids: [Number(id)], engine_id: Number(engine) }
}

/** One page of the Connect AI tokens' MCP calls, newest first. */
export async function listActivity (filter: ActivityFilter, page: number): Promise<ActivityResult> {
  const answer = await listTokenActivity(activityQuery(filter, page))
  return { entries: (answer.data ?? []).map(row => mcpEntry(row)), lastPage: Math.max(answer.meta?.last_page ?? 1, 1) }
}

/** Community's rule for the Server column: the rows went to more than one server, a row of none (`null`) counted as one of its own. */
export function acrossServers (entries: readonly ActivityEntry[]): boolean {
  return new Set(entries.map(entry => entry.server)).size > 1
}

/** The columns of a kind; a Server column after Token once the rows went to more than one server (`across`, Community's by default). */
export function activityColumns (
  kind: ApiKind,
  entries: readonly ActivityEntry[],
  across: (entries: readonly ActivityEntry[]) => boolean = acrossServers,
): ActivityColumn[] {
  const columns = [...ACTIVITY_COLUMNS[kind]]
  if (across(entries)) {
    columns.splice(columns.indexOf('token') + 1, 0, 'server')
  }
  return columns
}

/** The token of a row as the filter and the table name it: a listed token by its name, else an OAuth connection or a deleted token, marked. */
export function entryTokenLabel (entry: Pick<ActivityEntry, 'token' | 'tokenName'>, tokens: readonly AccessToken[], t: Translate): string {
  const caller = entry.token
  if (caller && tokens.some(token => sameToken(token, caller))) {
    return entry.tokenName
  }
  if (caller?.type === 'grant') {
    return t('settings.api.activity.connection', { name: entry.tokenName })
  }
  return t('settings.api.activity.deletedToken', { name: entry.tokenName })
}

/** `seen` with the tokens and connections of `entries` added (the latest name wins). */
export function rememberTokens (seen: ReadonlyMap<ActivityFilter, ActivityEntry>, entries: readonly ActivityEntry[]): Map<ActivityFilter, ActivityEntry> {
  const next = new Map(seen)
  for (const entry of entries) {
    if (entry.token && !next.has(filterOf(entry.token))) {
      next.set(filterOf(entry.token), entry)
    }
  }
  return next
}

/** "All tokens", the tab's tokens by name, then the deleted tokens and OAuth connections seen in the log. */
export function filterOptions (tokens: readonly AccessToken[], seen: ReadonlyMap<ActivityFilter, ActivityEntry>, t: Translate): ActivityFilterOption[] {
  // eslint-disable-next-line unicorn/no-array-sort -- `toSorted` is not in the app tsconfig lib (es2022); the spread is already a copy
  const listed = [...tokens].sort((a, b) => a.name.localeCompare(b.name)).map(token => ({ value: filterOf(token), title: token.name }))
  const known = new Set<string>(listed.map(option => option.value))
  // A listed token's calls are its own: by its Engine and id, or by the id where the list or the row names no Engine.
  const others = [...seen.entries()]
    .filter(([value, entry]) => !known.has(value) && !tokens.some(token => entry.token !== null && sameToken(token, entry.token)))
    .map(([value, entry]) => ({ value, title: entryTokenLabel(entry, tokens, t) }))
  return [{ value: 'all', title: t('settings.api.activity.allTokens') }, ...listed, ...others]
}

/** MCP: success or error; REST: the HTTP status class. */
export function statusColor (kind: ApiKind, status: string): StatusLabelStatus {
  if (kind === 'mcp') {
    return status === 'success' ? 'success' : 'error'
  }
  const code = Number(status)
  if (code < 300) {
    return 'success'
  }
  if (code < 400) {
    return 'info'
  }
  return code < 500 ? 'warning' : 'error'
}

/** The colour of an HTTP method, the same as its risk group in the pickers. */
export function methodColor (method: string): StatusLabelStatus {
  return riskStatus(riskGroup({ name: '', method, access: 'write', deletes: false }))
}

/** The MCP status translated; a REST status is its code. */
export function statusLabel (kind: ApiKind, status: string, t: Translate): string {
  return kind === 'mcp' ? t(`settings.api.activity.status.${status === 'success' ? 'success' : 'error'}`) : status
}

/** The translated label of an MCP tool, else the Engine's summary, else the humanised name. */
export function toolLabel (tool: string, access: ApiAccess, t: Translate): string {
  const summary = access.catalog.mcp.find(command => command.name === tool)?.summary?.trim()
  return t(toolLabelKey(tool), { defaultValue: summary || humanise(tool) })
}

/** The translated label of a REST operation key, else the Engine's summary, else the humanised key. */
export function operationLabel (operation: string, access: ApiAccess, t: Translate): string {
  const summary = access.catalog.rest.find(row => row.key === operation)?.summary?.trim()
  return t(operationLabelKey(operation), { defaultValue: summary || humanise(operation) })
}

/** The label of a REST call's operation; a call the panel matched to no operation shows its method and path. */
export function entryOperation (entry: Pick<ActivityEntry, 'operation' | 'method' | 'path'>, access: ApiAccess, t: Translate): string {
  if (entry.operation) {
    return operationLabel(entry.operation, access, t)
  }
  return [entry.method, entry.path].filter(Boolean).join(' ')
}

export function formatDuration (ms: number | null): string {
  if (ms === null || ms === undefined) {
    return '—'
  }
  return ms < 1000 ? `${Math.round(ms)} ms` : `${(ms / 1000).toFixed(1)} s`
}
