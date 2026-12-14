import type { PanelPageRouteLike } from './panel-page-guard'
import type { HomeResponse } from '@/shared/session/session.api'
import { describe, expect, it } from 'vitest'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { isPanelPagePath, PANEL_PAGE_PATHS, resolvePanelPageRedirect } from './panel-page-guard'

function home (app: Record<string, unknown> | undefined, user: Record<string, unknown> | null = {}): HomeResponse {
  return { app, user } as HomeResponse
}

/** The caught navigation: the router resolved the address to the catch-all (`page-not-found.routes.ts`). */
function caught (path: string): PanelPageRouteLike {
  return { path, name: 'error' }
}

const PAID = { ...editionApp('single-server-pro'), community_panel: false }
const SSB = { ...editionApp('single-server-business'), community_panel: false }
const MULTI = { ...editionApp('multi-server-business'), community_panel: false }
const COMMUNITY = { ...editionApp('single-server-community'), community_panel: true }
const DEMO = { ...editionApp('single-server-community', { upgrade: false }), community_panel: true }
const REDIRECT = { path: '/', replace: true }

describe('resolvePanelPageRedirect', () => {
  describe('on a paid edition (the panel is managed in its Admin Area)', () => {
    it.each(['single-server-pro', 'single-server-business', 'multi-server-business'])(
      'leads an Admin Area page address to My Projects on %s',
      edition => {
        const notRedirected = ['/users', '/timeline/v2', '/admins', '/plans', '/servers', '/reports']
          .filter(path => resolvePanelPageRedirect(caught(path), home(editionApp(edition)))?.path !== '/')
        expect(notRedirected).toEqual([])
      },
    )

    it('covers the addresses the testers and the Pro sweep reported (PA-431 B7, pitest38 §1.4)', () => {
      expect(resolvePanelPageRedirect(caught('/users'), home(PAID))).toEqual(REDIRECT)
      expect(resolvePanelPageRedirect(caught('/timeline/v2'), home(PAID))).toEqual(REDIRECT)
      expect(resolvePanelPageRedirect(caught('/timeline'), home(PAID))).toEqual(REDIRECT)
    })

    it('leads the Single Server Business and Multi Server Business addresses the same way', () => {
      expect(resolvePanelPageRedirect(caught('/users'), home(SSB))).toEqual(REDIRECT)
      expect(resolvePanelPageRedirect(caught('/users'), home(MULTI))).toEqual(REDIRECT)
      expect(resolvePanelPageRedirect(caught('/servers'), home(MULTI))).toEqual(REDIRECT)
    })

    it('leads a page under a panel page there too, as My Projects has no such page', () => {
      expect(resolvePanelPageRedirect(caught('/users/12'), home(PAID))).toEqual(REDIRECT)
      expect(resolvePanelPageRedirect(caught('/timeline/v2/'), home(PAID))).toEqual(REDIRECT)
    })

    it('does not care whether the user is the panel administrator (the redirect is silent, not an Admin Area link)', () => {
      const admin = { ...editionApp('single-server-business', { admin_area: true }), community_panel: false }
      expect(resolvePanelPageRedirect(caught('/users'), home(admin))).toEqual(REDIRECT)
      expect(resolvePanelPageRedirect(caught('/users'), home(PAID, null))).toEqual(REDIRECT)
    })
  })

  describe('on the Community panel (no Admin Area)', () => {
    it('leads a signed-in user to My Projects, as from /logs: the address is a page of the other editions, not a typo', () => {
      const notRedirected = ['/notifications', '/users', '/timeline/v2', '/admins', '/plans']
        .filter(path => resolvePanelPageRedirect(caught(path), home(COMMUNITY))?.path !== '/')
      expect(notRedirected).toEqual([])
      expect(resolvePanelPageRedirect(caught('/users'), home(DEMO))).toEqual(REDIRECT)
    })

    it('keeps the not-found page for a guest, who has no My Projects to go to', () => {
      expect(resolvePanelPageRedirect(caught('/notifications'), home(COMMUNITY, null))).toBeUndefined()
      expect(resolvePanelPageRedirect(caught('/users'), home(DEMO, null))).toBeUndefined()
    })
  })

  describe('nothing it must not answer', () => {
    it('leaves a page this app serves itself alone, whatever its address', () => {
      const served: PanelPageRouteLike = { path: '/services', name: 'services' }
      expect(resolvePanelPageRedirect(served, home(PAID))).toBeUndefined()
      expect(resolvePanelPageRedirect({ path: '/users', name: 'admin-shortcut-users' }, home(PAID))).toBeUndefined()
    })

    it('leaves an address that is no page of the panel on the not-found page (a typo stays a typo)', () => {
      const treated = ['/account', '/profile', '/welcome', '/support', '/users-oops']
        .filter(path => resolvePanelPageRedirect(caught(path), home(PAID)) !== undefined)
      expect(treated).toEqual([])
    })

    it('decides nothing while /home, or its app, is unknown', () => {
      expect(resolvePanelPageRedirect(caught('/users'), null)).toBeUndefined()
      expect(resolvePanelPageRedirect(caught('/users'), undefined)).toBeUndefined()
      expect(resolvePanelPageRedirect(caught('/users'), home(undefined))).toBeUndefined()
    })

    it('reads a /home without the capability map as the Community panel', () => {
      expect(resolvePanelPageRedirect(caught('/users'), home({ edition: 'single-server-pro' }, null))).toBeUndefined()
      expect(resolvePanelPageRedirect(caught('/users'), home({ edition: 'single-server-pro' }))).toEqual(REDIRECT)
    })
  })
})

describe('isPanelPagePath', () => {
  it('knows the Admin Area\'s pages and nothing else', () => {
    expect(PANEL_PAGE_PATHS).toContain('/users')
    expect(PANEL_PAGE_PATHS).toContain('/timeline')
    expect(isPanelPagePath('/users')).toBe(true)
    expect(isPanelPagePath('/users/')).toBe(true)
    expect(isPanelPagePath('users')).toBe(true)
    expect(isPanelPagePath('/users/12')).toBe(true)
    expect(isPanelPagePath('/users-oops')).toBe(false)
    expect(isPanelPagePath('/services')).toBe(false)
  })

  it('names no page this app serves itself', () => {
    for (const page of ['/projects', '/instances', '/services', '/tasks', '/settings', '/logs', '/migrations', '/configuration', '/wizard', '/login', '/logout', '/hub-connected', '/hub-login']) {
      expect(PANEL_PAGE_PATHS).not.toContain(page)
    }
  })
})
