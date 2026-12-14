import type { HomeResponse } from '@/shared/session/session.api'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { router } from '@/app/router'
import { resolveAiConsoleRedirect } from '@/app/router/ai-console-guard'
import { resolveAuthGuardRedirect } from '@/app/router/auth-guard'
import { useSessionStore } from '@/shared/session/session.store'
import { aiConsoleRoutes } from './ai-console.routes'

describe('ai-console route', () => {
  const route = aiConsoleRoutes[0]

  it('registers /ai-console with an optional conversation id for the signed-in shell with navbar and footer', () => {
    expect(aiConsoleRoutes).toHaveLength(1)
    expect(route).toMatchObject({
      path: '/ai-console/:id?',
      name: 'ai-console',
      meta: { requiresAuth: true, displayNavbar: true, title: 'ai-console', aiConsole: true },
    })
    expect(route?.meta).not.toHaveProperty('hideShellFooter')
    expect(typeof route?.component).toBe('function')
  })

  it('matches the list and a conversation with the same record', () => {
    const router = createRouter({ history: createMemoryHistory(), routes: aiConsoleRoutes })
    const list = router.resolve('/ai-console')
    expect(list.name).toBe('ai-console')
    expect(list.params.id ?? '').toBe('')
    expect(router.resolve('/ai-console/3f1c-9a')).toMatchObject({ name: 'ai-console', params: { id: '3f1c-9a' } })
  })

  it('has no guard of its own (the router gates `meta.aiConsole`)', () => {
    expect(route).not.toHaveProperty('beforeEnter')
  })

  it('sends a guest to login with the conversation as redirect', () => {
    const result = resolveAuthGuardRedirect(
      { fullPath: '/ai-console/abc', matched: [{ meta: route?.meta ?? {} }] },
      false,
    )
    expect(result).toEqual({ path: '/login', query: { redirect: '/ai-console/abc' } })
  })

  it('lets a signed-in user through', () => {
    const result = resolveAuthGuardRedirect(
      { fullPath: '/ai-console', matched: [{ meta: route?.meta ?? {} }] },
      true,
    )
    expect(result).toBe(true)
  })
})

/** A signed-in user's `/home` of a single-server panel, with the console on, off or not installed (no `ai_console` at all). */
function home (aiConsole?: boolean): HomeResponse {
  const app = { single_server: { active: true }, ...(aiConsole === undefined ? {} : { ai_console: aiConsole }) }
  return { app, user: { id: 1, email: 'user@example.com' } } as unknown as HomeResponse
}

/** A signed-out visitor's `/home`: no `user`, and the flag is not named. */
const GUEST_HOME = { app: { single_server: { active: true } }, user: null } as unknown as HomeResponse

const CONSOLE_META = { requiresAuth: true, aiConsole: true }

function visited (meta: Record<string, unknown> = CONSOLE_META) {
  return { matched: [{ meta }] }
}

describe('resolveAiConsoleRedirect', () => {
  it('keeps the page where /home turns the console on', () => {
    expect(resolveAiConsoleRedirect(visited(), home(true), true)).toBeUndefined()
  })

  it('leads a signed-in user to the start page where the console is off or not installed', () => {
    expect(resolveAiConsoleRedirect(visited(), home(false), true)).toEqual({ path: '/' })
    expect(resolveAiConsoleRedirect(visited(), home(), true)).toEqual({ path: '/' })
  })

  it('leaves a guest to the auth guard, which brings them back after signing in', () => {
    expect(resolveAiConsoleRedirect(visited(), GUEST_HOME, false)).toBeUndefined()
  })

  it('keeps the navigation while /home is unknown (an offline boot)', () => {
    expect(resolveAiConsoleRedirect(visited(), null, true)).toBeUndefined()
    expect(resolveAiConsoleRedirect(visited(), undefined, true)).toBeUndefined()
    expect(resolveAiConsoleRedirect(visited(), {} as HomeResponse, true)).toBeUndefined()
  })

  it('keeps every other route', () => {
    expect(resolveAiConsoleRedirect(visited({ requiresAuth: true }), home(false), true)).toBeUndefined()
  })
})

// The wiring of `app/router/index.ts`: the built router (real records, real guards) decides too.
describe('the built router', () => {
  it.each(['/ai-console', '/ai-console/3f1c-9a'])('leads %s of a panel without the console to the start page', async path => {
    setActivePinia(createPinia())
    useSessionStore().hydrateHome(home(false))

    await router.push(path)

    expect(router.currentRoute.value.name).not.toBe('ai-console')
    expect(router.currentRoute.value.path).toBe('/projects')
  })

  it('opens the console where /home turns it on', async () => {
    setActivePinia(createPinia())
    useSessionStore().hydrateHome(home(true))

    await router.push('/ai-console/3f1c-9a')

    expect(router.currentRoute.value.name).toBe('ai-console')
    expect(router.currentRoute.value.params.id).toBe('3f1c-9a')
  })
})
