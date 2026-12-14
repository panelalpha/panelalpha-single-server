import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { api } from '@/shared/api/client'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import ApiAccessDocsView from './ApiAccessDocsView.vue'
import { httpError, USER_API_DOCUMENT } from './user-api.fixtures'

// The REST reference of My Account's API tab (`/my-account/api/docs`): the user API's document, in the user API's texts or (the
// Community owner's, `account_api` `owner`) Community's, with only the HTTP client mocked.

vi.mock('@/shared/api/client', () => ({
  api: { get: vi.fn(), defaults: { baseURL: 'https://panel.test/api' } },
}))

vi.mock('@/views/account/settings/api/docs/ApiDocsReference.vue', () => ({
  default: defineComponent({
    name: 'ApiDocsReference',
    props: { document: { type: Object, required: true }, dark: { type: Boolean, required: true } },
    setup: (props, { slots }) => () => h('div', { 'data-testid': 'api-docs-reference' }, [
      h('aside', { 'data-testid': 'scalar-sidebar' }, slots['sidebar-start']?.()),
      h('main', String((props.document as { info: { title: string } }).info.title)),
    ]),
  }),
}))

async function mountDocs (edition = 'single-server-pro') {
  const pinia = createPinia()
  setActivePinia(pinia)
  useSessionStore().home = { app: editionApp(edition, { api_reference: true }), user: {} } as never
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/my-account', name: 'my-account', component: { render: () => null } },
      { path: '/my-account/api/docs', name: 'account-api-docs', component: { render: () => null } },
    ],
  })
  await router.push('/my-account/api/docs')
  await router.isReady()
  const wrapper = await mountKit(ApiAccessDocsView, { global: { plugins: [pinia, router] } })
  await flushPromises()
  return { wrapper, router }
}

describe('ApiAccessDocsView', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('reads the user API\'s document and draws it, the way back to the REST tokens of the API tab in Scalar\'s sidebar', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: USER_API_DOCUMENT })
    const { wrapper } = await mountDocs()

    expect(api.get).toHaveBeenCalledExactlyOnceWith('/user-api/openapi.json')
    expect(wrapper.get('[data-testid="api-docs-title"]').text()).toBe('settings.api.docs.title')
    const reference = wrapper.get('[data-testid="api-docs-reference"]')
    expect(reference.get('main').text()).toBe('PanelAlpha user API')
    const back = reference.get('[data-testid="scalar-sidebar"] [data-testid="api-docs-back"]')
    expect(back.attributes('href')).toBe('/my-account?tab=api&tokens=rest')
    expect(back.text()).toBe('apiAccess.docs.back')
    wrapper.unmount()
  })

  it('leads back to My Account\'s API tab', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: USER_API_DOCUMENT })
    const { wrapper, router } = await mountDocs()

    await wrapper.get('[data-testid="api-docs-back"]').trigger('click')
    await flushPromises()
    expect(router.currentRoute.value.fullPath).toBe('/my-account?tab=api&tokens=rest')
    wrapper.unmount()
  })

  it('shows the skeleton under the way back while the document loads', async () => {
    vi.mocked(api.get).mockReturnValue(new Promise(() => {}))
    const { wrapper } = await mountDocs()

    expect(wrapper.find('[data-testid="api-docs-loading"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="api-docs-back"]').attributes('href')).toBe('/my-account?tab=api&tokens=rest')
    expect(wrapper.find('[data-testid="api-docs-reference"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('says the server is too old for a 404, naming no Engine, with nothing to retry', async () => {
    vi.mocked(api.get).mockRejectedValue(httpError(404, { message: 'This server is too old to describe its API.' }))
    const { wrapper } = await mountDocs()

    const state = wrapper.get('[data-testid="api-docs-too-old"]')
    expect(state.text()).toContain('apiAccess.docs.too-old.title')
    expect(state.text()).toContain('apiAccess.docs.too-old.desc')
    expect(wrapper.find('[data-testid="api-docs-retry"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="api-docs-back"]').text()).toBe('apiAccess.docs.back')
    wrapper.unmount()
  })

  it('says the server does not answer for a 503, and loads the document again on Retry', async () => {
    vi.mocked(api.get)
      .mockRejectedValueOnce(httpError(503, { message: 'The server cannot be reached right now. Try again in a moment.' }))
      .mockResolvedValue({ data: USER_API_DOCUMENT })
    const { wrapper } = await mountDocs()

    const state = wrapper.get('[data-testid="api-docs-unreachable"]')
    expect(state.text()).toContain('apiAccess.docs.unreachable.title')
    expect(state.text()).toContain('apiAccess.docs.unreachable.desc')
    await wrapper.get('[data-testid="api-docs-retry"]').trigger('click')
    await flushPromises()

    expect(api.get).toHaveBeenCalledTimes(2)
    expect(wrapper.find('[data-testid="api-docs-unreachable"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="api-docs-reference"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('offers Retry for any other failure, in the Community wording, which names no Engine', async () => {
    vi.mocked(api.get).mockRejectedValue(httpError(500))
    const { wrapper } = await mountDocs()

    const state = wrapper.get('[data-testid="api-docs-failed"]')
    expect(state.text()).toContain('settings.api.docs.failed.title')
    expect(wrapper.find('[data-testid="api-docs-retry"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('says no operation is available to the user for a document without one', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: { ...USER_API_DOCUMENT, paths: {} } })
    const { wrapper } = await mountDocs()

    const state = wrapper.get('[data-testid="api-docs-empty"]')
    expect(state.text()).toContain('apiAccess.docs.empty.title')
    expect(state.text()).toContain('apiAccess.docs.empty.desc')
    expect(wrapper.find('[data-testid="api-docs-reference"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('speaks the Community owner\'s texts where the tab holds the panel\'s own keys, with the same way back', async () => {
    vi.mocked(api.get).mockRejectedValue(httpError(404, { message: 'This server is too old to describe its API.' }))
    const { wrapper } = await mountDocs('single-server-community')

    expect(api.get).toHaveBeenCalledExactlyOnceWith('/user-api/openapi.json')
    expect(wrapper.get('[data-testid="api-docs-too-old"]').text()).toContain('settings.api.docs.too-old.title')
    const back = wrapper.get('[data-testid="api-docs-back"]')
    expect(back.text()).toBe('settings.api.docs.back')
    expect(back.attributes('href')).toBe('/my-account?tab=api&tokens=rest')
    wrapper.unmount()
  })
})
