import type { HomeResponse } from '@/shared/session/session.api'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { router, routes } from '@/app/router'
import { resolveAuthGuardRedirect } from '@/app/router/auth-guard'
import { resolveOfferedAreaRedirect } from '@/app/router/offered-area-guard'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { ACCOUNT_API_DOCS_ROUTE, accountApiLocation, apiAccessRoutes } from './api-access.routes'

const DOCS = '/my-account/api/docs'

function visited (path: string) {
  const built = createRouter({ history: createMemoryHistory(), routes })
  const resolved = built.resolve(path)
  return { path, query: {}, hash: '', fullPath: path, matched: resolved.matched.map(record => ({ meta: record.meta as Record<string, unknown> })) }
}

function home (app: Record<string, unknown>, user: Record<string, unknown> | null = {}): HomeResponse {
  return { app, user } as HomeResponse
}

/** A client whose API access /home turns into My Account's API tab and its REST reference: both, the tab alone, or neither. */
const REST = { community_panel: false, ...editionApp('single-server-pro', { account_api: 'user', api_reference: true }), single_server: { active: true } }
const NO_REFERENCE = { community_panel: false, ...editionApp('multi-server-business', { account_api: 'user', api_reference: false }) }
const NEITHER = { community_panel: false, ...editionApp('single-server-pro', { account_api: false, api_reference: false }), single_server: { active: true } }
const COMMUNITY = { ...editionApp('single-server-community'), community_panel: true, single_server: { active: true } }

describe('api-access routes', () => {
  it('registers the REST reference under My Account, signed in, with the navbar, lazily, and the old API page addresses as redirects', () => {
    expect(apiAccessRoutes.map(route => [route.path, route.name, route.meta?.offeredArea])).toEqual([
      [DOCS, ACCOUNT_API_DOCS_ROUTE, 'api-access-rest'],
      ['/developer', undefined, undefined],
      ['/developer/docs', undefined, undefined],
    ])
    expect(apiAccessRoutes[0]!.meta).toMatchObject({ requiresAuth: true, displayNavbar: true, title: 'api-access' })
    expect(typeof apiAccessRoutes[0]!.component).toBe('function')
  })

  it('opens the API tab of My Account, on the list a link names', () => {
    expect(accountApiLocation()).toEqual({ name: 'my-account', query: { tab: 'api' } })
    expect(accountApiLocation('rest')).toEqual({ name: 'my-account', query: { tab: 'api', tokens: 'rest' } })
    expect(accountApiLocation(['activity'])).toEqual({ name: 'my-account', query: { tab: 'api', tokens: 'activity' } })
    expect(accountApiLocation('nope')).toEqual({ name: 'my-account', query: { tab: 'api' } })
    expect(accountApiLocation(null)).toEqual({ name: 'my-account', query: { tab: 'api' } })
  })

  it('lets the REST reference in where /home offers it, on the Community panel too', () => {
    expect(resolveOfferedAreaRedirect(visited(DOCS), home(REST))).toBeUndefined()
    expect(resolveOfferedAreaRedirect(visited(DOCS), home(COMMUNITY))).toBeUndefined()
  })

  it('sends a user from the reference /home does not offer to My Projects (a paid panel, PA-483)', () => {
    expect(resolveOfferedAreaRedirect(visited(DOCS), home(NO_REFERENCE))).toEqual({ path: '/', replace: true })
    expect(resolveOfferedAreaRedirect(visited(DOCS), home(NEITHER))).toEqual({ path: '/', replace: true })
    // The user's own flags decide nothing: the server folds them into the capabilities.
    expect(resolveOfferedAreaRedirect(visited(DOCS), home(NEITHER, { api_access: { rest: true, mcp: true } }))).toEqual({ path: '/', replace: true })
  })

  it('sends a guest of a panel without the reference to the not-found page, and one of a panel with it to the login', () => {
    expect(resolveOfferedAreaRedirect(visited(DOCS), home(NEITHER, null))).toMatchObject({ name: 'error', replace: true })
    const to = visited(DOCS)
    expect(resolveOfferedAreaRedirect(to, home(REST, null))).toBeUndefined()
    expect(resolveAuthGuardRedirect(to, false)).toEqual({ path: '/login', query: { redirect: DOCS } })
  })
})

// The wiring of `app/router/index.ts`: the built router (real records, real guards) decides too.
describe('the built router at the old API page and the REST reference', () => {
  async function visit (path: string, panelHome: HomeResponse) {
    setActivePinia(createPinia())
    useSessionStore().hydrateHome(panelHome)
    await router.push(path)
    return router.currentRoute.value
  }

  const signedIn = (app: Record<string, unknown>) => home(app, { email: 'a@b.c' })

  it.each([['Pro', REST], ['Multi', NO_REFERENCE], ['Community', COMMUNITY]])('leads /developer to My Account\'s API tab on %s', async (_name, app) => {
    const route = await visit('/developer', signedIn(app))

    expect(route.name).toBe('my-account')
    expect(route.fullPath).toBe('/my-account?tab=api')
  })

  it('keeps the list the old API page named', async () => {
    expect((await visit('/developer?tab=activity', signedIn(REST))).fullPath).toBe('/my-account?tab=api&tokens=activity')
  })

  it.each([['Pro', REST], ['Community', COMMUNITY]])('leads the old reference addresses to the one reference on %s', async (_name, app) => {
    for (const path of ['/developer/docs', '/settings/api/docs', DOCS]) {
      const route = await visit(path, signedIn(app))
      expect(route.name).toBe(ACCOUNT_API_DOCS_ROUTE)
      expect(route.path).toBe(DOCS)
    }
  })

  it('lands a user of a paid panel without the REST reference who types its address on My Projects (PA-483)', async () => {
    const route = await visit('/developer/docs?x=1#auth', signedIn(NO_REFERENCE))

    expect(route.name).toBe('projects')
    expect(route.fullPath).toBe('/projects')
  })

  it('leads Community\'s old Settings API tab to My Account\'s, the token list with it', async () => {
    expect((await visit('/settings?tab=api', signedIn(COMMUNITY))).fullPath).toBe('/my-account?tab=api')
    expect((await visit('/settings?tab=api&tokens=rest', signedIn(COMMUNITY))).fullPath).toBe('/my-account?tab=api&tokens=rest')
    expect((await visit('/settings?tab=backups', signedIn(COMMUNITY))).fullPath).toBe('/settings?tab=backups')
  })
})
