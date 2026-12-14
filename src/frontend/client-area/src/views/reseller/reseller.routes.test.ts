import type { HomeResponse } from '@/shared/session/session.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it } from 'vitest'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter, type RouteRecordRaw, RouterView } from 'vue-router'
import { router, routes } from '@/app/router'
import { resolveAuthGuardRedirect } from '@/app/router/auth-guard'
import { resolveOfferedAreaRedirect } from '@/app/router/offered-area-guard'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import { resellerRoutes } from './reseller.routes'

describe('reseller routes', () => {
  it('has the frame at /reseller-area/ redirecting to users with auth, navbar and offered-area meta', () => {
    const frame = resellerRoutes.find(route => route.name === 'reseller-area')!

    expect(frame.path).toBe('/reseller-area/')
    expect(frame.redirect).toBe('/reseller-area/users')
    expect(frame.meta).toEqual({ requiresAuth: true, displayNavbar: true, offeredArea: 'reseller-area' })
  })

  it('has all five pages as children in legacy order, with absolute paths, no title and lazy views', () => {
    const frame = resellerRoutes.find(route => route.name === 'reseller-area')!

    expect(frame.children!.map(child => [child.path, child.name])).toEqual([
      ['/reseller-area/users', 'reseller-area-users'],
      ['/reseller-area/branding', 'reseller-area-branding'],
      ['/reseller-area/email-settings', 'reseller-area-email-settings'],
      ['/reseller-area/logs', 'reseller-area-logs'],
      ['/reseller-area/api', 'reseller-area-api'],
    ])
    for (const child of frame.children!) {
      expect(child.meta?.title).toBeUndefined()
      expect(typeof child.component).toBe('function')
    }
    expect(typeof frame.component).toBe('function')
  })
})

// A panel that does not offer the area (`/home` `user.reseller_settings` null) must not mount the page on a direct address (its first
// GET would answer 404 under an "Error" banner). The gate sits on the frame record, so all five addresses inherit it.
const RESELLER_PATHS = [
  '/reseller-area/',
  '/reseller-area/users',
  '/reseller-area/branding',
  '/reseller-area/email-settings',
  '/reseller-area/logs',
  '/reseller-area/api',
]

const RESELLER_META = { offeredArea: 'reseller-area' }

function home (resellerSettings: unknown = null, edition = 'single-server-pro'): HomeResponse {
  return { app: editionApp(edition), user: { reseller_settings: resellerSettings } } as HomeResponse
}

/** A reseller of a panel that offers the area (`reseller_area`): the reseller settings are there. */
const PAID_HOME = home({ brand_name: 'Rita Hosting' })
/** A user of a panel that offers the area but is no reseller: the key is there and null. */
const FREE_HOME = home(null)
/** A signed-out visitor's `/home`: the panel's capabilities, there is no `user` at all. */
const PAID_GUEST_HOME: HomeResponse = { app: { ...editionApp('single-server-pro'), community_panel: false }, user: null }
const FREE_GUEST_HOME: HomeResponse = { app: { ...editionApp('single-server-community'), community_panel: true }, user: null }

function visited (path: string, meta: Record<string, unknown> = RESELLER_META, query = {}, hash = '') {
  return { path, query, hash, matched: [{ meta: { requiresAuth: true } }, { meta }] }
}

describe('resolveOfferedAreaRedirect', () => {
  // A signed-in user without the area goes to the projects, not the not-found page.
  it.each(RESELLER_PATHS)('sends %s of a signed-in user without the area to the projects', path => {
    expect(resolveOfferedAreaRedirect(visited(path), FREE_HOME)).toEqual({ path: '/', replace: true })
  })

  it('keeps the query and the hash of the address on the not-found page of a guest', () => {
    expect(resolveOfferedAreaRedirect(visited('/reseller-area/users', RESELLER_META, { page: '2' }, '#list'), FREE_GUEST_HOME))
      .toMatchObject({ name: 'error', query: { page: '2' }, hash: '#list' })
  })

  it.each(RESELLER_PATHS)('keeps %s on a panel that offers the area', path => {
    expect(resolveOfferedAreaRedirect(visited(path), PAID_HOME)).toBeUndefined()
  })

  it.each(RESELLER_PATHS)('sends %s of a panel that does not offer the area to the projects, reseller settings or not', path => {
    expect(resolveOfferedAreaRedirect(visited(path), home({ brand_name: 'Rita Hosting' }, 'single-server-community'))).toEqual({ path: '/', replace: true })
  })

  it.each(RESELLER_PATHS)('leaves %s to the auth guard for a guest of a panel that offers the area', path => {
    expect(resolveOfferedAreaRedirect(visited(path), PAID_GUEST_HOME)).toBeUndefined()
  })

  it.each(RESELLER_PATHS)('sends %s of a guest of a panel without the area to the not-found page', path => {
    expect(resolveOfferedAreaRedirect(visited(path), FREE_GUEST_HOME)).toMatchObject({ name: 'error', replace: true })
  })

  it('keeps every other route', () => {
    expect(resolveOfferedAreaRedirect(visited('/projects', {}), FREE_HOME)).toBeUndefined()
    expect(resolveOfferedAreaRedirect(visited('/my-account', {}), FREE_HOME)).toBeUndefined()
  })

  it('keeps the navigation while /home is unknown (an offline boot)', () => {
    expect(resolveOfferedAreaRedirect(visited('/reseller-area/users'), null)).toBeUndefined()
    expect(resolveOfferedAreaRedirect(visited('/reseller-area/users'), undefined)).toBeUndefined()
    expect(resolveOfferedAreaRedirect(visited('/reseller-area/users'), {} as HomeResponse)).toBeUndefined()
  })

  it('gives every one of the five addresses of the built route table the offered-area meta', () => {
    const built = createRouter({ history: createMemoryHistory(), routes })

    for (const path of RESELLER_PATHS) {
      const resolved = built.resolve(path)
      expect(resolved.name).not.toBe('error')
      expect(resolved.matched.some(record => record.meta.offeredArea === 'reseller-area')).toBe(true)
    }
  })
})

let mounted: string[] = []

function probe (name: string) {
  return defineComponent({
    mounted () {
      mounted.push(name)
    },
    render: () => h('div', { 'data-testid': name }),
  })
}

// The route table the SPA builds, with stub components only: the real frame, the real redirect and the real catch-all record.
function stubbedRoutes (): RouteRecordRaw[] {
  const frame = resellerRoutes[0]!
  return [
    {
      ...frame,
      component: defineComponent({ render: () => h(RouterView) }),
      children: frame.children!.map(child => ({ ...child, component: probe(String(child.name)) }) as RouteRecordRaw),
    } as RouteRecordRaw,
    { path: '/login', name: 'login', component: probe('login') },
    { ...routes.find(record => record.name === 'error')!, component: probe('error') } as RouteRecordRaw,
  ]
}

async function mountAt (path: string, panelHome: HomeResponse | null, signedIn = true) {
  mounted = []
  const testRouter = createRouter({ history: createMemoryHistory(), routes: stubbedRoutes() })
  // The order of `app/router/index.ts`: the area gate decides before the auth gate asks for a user.
  testRouter.beforeEach(to => resolveOfferedAreaRedirect(to, panelHome) ?? resolveAuthGuardRedirect(to, signedIn))
  await mountKit({ render: () => h(RouterView) }, { global: { plugins: [testRouter] } })
  await testRouter.push(path)
  await flushPromises()
  return testRouter
}

describe('a Reseller Area address of a panel without the area', () => {
  it.each(RESELLER_PATHS)('leads a signed-in user from %s to the projects and mounts no Reseller Area page', async path => {
    const testRouter = await mountAt(path, FREE_HOME)

    expect(testRouter.currentRoute.value.path).toBe('/')
    expect(mounted.some(name => name.startsWith('reseller-area'))).toBe(false)
  })

  it('does not ask a guest to sign in for a page the panel never serves, as an unknown address does not', async () => {
    const testRouter = await mountAt('/reseller-area/users', FREE_GUEST_HOME, false)

    expect(testRouter.currentRoute.value.name).toBe('error')
    expect(mounted).toEqual(['error'])
  })
})

describe('a Reseller Area address of a panel that offers the area', () => {
  it.each(RESELLER_PATHS.slice(1))('mounts the page at %s', async path => {
    const testRouter = await mountAt(path, PAID_HOME)

    const expected = path.replace('/reseller-area/', 'reseller-area-')
    expect(testRouter.currentRoute.value.name).toBe(expected)
    expect(testRouter.currentRoute.value.path).toBe(path)
    expect(mounted).toEqual([expected])
  })

  it('keeps the guest on the login form with the address to come back to', async () => {
    const testRouter = await mountAt('/reseller-area/users', PAID_GUEST_HOME, false)

    expect(testRouter.currentRoute.value.path).toBe('/login')
    expect(testRouter.currentRoute.value.query.redirect).toBe('/reseller-area/users')
    expect(mounted).not.toContain('reseller-area-users')
  })
})

// The wiring of `app/router/index.ts`: the built router (real records, real guards) decides too.
describe('the built router', () => {
  it('leads a Reseller Area address of a user who is no reseller away from the area', async () => {
    setActivePinia(createPinia())
    useSessionStore().hydrateHome(FREE_HOME)

    await router.push('/reseller-area/users')

    expect(router.currentRoute.value.path.startsWith('/reseller-area')).toBe(false)
    expect(router.currentRoute.value.name).not.toBe('error')
  })

  it('opens the page on a panel that offers the area', async () => {
    setActivePinia(createPinia())
    useSessionStore().hydrateHome(PAID_HOME)

    await router.push('/reseller-area/logs')

    expect(router.currentRoute.value.name).toBe('reseller-area-logs')
  })
})
