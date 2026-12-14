import type { NavigationGuardWithThis, RouteLocationNormalized } from 'vue-router'
import { describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { resolveAuthGuardRedirect } from '@/app/router/auth-guard'
import { resolveSetupGuardRedirect } from '@/app/router/setup-guard'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { settingsRoutes } from './settings.routes'

describe('settings routes', () => {
  const settings = settingsRoutes.find(item => item.path === '/settings')!

  function enter (query: Record<string, string>): unknown {
    const guard = settings.beforeEnter as NavigationGuardWithThis<undefined>
    return guard.call(undefined, { query } as unknown as RouteLocationNormalized, {} as RouteLocationNormalized, () => {})
  }

  it('registers Settings guarded: signed in, navbar, the settings capability, lazily', () => {
    expect(settings).toMatchObject({ name: 'settings', meta: { requiresAuth: true, displayNavbar: true, capability: 'settings' } })
    expect(typeof settings.component).toBe('function')
  })

  it('hides the mobile Add Project button', () => {
    expect(settings.meta?.hideFloatingButton).toBe(true)
  })

  // The API keys are My Account's API tab in every edition.
  it('leads the old API tab, its token list with it, to My Account\'s API tab and keeps every other tab', () => {
    expect(enter({ tab: 'api' })).toEqual({ name: 'my-account', query: { tab: 'api' } })
    expect(enter({ tab: 'api', tokens: 'rest' })).toEqual({ name: 'my-account', query: { tab: 'api', tokens: 'rest' } })
    expect(enter({ tab: 'backups' })).toBe(true)
    expect(enter({})).toBe(true)
  })

  it('leads the old REST reference to the one linked from My Account', () => {
    expect(settingsRoutes.find(item => item.path === '/settings/api/docs')).toMatchObject({ redirect: { name: 'account-api-docs' } })
  })

  it('leads a panel whose /home offers no Settings tab to / and lets one that offers them in', () => {
    const to = { path: '/settings', matched: [{ meta: (settings.meta ?? {}) as Record<string, unknown> }] }
    expect(resolveSetupGuardRedirect(to, { app: { setup_required: false, ...editionApp('single-server-pro'), community_panel: false } } as never, true)).toEqual({ path: '/' })
    expect(resolveSetupGuardRedirect(to, { app: { setup_required: false, ...editionApp('single-server-community'), community_panel: true } } as never, true)).toBeUndefined()
  })

  it('sends the old Backup key tab to Backups, which holds the key now, with the rest of the query and the hash', async () => {
    const Plain = { render: () => null }
    const router = createRouter({
      history: createMemoryHistory(),
      routes: settingsRoutes.map(route => ({ ...route, component: Plain }) as typeof route),
    })

    await router.push('/settings?tab=backup-key&state=abc#key')
    expect(router.currentRoute.value.fullPath).toBe('/settings?tab=backups&state=abc#key')

    await router.push('/settings?tab=api')
    expect(router.currentRoute.value.fullPath).toBe('/settings?tab=api')
  })

  it('sends a guest to login with the page as redirect', () => {
    expect(resolveAuthGuardRedirect({ fullPath: '/settings', matched: [{ meta: settings.meta ?? {} }] }, false))
      .toEqual({ path: '/login', query: { redirect: '/settings' } })
  })
})
