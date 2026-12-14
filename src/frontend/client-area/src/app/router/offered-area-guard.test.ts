import type { OfferedAreaRouteLike } from './offered-area-guard'
import type { HomeResponse } from '@/shared/session/session.api'
import { describe, expect, it } from 'vitest'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { resolveOfferedAreaRedirect } from './offered-area-guard'

function to (offeredArea: unknown[], path = '/my-account/api/docs', extra: Partial<OfferedAreaRouteLike> = {}): OfferedAreaRouteLike {
  return { path, query: {}, hash: '', matched: offeredArea.map(area => ({ meta: area === undefined ? {} : { offeredArea: area } })), ...extra }
}

function home (app: Record<string, unknown> | undefined, user: Record<string, unknown> | null = {}): HomeResponse {
  return { app, user } as HomeResponse
}

const PAID = { ...editionApp('single-server-pro'), community_panel: false }
const COMMUNITY = { ...editionApp('single-server-community'), community_panel: true }
const DEMO = editionApp('single-server-community', { upgrade: false })

describe('resolveOfferedAreaRedirect', () => {
  it('lets a page of no offered area through on every panel', () => {
    expect(resolveOfferedAreaRedirect(to([undefined]), home(COMMUNITY))).toBeUndefined()
    expect(resolveOfferedAreaRedirect(to([]), home(PAID, null))).toBeUndefined()
  })

  it('ignores a offeredArea value it does not know', () => {
    expect(resolveOfferedAreaRedirect(to(['billing-area']), home(COMMUNITY))).toBeUndefined()
    expect(resolveOfferedAreaRedirect(to([true]), home(COMMUNITY))).toBeUndefined()
  })

  it('decides nothing while /home, or its app, is unknown', () => {
    expect(resolveOfferedAreaRedirect(to(['api-access-rest']), null)).toBeUndefined()
    expect(resolveOfferedAreaRedirect(to(['api-access-rest']), undefined)).toBeUndefined()
    expect(resolveOfferedAreaRedirect(to(['api-access-rest']), home(undefined, { api_access: null }))).toBeUndefined()
  })

  describe('the REST reference of My Account\'s API tab (api-access-rest)', () => {
    it('lets a user in where /home offers the tab and its reference (account_api, api_reference), the Community owner too', () => {
      expect(resolveOfferedAreaRedirect(to(['api-access-rest']), home(editionApp('single-server-pro', { api_reference: true })))).toBeUndefined()
      expect(resolveOfferedAreaRedirect(to(['api-access-rest']), home(COMMUNITY))).toBeUndefined()
      expect(resolveOfferedAreaRedirect(to(['api-access-rest']), home(DEMO))).toBeUndefined()
    })

    it.each([
      ['the reference is off', { account_api: 'user' as const, api_reference: false }],
      ['the tab is off', { account_api: false as const, api_reference: true }],
      ['both are off', { account_api: false as const, api_reference: false }],
    ])('sends a signed-in user of a paid panel to My Projects where %s (PA-483)', (_case, overrides) => {
      expect(resolveOfferedAreaRedirect(to(['api-access-rest']), home(editionApp('multi-server-business', overrides)))).toEqual({ path: '/', replace: true })
      expect(resolveOfferedAreaRedirect(to(['api-access-rest']), home(editionApp('multi-server-business', overrides), null))).toMatchObject({ name: 'error', replace: true })
    })

    it('reads a /home without a capability map as nothing offered, whatever the user\'s api_access says', () => {
      expect(resolveOfferedAreaRedirect(to(['api-access-rest']), home({ edition: 'single-server-pro' }, { api_access: { rest: true, mcp: true } }))).toEqual({ path: '/', replace: true })
      expect(resolveOfferedAreaRedirect(to(['api-access-rest']), home({ edition: 'single-server-pro' }, null))).toMatchObject({ name: 'error' })
    })
  })

  it('lands on the not-found record under the same address, query and hash kept, in place of the visit', () => {
    const visit = to(['api-access-rest'], '/my-account/api/docs/', { query: { tab: 'rest' }, hash: '#auth' })
    expect(resolveOfferedAreaRedirect(visit, home(editionApp('single-server-pro', { account_api: false }), null))).toEqual({
      name: 'error',
      params: { pathMatch: ['my-account', 'api', 'docs'] },
      query: { tab: 'rest' },
      hash: '#auth',
      replace: true,
    })
  })

  it('lets a page in when any of its areas is offered (a parent and a child of different areas)', () => {
    const user = { reseller_settings: null }
    const reference = editionApp('single-server-pro', { api_reference: true })
    expect(resolveOfferedAreaRedirect(to(['reseller-area', 'api-access-rest']), home(reference, user))).toBeUndefined()
    expect(resolveOfferedAreaRedirect(to(['reseller-area', 'api-access-rest']), home(PAID, user))).toEqual({ path: '/', replace: true })
  })

  it('keeps the other areas\' rules: /sso-login by sso_login, the Reseller Area by reseller_area and the user\'s reseller settings', () => {
    expect(resolveOfferedAreaRedirect(to(['admin-area']), home(PAID, null))).toBeUndefined()
    expect(resolveOfferedAreaRedirect(to(['admin-area']), home(COMMUNITY))).toEqual({ path: '/', replace: true })
    expect(resolveOfferedAreaRedirect(to(['admin-area']), home(COMMUNITY, null))).toMatchObject({ name: 'error' })
    // `/sso-login` on a paid panel that turns it off: a signed-in user goes to My Projects.
    expect(resolveOfferedAreaRedirect(to(['admin-area']), home(editionApp('single-server-pro', { sso_login: false })))).toEqual({ path: '/', replace: true })
    expect(resolveOfferedAreaRedirect(to(['admin-area']), home(editionApp('single-server-pro', { sso_login: false }), null))).toMatchObject({ name: 'error' })
    expect(resolveOfferedAreaRedirect(to(['reseller-area']), home(PAID, { reseller_settings: {} }))).toBeUndefined()
    // A signed-in user without the Reseller Area: the projects, not the not-found page.
    expect(resolveOfferedAreaRedirect(to(['reseller-area']), home(PAID, { reseller_settings: null }))).toEqual({ path: '/', replace: true })
    expect(resolveOfferedAreaRedirect(to(['reseller-area']), home(PAID, null))).toBeUndefined()
    expect(resolveOfferedAreaRedirect(to(['reseller-area']), home(COMMUNITY, null))).toMatchObject({ name: 'error' })
    expect(resolveOfferedAreaRedirect(to(['reseller-area']), home(COMMUNITY, { reseller_settings: {} }))).toEqual({ path: '/', replace: true })
  })
})
