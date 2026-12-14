import type { HomeResponse } from '@/shared/session/session.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import * as resellerApi from '@/views/reseller/reseller.api'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import ApiTokensTable from './ApiTokensTable.vue'

vi.mock('@/views/reseller/reseller.api', () => ({
  listResellerApiTokens: vi.fn(),
  deleteResellerApiToken: vi.fn(),
}))

// A reseller with a REST key on the API page must not just see "No Tokens Were Found" here. These tokens are another store
// (an earlier build's), so where My Account's API tab is offered the page says so and links it.
async function mountWith (apiPage: boolean) {
  const pinia = createPinia()
  setActivePinia(pinia)
  useSessionStore().home = { app: editionApp('multi-server-business', { account_api: apiPage ? 'user' : false }), user: {} } as unknown as HomeResponse
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/reseller-area/api', component: ApiTokensTable },
      { path: '/my-account', component: { template: '<div />' } },
    ],
  })
  await router.push('/reseller-area/api')
  await router.isReady()
  const wrapper = await mountKit(ApiTokensTable, { global: { plugins: [pinia, router] } })
  await flushPromises()
  return wrapper
}

describe('ApiTokensTable: the pointer to the API page', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    vi.mocked(resellerApi.listResellerApiTokens).mockResolvedValue([])
  })

  it('explains the two stores and links the API page where it is offered', async () => {
    const wrapper = await mountWith(true)
    const pointer = wrapper.get('[data-testid="reseller-api-keys-pointer"]')
    expect(pointer.text()).toContain('reseller.apiTokens.keysPointer')
    expect(wrapper.get('[data-testid="reseller-api-open-developer"]').attributes('href')).toBe('/my-account?tab=api')
    // The empty state stays.
    expect(wrapper.find('[data-testid="reseller-api-empty"]').exists()).toBe(true)
  })

  // On Multi Server Business a reseller whose plan has no REST or MCP key has no API page; the explanation renders
  // there, and no Create button that always fails.
  it('explains the earlier tokens without the link where the API page is not offered', async () => {
    const wrapper = await mountWith(false)
    expect(wrapper.get('[data-testid="reseller-api-keys-pointer"]').text()).toContain('reseller.apiTokens.legacyOnly')
    expect(wrapper.find('[data-testid="reseller-api-open-developer"]').exists()).toBe(false)
  })

  it('offers no Create, with or without tokens, on Multi', async () => {
    vi.mocked(resellerApi.listResellerApiTokens).mockResolvedValue([
      { id: 1, name: 'legacy', last_used_at: null, created_at: '2025-01-01T00:00:00.000000Z' },
    ] as never)
    const withRows = await mountWith(false)
    expect(withRows.text()).toContain('legacy')
    expect(withRows.find('[data-testid="reseller-api-create"]').exists()).toBe(false)
    expect(withRows.get('[data-testid="reseller-api-keys-pointer"]').exists()).toBe(true)

    vi.mocked(resellerApi.listResellerApiTokens).mockResolvedValue([])
    const empty = await mountWith(true)
    expect(empty.find('[data-testid="reseller-api-create-empty"]').exists()).toBe(false)
  })
})
