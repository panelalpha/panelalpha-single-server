import { describe, expect, it, vi } from 'vitest'
import { accessFixture, accessTokenFixture } from '@/entities/api-access/api-access.fixtures'
import { offeredItems, pickable, restCatalog, serverUrl, tokenExample } from '@/entities/api-access/token-api'
import {
  enabledOf,
  enabledUpdate,
  sortTokens,
  tokenPermissions,
  tokenProjects,
  tokenTab,
  tokenTabQuery,
} from './api-settings'

vi.mock('@/entities/mcp/mcp-url', () => ({ mcpServerUrl: () => 'https://panel.test/mcp' }))

const t = (key: string, options?: Record<string, unknown>) => (options ? `${key}:${JSON.stringify(options)}` : key)

describe('api-settings without a ceiling', () => {
  it('keeps no global allowed list to start from, send or compare', async () => {
    const apiSettings = await import('./api-settings')
    for (const name of ['ceilingList', 'ceilingUpdate', 'ceilingValue', 'ceilingChanged', 'allowedOf', 'catalogOf', 'mcpCatalog']) {
      expect({ name, exported: name in apiSettings }).toEqual({ name, exported: false })
    }
  })

  it('picks single REST operations only on an Engine that lists them; MCP commands always', () => {
    const access = accessFixture({ rest: { catalog_available: false }, catalog: { mcp: accessFixture().catalog.mcp, rest: [] } })
    expect(pickable('rest', access)).toBe(false)
    expect(pickable('mcp', access)).toBe(true)
    expect(pickable('rest', accessFixture())).toBe(true)
  })

  it('sends only a switch to the panel, never a list', () => {
    expect(enabledUpdate('mcp', false)).toEqual({ mcp_enabled: false })
    expect(enabledUpdate('rest', true)).toEqual({ rest_enabled: true })
    expect(Object.keys({ ...enabledUpdate('mcp', true), ...enabledUpdate('rest', true) }).some(key => key.endsWith('_allowed'))).toBe(false)
  })
})

describe('api-settings kinds', () => {
  it('reads and sends the switch of each kind', () => {
    const access = accessFixture({ mcp: { enabled: false } })
    expect(enabledOf('mcp', access)).toBe(false)
    expect(enabledOf('rest', access)).toBe(true)
    expect(enabledUpdate('mcp', true)).toEqual({ mcp_enabled: true })
    expect(enabledUpdate('rest', false)).toEqual({ rest_enabled: false })
  })

  it('calls the panel\'s /mcp for MCP and the REST base URL for REST', () => {
    expect(serverUrl('mcp', accessFixture())).toBe('https://panel.test/mcp')
    expect(serverUrl('rest', accessFixture())).toBe('https://panel.test/api')
  })

  it('offers every project command and every operation of the Engine\'s catalogue', () => {
    expect(offeredItems('mcp', accessFixture()).map(item => item.key)).toEqual(['project_list', 'project_delete'])
    expect(offeredItems('rest', accessFixture()).map(item => item.key)).toEqual(['GET /projects', 'DELETE /projects/{id}', 'GET /domains'])
    expect(offeredItems('rest', accessFixture()).map(item => item.key)).toEqual(restCatalog(accessFixture()).map(item => item.key))
  })

  it('shows how to use a new token: claude mcp add for MCP, a curl for REST', () => {
    const created = { ...accessTokenFixture({ permissions: ['GET /domains'] }), plain_text_token: 'tok' }
    expect(tokenExample('mcp', accessFixture(), created)).toBe('claude mcp add --transport http panelalpha https://panel.test/mcp --header "Authorization: Bearer tok"')
    expect(tokenExample('rest', accessFixture(), created)).toBe('curl -H "Authorization: Bearer tok" https://panel.test/api/domains')
  })
})

describe('api-settings tokens', () => {
  it('names the permissions of a token: all allowed, or the count of its kind', () => {
    expect(tokenPermissions('rest', accessTokenFixture(), t)).toBe('settings.api.tokens.allAllowed')
    expect(tokenPermissions('rest', accessTokenFixture({ permissions: ['GET /projects'] }), t)).toBe('settings.api.rest.count:{"count":1}')
    expect(tokenPermissions('mcp', accessTokenFixture({ permissions: ['a', 'b'] }), t)).toBe('settings.api.mcp.count:{"count":2}')
  })

  it('names the projects a token reaches: all of them for no limit, else the ones it is limited to', () => {
    expect(tokenProjects(accessTokenFixture(), t)).toBe('settings.api.tokens.allProjects')
    expect(tokenProjects(accessTokenFixture({ projects: ['shop', 'blog'] }), t)).toBe('shop, blog')
    expect(tokenProjects(accessTokenFixture({ projects: [] }), t)).toBe('settings.api.tokens.noProjects')
  })

  it('sorts by name with the revoked ones last', () => {
    const tokens = [
      accessTokenFixture({ id: 1, name: 'b' }),
      accessTokenFixture({ id: 2, name: 'a', revoked_at: '2026-11-02T00:00:00Z' }),
      accessTokenFixture({ id: 3, name: 'c' }),
    ]
    expect(sortTokens(tokens).map(token => token.id)).toEqual([1, 3, 2])
  })
})

describe('api-settings token tabs', () => {
  it('opens REST for ?tokens=rest and MCP for anything else', () => {
    expect(tokenTab('rest')).toBe('rest')
    expect(tokenTab(['rest'])).toBe('rest')
    expect(tokenTab('mcp')).toBe('mcp')
    expect(tokenTab('nope')).toBe('mcp')
    expect(tokenTab(undefined)).toBe('mcp')
  })

  it('puts the open token tab into the query, MCP as no `tokens`, the rest kept', () => {
    expect(tokenTabQuery('rest', { tab: 'api' })).toEqual({ tab: 'api', tokens: 'rest' })
    expect(tokenTabQuery('mcp', { tab: 'api', tokens: 'rest' })).toEqual({ tab: 'api' })
    expect(tokenTabQuery('rest', { tab: 'api', tokens: 'rest' })).toBeNull()
    expect(tokenTabQuery('mcp', { tab: 'api' })).toBeNull()
  })
})
