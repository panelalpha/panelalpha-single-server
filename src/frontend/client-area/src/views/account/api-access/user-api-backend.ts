import type { ActivityEntry, ActivityFilter, ActivityResult } from '@/views/account/settings/api/api-activity'
import type { ApiBackend } from '@/views/account/settings/api/api-backend'
import type { ApiKind } from '@/entities/api-access/token-api'
import type { UserApiActivity } from '@/entities/user-api/user-api.api'
import { accountApiLocation } from '@/views/account/api-access/api-access.routes'
import { activityQuery } from '@/views/account/settings/api/api-activity'
import { getUserApiDocs } from '@/views/account/settings/api/docs/api-docs.api'
import { userApiTokens } from '@/entities/api-access/token-api'
import { listUserApiActivity, listUserApiProjects } from '@/entities/user-api/user-api.api'

// The user API's backend of the API pieces (`ApiBackend`): the user's own tokens of `/api/user-api/*`,
// their activity, the reference of `<panel>/api`, and the texts that name no Engine.

/**
 * The Community texts that name the Engine or Connect AI's connected apps, and the user API's own: a paid panel's users call the
 * panel, which reaches the servers of their projects.
 */
const PAID_TEXTS: Readonly<Record<string, string>> = {
  'settings.api.rest.everythingNote': 'apiAccess.rest.everythingNote',
  'settings.api.mcp.everythingNote': 'apiAccess.mcp.everythingNote',
  'settings.api.mcp.activityNoneDesc': 'apiAccess.mcp.activityNoneDesc',
  'settings.api.docs.back': 'apiAccess.docs.back',
  'settings.api.docs.too-old.title': 'apiAccess.docs.too-old.title',
  'settings.api.docs.too-old.desc': 'apiAccess.docs.too-old.desc',
  'settings.api.docs.unreachable.title': 'apiAccess.docs.unreachable.title',
  'settings.api.docs.unreachable.desc': 'apiAccess.docs.unreachable.desc',
  'settings.api.docs.empty.title': 'apiAccess.docs.empty.title',
  'settings.api.docs.empty.desc': 'apiAccess.docs.empty.desc',
}

export function paidText (key: string): string {
  return PAID_TEXTS[key] ?? key
}

/** Server 0 is a call the panel answered across the user's servers (the project list): no server of its own. */
function serverOf (engineId: number | null): string | null {
  return engineId ? String(engineId) : null
}

/**
 * The paid log's rule for the Server column: more than one real server named. A call the panel answered itself (server 0, no server
 * here) is on none of them, so it and the calls of one server need no column to tell them apart.
 */
export function acrossNamedServers (entries: readonly ActivityEntry[]): boolean {
  return new Set(entries.map(entry => entry.server).filter(server => server !== null)).size > 1
}

/** One row of the log in the shape of Community's of the same kind: MCP has the tool and its error, REST the method, path and operation. */
export function userApiEntry (kind: ApiKind, row: UserApiActivity): ActivityEntry {
  const mcp = kind === 'mcp'
  return {
    id: row.id,
    token: row.token_id === null ? null : { type: 'token', id: row.token_id },
    tokenName: row.token_name,
    server: serverOf(row.engine_id),
    project: row.project,
    createdAt: row.created_at,
    tool: mcp ? row.operation : null,
    error: mcp ? row.error_message : null,
    method: mcp ? null : (row.method ?? '').toUpperCase() || null,
    path: mcp ? null : row.path,
    operation: mcp ? null : row.operation,
    status: String(row.status),
    durationMs: row.duration_ms,
  }
}

export async function listUserApiActivityEntries (kind: ApiKind, filter: ActivityFilter, page: number): Promise<ActivityResult> {
  const answer = await listUserApiActivity(kind, activityQuery(filter, page))
  return { entries: (answer.data ?? []).map(row => userApiEntry(kind, row)), lastPage: Math.max(answer.meta?.last_page ?? 1, 1) }
}

export const USER_API_BACKEND: ApiBackend = {
  tokens: { rest: userApiTokens('rest'), mcp: userApiTokens('mcp') },
  permissionField: { rest: 'permissions', mcp: 'permissions' },
  projects: listUserApiProjects,
  activity: listUserApiActivityEntries,
  acrossServers: acrossNamedServers,
  docs: {
    load: getUserApiDocs,
    back: accountApiLocation('rest'),
  },
  text: paidText,
}
