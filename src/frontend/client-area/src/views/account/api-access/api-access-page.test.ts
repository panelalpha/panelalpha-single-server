import { describe, expect, it, vi } from 'vitest'
import { enabledKinds, pageTabs, tabIndex, tabQuery, userApiAccess } from './api-access-page'

vi.mock('@/shared/api/client', () => ({ api: { defaults: { baseURL: 'https://panel.test/api' } } }))

const status = (rest: boolean, mcp: boolean) => ({ rest: { enabled: rest }, mcp: { enabled: mcp } })

describe('the tabs of the API page', () => {
  it('lists the REST tokens and the MCP tokens only when the user may use them, then the activity log', () => {
    expect(pageTabs(status(true, true))).toEqual(['rest', 'mcp', 'activity'])
    expect(pageTabs(status(true, false))).toEqual(['rest', 'activity'])
    expect(pageTabs(status(false, true))).toEqual(['mcp', 'activity'])
  })

  it('has no tab at all when the user may use neither', () => {
    expect(pageTabs(status(false, false))).toEqual([])
    expect(enabledKinds(status(false, false))).toEqual([])
  })

  it('opens the tab ?tokens= names when the panel has it, else the first', () => {
    const tabs = pageTabs(status(true, true))
    expect(tabIndex('mcp', tabs)).toBe(1)
    expect(tabIndex(['activity'], tabs)).toBe(2)
    expect(tabIndex('mcp', pageTabs(status(true, false)))).toBe(0)
    expect(tabIndex(undefined, tabs)).toBe(0)
    expect(tabIndex('rest', [])).toBe(0)
  })

  it('puts the open tab into the query beside My Account\'s own tab, the first one as no tokens, and keeps the rest', () => {
    const tabs = pageTabs(status(true, true))
    expect(tabQuery(1, tabs, { tab: 'api' })).toEqual({ tab: 'api', tokens: 'mcp' })
    expect(tabQuery(0, tabs, { tab: 'api', tokens: 'mcp' })).toEqual({ tab: 'api' })
    expect(tabQuery(2, tabs, { tokens: 'activity' })).toBeNull()
    expect(tabQuery(0, tabs, {})).toBeNull()
  })
})

describe('the tabs of the API page, the edges', () => {
  it('lists the kinds REST first, whatever order the status names them in', () => {
    expect(enabledKinds({ mcp: { enabled: true }, rest: { enabled: true } })).toEqual(['rest', 'mcp'])
  })

  it('opens the first tab for a ?tokens= that names nothing the panel has', () => {
    const tabs = pageTabs(status(true, true))
    expect(tabIndex('nope', tabs)).toBe(0)
    expect(tabIndex(['nope', 'mcp'], tabs)).toBe(0)
    expect(tabIndex([], tabs)).toBe(0)
    expect(tabIndex(null, tabs)).toBe(0)
    expect(tabIndex(2, tabs)).toBe(0)
  })

  it('writes no tab for an index the page does not have, and keeps a query already without one', () => {
    expect(tabQuery(5, pageTabs(status(true, true)), { page: '2' })).toBeNull()
    expect(tabQuery(0, [], {})).toBeNull()
    expect(tabQuery(1, pageTabs(status(false, true)), { tokens: 'mcp' })).toEqual({ tokens: 'activity' })
  })
})

describe('userApiAccess', () => {
  it('turns REST off and MCP on as the status says, with the catalogue as given', () => {
    const catalog = { rest: [], mcp: [{ name: 'project_list', toolset: 'projects', access: 'read' as const, deletes: false, project_scoped: true }] }
    expect(userApiAccess(status(false, true), catalog)).toMatchObject({ mcp: { enabled: true }, rest: { enabled: false, catalog_available: true }, catalog })
  })

  it('gives the API pieces the kinds on, the user\'s catalogue (always pickable) and the panel\'s /api', () => {
    const catalog = { rest: [], mcp: [] }
    expect(userApiAccess(status(true, false), catalog)).toEqual({
      mcp: { enabled: false, active_tokens: 0 },
      rest: { catalog_available: true, enabled: true, active_tokens: 0 },
      catalog,
      rest_base_url: 'https://panel.test/api',
    })
  })
})
