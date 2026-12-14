import type { ApiTokenStatus } from '@/entities/api-access/api-access'
import type { McpToken } from '@/entities/mcp/mcp.api'
import { tokenStatus } from '@/entities/api-access/api-access'

/** A token as the token routes and the UI tell it apart: its id, on its Engine when the list names one. */
export type McpTokenRef = Pick<McpToken, 'id' | 'engine_id'>

/** The key of a token row: its Engine and its id, or the id alone when the panel names no Engine. */
export function mcpTokenKey (token: McpTokenRef): string {
  return token.engine_id === null || token.engine_id === undefined ? String(token.id) : `${token.engine_id}:${token.id}`
}

/** The same token: the same id on the same Engine (an Engine only one of them names is taken as the same). */
export function sameMcpToken (a: McpTokenRef, b: McpTokenRef): boolean {
  return a.id === b.id && (a.engine_id === null || a.engine_id === undefined || b.engine_id === null || b.engine_id === undefined || a.engine_id === b.engine_id)
}

/**
 * A token's status: revoked, expired (`expires_at` passed: `/mcp` refuses it) or active. Legacy keyed it off
 * `revoked_at` only.
 */
export function mcpTokenStatus (token: Pick<McpToken, 'revoked_at' | 'expires_at'>, now: Date = new Date()): ApiTokenStatus {
  return tokenStatus({ revoked_at: token.revoked_at, expires_at: token.expires_at ?? null }, now)
}

/** Legacy `ConnectAi.vue` `hasActiveToken`: at least one token that is neither revoked nor expired. */
export function hasActiveToken (tokens: readonly McpToken[], now: Date = new Date()): boolean {
  return tokens.some(token => mcpTokenStatus(token, now) === 'active')
}
