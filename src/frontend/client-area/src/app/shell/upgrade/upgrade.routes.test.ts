import { flushPromises } from '@vue/test-utils'
import { beforeEach, describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { on, resetAppEvents } from '@/shared/events/app-events'
import { takeUpgradeRequest } from './upgrade-request'
import { upgradeRoutes } from './upgrade.routes'

function testRouter () {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', name: 'home', component: { render: () => null } },
      ...upgradeRoutes,
      { path: '/:pathMatch(.*)*', name: 'error', component: { render: () => null } },
    ],
  })
}

describe('upgrade.routes', () => {
  beforeEach(() => {
    resetAppEvents()
    takeUpgradeRequest()
  })

  it('resolves /upgrade (not the not-found page) and asks for the upgrade modal over /', async () => {
    const router = testRouter()
    let opened = 0
    on('pro-feature-open', () => {
      opened += 1
    })

    await router.push('/upgrade')
    await flushPromises()

    expect(router.resolve('/upgrade').name).toBe('upgrade')
    expect(router.currentRoute.value.path).toBe('/')
    expect(opened).toBe(1)
    expect(takeUpgradeRequest()).toBe(true)
  })

  it('is a signed-in page of the upgrade capability', () => {
    expect(upgradeRoutes[0]!.meta).toMatchObject({ requiresAuth: true, capability: 'upgrade' })
  })
})
