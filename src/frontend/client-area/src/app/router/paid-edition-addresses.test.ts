import type { HomeResponse } from '@/shared/session/session.api'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { routes } from '@/app/router'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { resolveAuthGuardRedirect } from './auth-guard'
import { resolveOfferedAreaRedirect } from './offered-area-guard'
import { resolvePaidPageUpgrade } from './paid-pages'
import { resolvePanelPageRedirect } from './panel-page-guard'
import { resolveRootRedirect } from './root-redirect'
import { resolveUnknownAddressRedirect } from './unknown-address-guard'

vi.mock('@/shared/events/app-events', () => ({
  emit: vi.fn(),
  useAppEvent: vi.fn(),
}))

/**
 * The addresses that answered with a bare "Page Not Found" on Pro, through the real routes and the guards in the order of
 * `router/index.ts` (the setup, AI Console and boot steps are left out: none of them decides these addresses).
 */
function memoryRouter (home: HomeResponse) {
  const router = createRouter({ history: createMemoryHistory(), routes })
  router.beforeEach(to => resolvePaidPageUpgrade(to, home)
    ?? resolveRootRedirect(to)
    ?? resolveOfferedAreaRedirect(to, home)
    ?? resolvePanelPageRedirect(to, home)
    ?? resolveUnknownAddressRedirect(to, home)
    ?? resolveAuthGuardRedirect(to, Boolean(home.user)))
  return router
}

async function visit (home: HomeResponse, address: string): Promise<{ name: unknown, path: string }> {
  const router = memoryRouter(home)
  await router.push(address)
  return { name: router.currentRoute.value.name, path: router.currentRoute.value.fullPath }
}

function signedIn (edition: string, overrides = {}): HomeResponse {
  return { app: editionApp(edition, overrides), user: { email: 'client@example.com', services: [] } } as unknown as HomeResponse
}

const PAID = ['single-server-pro', 'single-server-business', 'multi-server-business']
const PROJECTS = { name: 'projects', path: '/projects' }
const MY_ACCOUNT = { name: 'my-account', path: '/my-account' }

describe('client area addresses with no page of their own (PA-468, PA-483)', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.spyOn(useSessionStore(), 'refreshServices').mockResolvedValue()
  })

  describe.each(PAID)('on %s, signed in', edition => {
    it.each([
      '/users',
      '/timeline',
      '/timeline/v2',
      '/notifications',
      '/support',
      '/no-such-page',
      '/projects/abc',
    ])('leads %s silently to My Projects', async address => {
      expect(await visit(signedIn(edition), address)).toEqual(PROJECTS)
    })

    it.each(['/account', '/profile'])('leads %s to My Account', async address => {
      expect(await visit(signedIn(edition), address)).toEqual(MY_ACCOUNT)
    })

    it('opens /projects/new as the create flow over My Projects, with /projects in the address bar', async () => {
      expect(await visit(signedIn(edition), '/projects/new')).toEqual(PROJECTS)
    })

    it('leads the old API page to My Account, and the REST reference the panel does not offer to My Projects, not to the not-found page', async () => {
      const off = signedIn(edition, { account_api: false, api_reference: false })
      expect(await visit(off, '/developer')).toEqual({ name: 'my-account', path: '/my-account?tab=api' })
      expect(await visit(off, '/developer/docs')).toEqual(PROJECTS)
      expect(await visit(off, '/my-account/api/docs')).toEqual(PROJECTS)
    })
  })

  describe('on the Community panel, signed in', () => {
    it.each(['/support', '/no-such-page'])('keeps the not-found page at %s, address kept (as 1.x for an address that is no page)', async address => {
      expect(await visit(signedIn('single-server-community'), address)).toEqual({ name: 'error', path: address })
    })

    it.each(['/notifications', '/users', '/timeline/v2'])(
      'leads %s, a page of the other editions, to My Projects (the Upgrade popup: paid-pages.test.ts)',
      async address => {
        expect(await visit(signedIn('single-server-community'), address)).toEqual(PROJECTS)
      },
    )

    it('shows the not-found page for a project id that is no number under its own address, not at /', async () => {
      expect(await visit(signedIn('single-server-community'), '/projects/abc')).toEqual({ name: 'error', path: '/projects/abc' })
      expect(await visit(signedIn('single-server-community'), '/projects/abc/backups?x=1')).toEqual({ name: 'error', path: '/projects/abc/backups?x=1' })
    })

    it('leads the account aliases and /projects/new where they lead on every panel', async () => {
      expect(await visit(signedIn('single-server-community'), '/account')).toEqual(MY_ACCOUNT)
      expect(await visit(signedIn('single-server-community'), '/projects/new')).toEqual(PROJECTS)
    })
  })

  describe('a guest on a paid panel', () => {
    const guest = { app: editionApp('single-server-pro'), user: null } as unknown as HomeResponse

    it('signs in first for a page of the panel and for /projects/new', async () => {
      expect((await visit(guest, '/users')).name).toBe('login')
      expect(await visit(guest, '/projects/new')).toEqual({ name: 'login', path: '/login?redirect=/projects/new' })
    })

    it('keeps the not-found page for an address that is no page anywhere', async () => {
      expect(await visit(guest, '/no-such-page')).toEqual({ name: 'error', path: '/no-such-page' })
    })
  })
})
