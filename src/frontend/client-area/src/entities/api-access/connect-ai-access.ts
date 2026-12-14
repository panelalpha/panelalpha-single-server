import type { ApiAccess } from '@/entities/api-access/api-access.api'
import { getTokenCommandChoice } from '@/entities/api-access/api-access.api'
import { getUserApiMcpCatalogue } from '@/entities/user-api/user-api.api'

/** What Connect AI's token dialog offers when the commands cannot be read: nothing to pick, so a new token gets every command. */
export function emptyConnectAiAccess (): ApiAccess {
  return {
    mcp: { enabled: true, active_tokens: 0 },
    rest: { catalog_available: false, enabled: false, active_tokens: 0 },
    catalog: { mcp: [], rest: [] },
    rest_base_url: '',
  }
}

/**
 * The commands Connect AI's token dialog offers: the owner's API settings where `/home` lets the user choose them from there
 * (`connect_ai.commands`, the Community panel), read at `GET /connect-ai/api-access` like every token dialog read,
 * else the MCP tools of the user API, the same the paid API page offers.
 */
export async function loadConnectAiAccess (ownerSettings: boolean): Promise<ApiAccess> {
  if (ownerSettings) {
    return getTokenCommandChoice()
  }
  return { ...emptyConnectAiAccess(), catalog: { mcp: await getUserApiMcpCatalogue(), rest: [] } }
}
