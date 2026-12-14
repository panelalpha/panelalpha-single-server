import type { LocationQuery } from 'vue-router'
import type { ApiAccess, McpCommand, RestOperation } from '@/entities/api-access/api-access.api'
import type { ApiKind } from '@/entities/api-access/token-api'
import type { UserApiStatus } from '@/entities/user-api/user-api.api'
import { userApiRestUrl } from '@/entities/user-api/user-api.api'

// Pure logic of My Account's API tab on the user API (`ApiAccessPanel.vue`).

/** A tab of the panel: the tokens of a kind the user may use, then the activity log of those kinds. */
export type ApiAccessTab = ApiKind | 'activity'

/** The kinds on for the user, REST first. */
export function enabledKinds (status: UserApiStatus): ApiKind[] {
  return (['rest', 'mcp'] as const).filter(kind => status[kind].enabled)
}

/** REST tokens, MCP tokens (each only when on), and the activity log; nothing at all when neither is on. */
export function pageTabs (status: UserApiStatus): ApiAccessTab[] {
  const kinds = enabledKinds(status)
  return kinds.length === 0 ? [] : [...kinds, 'activity']
}

/** `?tokens=<name>` opens that tab when the panel has it, else the first (Community's token tabs read the same key). */
export function tabIndex (value: unknown, tabs: readonly ApiAccessTab[]): number {
  const name = Array.isArray(value) ? value[0] : value
  return Math.max(tabs.indexOf(name as ApiAccessTab), 0)
}

/** The query with the open tab (the first is the default: no `tokens`), the rest kept; `null` when the URL already says so. */
export function tabQuery (index: number, tabs: readonly ApiAccessTab[], query: LocationQuery): LocationQuery | null {
  const tab = index === 0 ? undefined : tabs[index]
  if (query.tokens === tab) {
    return null
  }
  const next = { ...query }
  if (tab) {
    next.tokens = tab
  } else {
    delete next.tokens
  }
  return next
}

/**
 * What the Community API pieces read, from the user's status and catalogue: the kinds on, what a token can be limited to (the user's
 * catalogue lists it always, so single items can be picked), and the address REST tokens call. A paid panel counts no active tokens.
 */
export function userApiAccess (status: UserApiStatus, catalog: { rest: RestOperation[], mcp: McpCommand[] }): ApiAccess {
  return {
    mcp: { enabled: status.mcp.enabled, active_tokens: 0 },
    rest: { catalog_available: true, enabled: status.rest.enabled, active_tokens: 0 },
    catalog,
    rest_base_url: userApiRestUrl(),
  }
}
