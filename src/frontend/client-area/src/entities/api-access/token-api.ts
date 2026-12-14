import type { ApiAccess } from '@/entities/api-access/api-access.api'
import type { McpToken } from '@/entities/mcp/mcp.api'
import type { UserApiProject, UserApiToken } from '@/entities/user-api/user-api.api'
import { commandItems, curlExample, examplePath, mcpAddExample, operationItems, type PickerItem } from '@/entities/api-access/api-access'
import { mcpTokenKey, sameMcpToken } from '@/entities/mcp/mcp-tokens'
import { mcpServerUrl } from '@/entities/mcp/mcp-url'
import { createToken, deleteToken, listTokens, revokeToken, updateTokenCommands, updateTokenProjects } from '@/entities/mcp/mcp.api'
import {
  createUserApiToken,
  deleteUserApiToken,
  listUserApiProjects,
  listUserApiTokens,
  revokeUserApiToken,
  updateUserApiTokenPermissions,
  updateUserApiTokenProjects,
} from '@/entities/user-api/user-api.api'

/** Which API a token is for: MCP commands or REST operations. */
export type ApiKind = 'mcp' | 'rest'

/**
 * A token of either kind as the API page shows it; `permissions` are its MCP commands or REST operations, `null` everything allowed.
 * `projects` are the Engine usernames of the projects it is limited to, `null` every project.
 * An MCP token is its id on its Engine (`engine_id`, when the list names it): two Engines may number a token alike.
 */
export interface AccessToken {
  id: number
  engine_id?: number | null
  name: string
  permissions: string[] | null
  projects: string[] | null
  /** Made by an AI app's OAuth approval: its projects are the consent page's, not changed here. */
  oauth?: boolean
  last_used_at: string | null
  expires_at: string | null
  revoked_at: string | null
  created_at: string
}

export interface CreatedAccessToken extends AccessToken {
  plain_text_token: string
}

export interface AccessTokenCreate {
  name: string
  permissions: string[] | null
  expires_in: string | null
  projects: string[] | null
}

/**
 * The token routes of one kind: Connect AI's `/mcp-tokens`, or the user API's `/user-api/tokens`. `engineId` is the token's Engine as
 * the list names it (Connect AI; the other kinds have none).
 */
export interface TokenApi {
  list: () => Promise<AccessToken[]>
  create: (token: AccessTokenCreate) => Promise<CreatedAccessToken>
  updatePermissions: (id: number, permissions: string[] | null, engineId?: number | null) => Promise<AccessToken>
  updateProjects: (id: number, projects: string[] | null, engineId?: number | null) => Promise<AccessToken>
  revoke: (id: number, engineId?: number | null) => Promise<void>
  remove: (id: number, engineId?: number | null) => Promise<void>
}

/** The key of a token row: its Engine and its id, or the id alone (a REST token, an older panel). */
export function tokenKey (token: Pick<AccessToken, 'id' | 'engine_id'>): string {
  return mcpTokenKey(token)
}

/** The same token: the same id on the same Engine (an Engine only one of them names is taken as the same). */
export function sameToken (a: Pick<AccessToken, 'id' | 'engine_id'>, b: Pick<AccessToken, 'id' | 'engine_id'>): boolean {
  return sameMcpToken(a, b)
}

export function fromMcpToken (token: McpToken): AccessToken {
  return {
    id: token.id,
    ...(token.engine_id === null || token.engine_id === undefined ? {} : { engine_id: token.engine_id }),
    name: token.name,
    permissions: token.commands ?? null,
    projects: token.projects ?? null,
    ...(token.oauth ? { oauth: true } : {}),
    last_used_at: token.last_used_at,
    expires_at: token.expires_at ?? null,
    revoked_at: token.revoked_at,
    created_at: token.created_at,
  }
}

/** Connect AI's MCP tokens; `commands` is left out for everything allowed, as Connect AI always did. */
export const CONNECT_AI_TOKENS: TokenApi = {
  list: async () => (await listTokens()).map(token => fromMcpToken(token)),
  create: async ({ name, permissions, expires_in, projects }) => {
    const token = await createToken(name, permissions ?? undefined, expires_in, projects)
    return { ...fromMcpToken(token), plain_text_token: token.plain_text_token }
  },
  updatePermissions: async (id, permissions, engineId) => fromMcpToken(await updateTokenCommands(id, permissions, engineId)),
  updateProjects: async (id, projects, engineId) => fromMcpToken(await updateTokenProjects(id, projects, engineId)),
  revoke: async (id, engineId) => revokeToken(id, engineId),
  remove: async (id, engineId) => deleteToken(id, engineId),
}

export function restCatalog (access: ApiAccess): PickerItem[] {
  return operationItems(access.catalog.rest)
}

/** Whether single items can be picked: not for REST on an Engine that cannot list its operations. */
export function pickable (kind: ApiKind, access: ApiAccess): boolean {
  return kind === 'mcp' || access.rest.catalog_available
}

/** The address the tokens of this kind call: the panel's `/mcp`, or the REST base URL. */
export function serverUrl (kind: ApiKind, access: ApiAccess): string {
  return kind === 'mcp' ? mcpServerUrl() : access.rest_base_url
}

/** What a token may be given: the Engine's whole catalogue; a Connect AI token reaches projects, so MCP offers the project commands. */
export function offeredItems (kind: ApiKind, access: ApiAccess): PickerItem[] {
  if (kind === 'mcp') {
    return commandItems(access.catalog.mcp.filter(command => command.project_scoped))
  }
  return restCatalog(access)
}

/** How to use a new token: Claude Code's `claude mcp add` for MCP, a curl for REST. */
export function tokenExample (kind: ApiKind, access: ApiAccess, token: CreatedAccessToken): string {
  if (kind === 'mcp') {
    return mcpAddExample(serverUrl(kind, access), token.plain_text_token)
  }
  return curlExample(access.rest_base_url, token.plain_text_token, examplePath(token.permissions, access.catalog.rest))
}

/** The token as the API pieces show it; its kind is the tab it is listed in. */
export function accessTokenOf (token: UserApiToken): AccessToken {
  return {
    id: token.id,
    name: token.name,
    permissions: token.permissions ?? null,
    projects: token.projects ?? null,
    ...(token.oauth ? { oauth: true } : {}),
    last_used_at: token.last_used_at,
    expires_at: token.expires_at,
    revoked_at: token.revoked_at,
    created_at: token.created_at,
  }
}

export function userApiTokens (kind: ApiKind): TokenApi {
  return {
    list: async () => (await listUserApiTokens(kind)).map(token => accessTokenOf(token)),
    create: async ({ name, permissions, expires_in, projects }) => {
      const token = await createUserApiToken({ kind, name, permissions, expires_in, projects })
      return { ...accessTokenOf(token), plain_text_token: token.plain_text_token }
    },
    updatePermissions: async (id, permissions) => accessTokenOf(await updateUserApiTokenPermissions(id, permissions)),
    updateProjects: async (id, projects) => accessTokenOf(await updateUserApiTokenProjects(id, projects)),
    revoke: async id => {
      await revokeUserApiToken(id)
    },
    remove: async id => {
      await deleteUserApiToken(id)
    },
  }
}

/** Whether a token's projects can be changed: not an Engine token made before (its Engine holds its reach) nor an OAuth app's key. */
export function projectsEditable (token: Pick<AccessToken, 'engine_id' | 'oauth'>): boolean {
  return (token.engine_id === null || token.engine_id === undefined) && token.oauth !== true
}

/** What the token dialog reads and writes for one kind: its token routes, the field a 422 names the permissions by, the projects. */
export interface TokenDialogApi {
  tokens: TokenApi
  permissionField: string
  projects: () => Promise<UserApiProject[]>
}

/** Connect AI's: its MCP tokens (`/mcp-tokens`, every edition) and the projects of the user API. */
export const CONNECT_AI_TOKEN_DIALOG: TokenDialogApi = {
  tokens: CONNECT_AI_TOKENS,
  permissionField: 'commands',
  projects: listUserApiProjects,
}
