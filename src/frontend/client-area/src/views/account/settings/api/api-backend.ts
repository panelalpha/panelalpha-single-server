import type { ActivityEntry, ActivityFilter, ActivityResult } from './api-activity'
import type { OpenApiDocument } from './docs/api-docs.api'
import type { InjectionKey } from 'vue'
import type { RouteLocationRaw } from 'vue-router'
import type { ApiKind, TokenApi } from '@/entities/api-access/token-api'
import type { UserApiProject } from '@/entities/user-api/user-api.api'
import { inject } from 'vue'
import { accountApiLocation } from '@/views/account/api-access/api-access.routes'
import { listUserApiActivityEntries } from '@/views/account/api-access/user-api-backend'
import { CONNECT_AI_TOKENS, userApiTokens } from '@/entities/api-access/token-api'
import { listUserApiProjects } from '@/entities/user-api/user-api.api'
import { acrossServers, listActivity } from './api-activity'
import { getUserApiDocs } from './docs/api-docs.api'

/**
 * Where the API pieces (the token tabs, their modals, the activity log, the REST reference) read and write: the panel owner's keys of
 * My Account's API tab (the default) or the user API's, which `ApiAccessPanel` provides (`provide(API_BACKEND, …)`).
 */
export interface ApiBackend {
  /** The token routes of each kind. */
  tokens: Record<ApiKind, TokenApi>
  /** The field a 422 names a token's permissions by, for each kind. */
  permissionField: Record<ApiKind, string>
  /** The projects a new token of either kind may be limited to. */
  projects: () => Promise<UserApiProject[]>
  /** One page of the activity log of a kind, newest first. */
  activity: (kind: ApiKind, filter: ActivityFilter, page: number) => Promise<ActivityResult>
  /** Whether the rows of one page went to more than one server, which adds the log's Server column. */
  acrossServers: (entries: readonly ActivityEntry[]) => boolean
  /** The REST reference: its OpenAPI document and the way back from its page. */
  docs: {
    load: () => Promise<OpenApiDocument>
    back: RouteLocationRaw
  }
  /** The text key shown in place of a Community one (a paid panel's users know no Engine); the same key when there is none. */
  text: (key: string) => string
}

/**
 * The Community panel's: REST is the user API (the owner's own keys of `/api/user-api/*`, their calls to `<panel>/api` and its
 * reference), MCP still Connect AI's tokens.
 */
export const COMMUNITY_API_BACKEND: ApiBackend = {
  tokens: { mcp: CONNECT_AI_TOKENS, rest: userApiTokens('rest') },
  permissionField: { mcp: 'commands', rest: 'permissions' },
  projects: listUserApiProjects,
  activity: async (kind, filter, page) => kind === 'rest' ? listUserApiActivityEntries(kind, filter, page) : listActivity(filter, page),
  acrossServers,
  docs: {
    load: getUserApiDocs,
    back: accountApiLocation('rest'),
  },
  text: key => key,
}

export const API_BACKEND: InjectionKey<ApiBackend> = Symbol('api-backend')

/** The backend the page provides, else the Community panel's. Call it in `setup`. */
export function useApiBackend (): ApiBackend {
  return inject(API_BACKEND, COMMUNITY_API_BACKEND)
}
