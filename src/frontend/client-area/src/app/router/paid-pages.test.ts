import type { HomeResponse } from '@/shared/session/session.api'
import type { RouteRecordRaw } from 'vue-router'
import { createPinia, setActivePinia } from 'pinia'
import { beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { router, routes } from '@/app/router'
import { takeUpgradeRequest } from '@/app/shell/upgrade/upgrade-request'
import { on, resetAppEvents } from '@/shared/events/app-events'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { resolveOfferedAreaRedirect } from './offered-area-guard'
import {
  ADMIN_AREA_PAGE_PATHS,
  isPaidPagePath,
  PAID_CLIENT_AREA_PATHS,
  PAID_PAGE_PATHS,
  resolvePaidPageUpgrade,
} from './paid-pages'
import { isWizardSetupPath, resolveSetupGuardRedirect } from './setup-guard'

const USER = { email: 'client@example.com', services: [] }

function home (edition: string, user: Record<string, unknown> | null = USER, overrides = {}, app = {}): HomeResponse {
  return { app: { ...editionApp(edition, overrides), ...app }, user } as unknown as HomeResponse
}

const COMMUNITY = 'single-server-community'
const PAID = ['single-server-pro', 'single-server-business', 'multi-server-business']

/** Every listed address, and one under each, as a bookmark would have it. */
const PAID_ADDRESSES = [
  ...PAID_PAGE_PATHS,
  '/timeline/v2',
  '/users/12',
  '/dns-servers/3/import',
  '/reseller-area/users',
  '/notifications/',
]

const UNKNOWN_ADDRESSES = ['/support', '/no-such-page', '/projects/abc', '/userss', '/developers']

let visits = 0

/** The built router with its guards, as the app runs it: where the visit lands and whether the Upgrade popup was asked for. */
async function visit (panelHome: HomeResponse, address: string): Promise<{ name: unknown, path: string, upgrade: boolean }> {
  setActivePinia(createPinia())
  const session = useSessionStore()
  session.hydrateHome(panelHome)
  vi.spyOn(session, 'refreshServices').mockResolvedValue()
  // A fresh address first, so a visit of the address the router is already at runs the guards again.
  visits += 1
  await router.push(`/reset-${visits}`)
  resetAppEvents()
  takeUpgradeRequest()
  let opened = 0
  on('pro-feature-open', () => {
    opened += 1
  })

  await router.push(address)

  const upgrade = takeUpgradeRequest()
  expect(opened).toBe(upgrade ? 1 : 0)
  return { name: router.currentRoute.value.name, path: router.currentRoute.value.fullPath, upgrade }
}

// The first visit of My Projects loads its page chunks, which can take longer than one test's time limit on a busy machine.
beforeAll(async () => {
  await visit(home(COMMUNITY), '/projects')
}, 60_000)

const MY_PROJECTS_WITH_UPGRADE = { name: 'projects', path: '/projects', upgrade: true }
const MY_PROJECTS = { name: 'projects', path: '/projects', upgrade: false }

describe('the paid editions\' pages on the Community panel', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
  })

  describe('signed in', () => {
    it.each(PAID_ADDRESSES)('leads %s to My Projects and opens the Upgrade popup', async address => {
      expect(await visit(home(COMMUNITY), address)).toEqual(MY_PROJECTS_WITH_UPGRADE)
    })

    it.each(UNKNOWN_ADDRESSES)('keeps the not-found page at %s, an address that is no page anywhere', async address => {
      expect(await visit(home(COMMUNITY), address)).toEqual({ name: 'error', path: address, upgrade: false })
    })

    it('opens the Community panel\'s own pages as they are, without the popup', async () => {
      expect(await visit(home(COMMUNITY), '/projects')).toEqual(MY_PROJECTS)
      expect(await visit(home(COMMUNITY), '/my-account/api/docs')).toEqual({ name: 'account-api-docs', path: '/my-account/api/docs', upgrade: false })
      // The old API page is My Account's API tab on every panel: no upsell.
      expect(await visit(home(COMMUNITY), '/developer')).toEqual({ name: 'my-account', path: '/my-account?tab=api', upgrade: false })
      expect(await visit(home(COMMUNITY), '/settings')).toEqual({ name: 'settings', path: '/settings', upgrade: false })
      expect(await visit(home(COMMUNITY), '/tasks')).toEqual({ name: 'Tasks', path: '/tasks', upgrade: false })
    })

    it('keeps the Admin Area shortcuts on the Admin Area teaser, not the Upgrade popup', async () => {
      expect((await visit(home(COMMUNITY), '/logs')).upgrade).toBe(false)
    })
  })

  describe('a guest', () => {
    it.each(PAID_ADDRESSES.filter(address => !address.startsWith('/services')))('keeps the not-found page at %s', async address => {
      // `/reseller-area` is the frame of its first page, `/reseller-area/users`.
      expect(await visit(home(COMMUNITY, null), address)).toMatchObject({ name: 'error', upgrade: false })
    })

    it('signs in first for My Plans, as before, with no popup', async () => {
      expect(await visit(home(COMMUNITY, null), '/services')).toMatchObject({ name: 'login', upgrade: false })
    })

    it.each(UNKNOWN_ADDRESSES.filter(address => !address.startsWith('/projects/')))('keeps the not-found page at %s', async address => {
      expect(await visit(home(COMMUNITY, null), address)).toEqual({ name: 'error', path: address, upgrade: false })
    })
  })

  it('opens no popup on a demo panel, which offers no upgrade: My Projects, silently', async () => {
    const demo = home(COMMUNITY, USER, { upgrade: false, setup_wizard: false, hub_pairing: false })
    expect(await visit(demo, '/notifications')).toEqual(MY_PROJECTS)
  })

  it('leaves the setup alone: during the first-run setup the wizard answers every address', async () => {
    expect(resolvePaidPageUpgrade(router.resolve('/users'), home(COMMUNITY, USER, {}, { setup_required: true }))).toBeUndefined()
  })
})

describe.each(PAID)('the same addresses on %s, signed in', edition => {
  it.each(PAID_ADDRESSES)('never shows the Upgrade popup at %s', async address => {
    expect((await visit(home(edition), address)).upgrade).toBe(false)
  })

  it('leads an Admin Area page to My Projects, silently', async () => {
    expect(await visit(home(edition), '/notifications')).toEqual(MY_PROJECTS)
    expect(await visit(home(edition), '/users')).toEqual(MY_PROJECTS)
  })

  it('opens My Plans and leads the old API page to My Account\'s API tab', async () => {
    expect(await visit(home(edition), '/services')).toEqual({ name: 'services', path: '/services', upgrade: false })
    expect(await visit(home(edition), '/developer')).toEqual({ name: 'my-account', path: '/my-account?tab=api', upgrade: false })
  })
})

/** Every static path the app registers, children included. */
function staticPaths (records: readonly RouteRecordRaw[], parent = ''): string[] {
  return records.flatMap(record => {
    const path = record.path.startsWith('/') ? record.path : `${parent}/${record.path}`
    const own = path.includes(':') || ('redirect' in record && record.redirect !== undefined) ? [] : [path]
    return [...own, ...staticPaths(record.children ?? [], path)]
  })
}

describe('the one list of the paid editions\' pages', () => {
  it('holds every page this app registers that the Community panel refuses, and nothing it serves', () => {
    const community = home(COMMUNITY)
    const refused = staticPaths(routes)
      .filter(path => !isWizardSetupPath(path))
      .filter(path => {
        const to = router.resolve(path)
        return resolveOfferedAreaRedirect(to, community) !== undefined || resolveSetupGuardRedirect(to, community, true) !== undefined
      })

    expect(refused.length).toBeGreaterThan(0)
    expect(refused.filter(path => !isPaidPagePath(path))).toEqual([])
    expect(staticPaths(routes).filter(path => isPaidPagePath(path) && !refused.includes(path))).toEqual([])
    for (const page of PAID_CLIENT_AREA_PATHS) {
      expect(refused.some(path => path === page || path.startsWith(`${page}/`)) ? page : `${page} is not refused`).toBe(page)
    }
  })

  it('has no Admin Area page this app registers a page of its own for', () => {
    for (const page of ADMIN_AREA_PAGE_PATHS) {
      expect([page, router.resolve(page).name]).toEqual([page, 'error'])
    }
  })

  it('matches an address with a path under it, not one that only starts the same', () => {
    expect(isPaidPagePath('/users/5/edit')).toBe(true)
    expect(isPaidPagePath('/userss')).toBe(false)
    expect(isPaidPagePath('/reseller-area/')).toBe(true)
    expect(isPaidPagePath('/reseller-areas')).toBe(false)
  })
})
