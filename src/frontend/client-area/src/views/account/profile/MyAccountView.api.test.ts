// The user's REST and MCP keys are My Account's third tab, API, wherever `/home` offers it (`account_api`): the panel owner's
// API settings (`owner`) or the user API's tokens (`user`), with the REST reference beside the tab's title.
import type { HomeCapabilities } from '@/shared/session/capabilities'
import type * as SessionApi from '@/shared/session/session.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import ApiTokenModal from '@/entities/api-access/ui/ApiTokenModal.vue'
import { getUserApiStatus, listUserApiTokens } from '@/entities/user-api/user-api.api'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { fetchHome } from '@/shared/session/session.api'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import MyAccountView from './MyAccountView.vue'

vi.mock('@/shared/session/session.api', async importOriginal => ({
  ...await importOriginal<typeof SessionApi>(),
  fetchHome: vi.fn(),
}))

vi.mock('@/entities/user-api/user-api.api', () => ({
  getUserApiStatus: vi.fn(),
  getUserApiRestCatalogue: vi.fn(async () => []),
  getUserApiMcpCatalogue: vi.fn(async () => []),
  listUserApiTokens: vi.fn(async () => []),
  listUserApiProjects: vi.fn(async () => []),
  createUserApiToken: vi.fn(),
  updateUserApiTokenPermissions: vi.fn(),
  revokeUserApiToken: vi.fn(),
  deleteUserApiToken: vi.fn(),
  listUserApiActivity: vi.fn(),
  userApiRestUrl: () => 'https://panel.test/api',
}))

vi.mock('@/entities/mcp/mcp-url', () => ({ mcpServerUrl: () => 'https://panel.test/mcp' }))

// The owner's API settings have their own tests (`ApiSettings*.test.ts`); here only where they show.
vi.mock('@/views/account/settings/api/ApiSettings.vue', () => ({
  default: defineComponent({ name: 'ApiSettings', render: () => h('div', { 'data-testid': 'api-settings' }) }),
}))

const Page = defineComponent({ render: () => h('div') })

async function mountView (capabilities: Partial<HomeCapabilities>, path = '/my-account', edition = 'single-server-pro') {
  vi.mocked(fetchHome).mockResolvedValue({ app: {}, user: { first_name: 'Ada', email: 'ada@example.com', language: 'en' } } as never)
  const pinia = createPinia()
  setActivePinia(pinia)
  useSessionStore().home = { app: editionApp(edition, capabilities), user: { email: 'ada@example.com' } } as never
  window.innerWidth = 1500
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/my-account', name: 'my-account', component: Page },
      { path: '/my-account/api/docs', name: 'account-api-docs', component: Page },
    ],
  })
  await router.push(path)
  await router.isReady()
  const wrapper = await mountKit(MyAccountView, { global: { plugins: [pinia, router], stubs: { DevicesTable: true } }, attachTo: document.body })
  await flushPromises()
  return { wrapper, router }
}

const tabTitles = (wrapper: Awaited<ReturnType<typeof mountView>>['wrapper']) => wrapper.findAll('.v-tabs--page .v-tab').map(tab => tab.text())

describe('My Account\'s API tab', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    document.body.innerHTML = ''
    vi.mocked(getUserApiStatus).mockResolvedValue({ rest: { enabled: true }, mcp: { enabled: true } })
  })

  it('is the third tab, after Personal Information and Active Devices, where /home offers it', async () => {
    const { wrapper } = await mountView({ account_api: 'user' })

    expect(tabTitles(wrapper)).toEqual(['heading.accountPage.tab.user.title', 'heading.accountPage.tab.device.title', 'heading.accountPage.tab.api.title'])
    expect(wrapper.get('[data-testid="account-tab-api"]').text()).toBe('heading.accountPage.tab.api.title')
    // Lazy as the devices: nothing of the API loads before the tab opens.
    expect(getUserApiStatus).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('is absent without the capability, and ?tab=api then opens Personal Information', async () => {
    const { wrapper } = await mountView({ account_api: false }, '/my-account?tab=api')

    expect(tabTitles(wrapper)).toEqual(['heading.accountPage.tab.user.title', 'heading.accountPage.tab.device.title'])
    expect(wrapper.find('[data-testid="account-tab-api"]').exists()).toBe(false)
    expect(wrapper.get('.v-tabs--page .v-tab--selected').text()).toBe('heading.accountPage.tab.user.title')
    expect(wrapper.find('[data-testid="api-access"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('opens on ?tab=api with the user API\'s tokens and the REST reference beside the title', async () => {
    const { wrapper } = await mountView({ account_api: 'user', api_reference: true }, '/my-account?tab=api')

    expect(wrapper.get('.v-tabs--page .v-tab--selected').text()).toBe('heading.accountPage.tab.api.title')
    expect(wrapper.get('[data-testid="account-section-title-api"]').text()).toBe('heading.accountPage.tab.api.title')
    expect(wrapper.get('[data-testid="account-api-docs"]').attributes('href')).toBe('/my-account/api/docs')
    expect(wrapper.find('[data-testid="api-tokens-rest"]').exists()).toBe(true)
    expect(listUserApiTokens).toHaveBeenCalledWith('rest')
    expect(wrapper.find('[data-testid="api-settings"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('links no REST reference where /home does not offer it', async () => {
    const { wrapper } = await mountView({ account_api: 'user', api_reference: false }, '/my-account?tab=api')

    expect(wrapper.find('[data-testid="api-tokens-rest"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="account-api-docs"]').exists()).toBe(false)
    wrapper.unmount()
  })

  // An MCP key's tools run the documented operations, so the reference stays linked with REST off.
  it('links the REST reference for a user with MCP alone', async () => {
    vi.mocked(getUserApiStatus).mockResolvedValue({ rest: { enabled: false }, mcp: { enabled: true } })
    const { wrapper } = await mountView({ account_api: 'user', api_reference: true }, '/my-account?tab=api')

    expect(wrapper.find('[data-testid="api-tokens-mcp"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="account-api-docs"]').attributes('href')).toBe('/my-account/api/docs')
    wrapper.unmount()
  })

  it('holds the owner\'s API settings on the Community panel, with the same reference link', async () => {
    const { wrapper } = await mountView({}, '/my-account?tab=api', 'single-server-community')

    expect(wrapper.find('[data-testid="api-settings"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="api-access"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="account-api-docs"]').attributes('href')).toBe('/my-account/api/docs')
    expect(getUserApiStatus).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('creates a token in the shared token dialog', async () => {
    const { wrapper } = await mountView({ account_api: 'user' }, '/my-account?tab=api')

    expect(wrapper.findComponent(ApiTokenModal).exists()).toBe(true)
    document.querySelector<HTMLElement>('[data-testid="api-tokens-rest"] [data-testid="api-token-create"]')!.click()
    await flushPromises()

    expect(document.querySelector('[data-testid="api-token-name"]')).not.toBeNull()
    expect(wrapper.findAllComponents(ApiTokenModal).some(modal => modal.props('kind') === 'rest')).toBe(true)
    wrapper.unmount()
  })

  it('puts the open tab into the URL and drops the token list when another tab opens', async () => {
    const { wrapper, router } = await mountView({ account_api: 'user' })

    await wrapper.get('[data-testid="account-tab-api"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.query).toEqual({ tab: 'api' })
    expect(wrapper.find('[data-testid="api-access"]').exists()).toBe(true)

    await router.replace({ query: { tab: 'api', tokens: 'mcp' } })
    await flushPromises()
    await wrapper.get('[data-testid="account-tab-devices"]').trigger('click')
    await flushPromises()
    await vi.waitFor(() => expect(router.currentRoute.value.query).toEqual({ tab: 'devices' }))
    wrapper.unmount()
  })
})
