import { describe, expect, it } from 'vitest'
import { resolveAuthGuardRedirect } from '@/app/router/auth-guard'
import { connectAiRoutes } from './connect-ai.routes'

describe('connect-ai route', () => {
  const route = connectAiRoutes.find(item => item.path === '/connect-ai')

  it('registers /connect-ai for the signed-in shell with navbar', () => {
    expect(route).toMatchObject({
      path: '/connect-ai',
      name: 'connect-ai',
      meta: { requiresAuth: true, displayNavbar: true, title: 'connect-ai' },
    })
  })

  it('hides the mobile Add Project button, which covered the first card at 375 px', () => {
    expect(route?.meta?.hideFloatingButton).toBe(true)
  })

  it('has no single-server guard of its own (the gate is the navbar tab)', () => {
    expect(route).not.toHaveProperty('beforeEnter')
  })

  it('sends a guest to login with the route as redirect', () => {
    const result = resolveAuthGuardRedirect(
      { fullPath: '/connect-ai', matched: [{ meta: route?.meta ?? {} }] },
      false,
    )
    expect(result).toEqual({ path: '/login', query: { redirect: '/connect-ai' } })
  })

  it('lets a signed-in user through', () => {
    const result = resolveAuthGuardRedirect(
      { fullPath: '/connect-ai', matched: [{ meta: route?.meta ?? {} }] },
      true,
    )
    expect(result).toBe(true)
  })
})

describe('connect-ai consent route', () => {
  const route = connectAiRoutes.find(item => item.path === '/connect-ai/authorize')
  const fullPath = '/connect-ai/authorize?resume=%2Foauth%2Fauthorize%3Fclient_id%3Dc'

  it('registers /connect-ai/authorize for a signed-in user, without the navbar', () => {
    expect(route).toMatchObject({
      path: '/connect-ai/authorize',
      name: 'connect-ai-authorize',
      meta: { requiresAuth: true, displayNavbar: false },
    })
  })

  it('sends a guest to login with the request kept in the redirect', () => {
    const result = resolveAuthGuardRedirect({ fullPath, matched: [{ meta: route?.meta ?? {} }] }, false)
    expect(result).toEqual({ path: '/login', query: { redirect: fullPath } })
  })
})
