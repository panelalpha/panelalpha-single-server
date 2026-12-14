import type { Translate } from '@/shared/i18n/translate'
import type { LocationQuery } from 'vue-router'
import type { ApiAccess, ApiAccessUpdate } from '@/entities/api-access/api-access.api'
import type { AccessToken, ApiKind } from '@/entities/api-access/token-api'

/** Whether the panel serves this kind of API: off, every call with its tokens is refused. */
export function enabledOf (kind: ApiKind, access: ApiAccess): boolean {
  return kind === 'mcp' ? access.mcp.enabled : access.rest.enabled
}

/** The PUT body of the switch of one kind. */
export function enabledUpdate (kind: ApiKind, on: boolean): ApiAccessUpdate {
  return kind === 'mcp' ? { mcp_enabled: on } : { rest_enabled: on }
}

/** "All allowed" for `null`, else how many commands or operations the token may use. */
export function tokenPermissions (kind: ApiKind, token: AccessToken, t: Translate): string {
  return token.permissions === null ? t('settings.api.tokens.allAllowed') : t(`settings.api.${kind}.count`, { count: token.permissions.length })
}

/** "All projects" for `null`, else the projects the token is limited to. */
export function tokenProjects (token: Pick<AccessToken, 'projects'>, t: Translate): string {
  if (token.projects === null) {
    return t('settings.api.tokens.allProjects')
  }
  return token.projects.length > 0 ? token.projects.join(', ') : t('settings.api.tokens.noProjects')
}

/** Sorted by name, the revoked ones last. */
export function sortTokens<T extends Pick<AccessToken, 'name' | 'revoked_at'>> (tokens: readonly T[]): T[] {
  // eslint-disable-next-line unicorn/no-array-sort -- `toSorted` is not in the app tsconfig lib (es2022); the spread is already a copy
  return [...tokens].sort((a, b) => Number(Boolean(a.revoked_at)) - Number(Boolean(b.revoked_at)) || a.name.localeCompare(b.name))
}

/** The token tabs of the page, MCP first. */
export const TOKEN_TABS = ['mcp', 'rest'] as const

export type TokenTab = typeof TOKEN_TABS[number]

/** `?tokens=rest` opens the REST tokens; anything else opens MCP. */
export function tokenTab (value: unknown): TokenTab {
  const name = Array.isArray(value) ? value[0] : value
  return name === 'rest' ? 'rest' : 'mcp'
}

/** The query with the open token tab (MCP is the default: no `tokens`), the rest kept; `null` when the URL already says so. */
export function tokenTabQuery (tab: TokenTab, query: LocationQuery): LocationQuery | null {
  const value = tab === 'mcp' ? undefined : tab
  if (query.tokens === value) {
    return null
  }
  const next = { ...query }
  if (value) {
    next.tokens = value
  } else {
    delete next.tokens
  }
  return next
}
