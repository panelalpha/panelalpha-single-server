import type * as Vuetify from 'vuetify'
import { flushPromises } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h, ref } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { mountKit } from '@/test/mount-kit'
import * as docsApi from './api-docs.api'
import ApiDocsView from './ApiDocsView.vue'

const dark = ref(false)
vi.mock('vuetify', async importOriginal => ({ ...(await importOriginal<typeof Vuetify>()), useTheme: () => ({ global: { current: { get value () {
  return { dark: dark.value }
} } } }) }))

vi.mock('./api-docs.api', async importOriginal => ({ ...(await importOriginal<typeof docsApi>()), getUserApiDocs: vi.fn() }))

vi.mock('./ApiDocsReference.vue', () => ({
  default: defineComponent({
    name: 'ApiDocsReference',
    props: { document: { type: Object, required: true }, dark: { type: Boolean, required: true } },
    setup: (props, { slots }) => () => h('div', { 'data-testid': 'api-docs-reference', 'data-dark': String(props.dark) }, [
      h('aside', { 'data-testid': 'scalar-sidebar' }, slots['sidebar-start']?.()),
      h('main', String((props.document as { info: { title: string } }).info.title)),
    ]),
  }),
}))

const DOCUMENT: docsApi.OpenApiDocument = {
  openapi: '3.0.0',
  info: { title: 'PanelAlpha REST API', version: '2.4.0' },
  servers: [{ url: 'https://panel.test/api' }],
  paths: { '/projects': { get: { summary: 'List projects' } } },
}

function httpError (status: number) {
  return { isAxiosError: true, response: { status, data: { message: 'x' } } }
}

async function mountView () {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/my-account', name: 'my-account', component: { render: () => null } },
      { path: '/my-account/api/docs', name: 'account-api-docs', component: { render: () => null } },
    ],
  })
  await router.push('/my-account/api/docs')
  await router.isReady()
  const wrapper = await mountKit(ApiDocsView, { global: { plugins: [router] } })
  await flushPromises()
  return wrapper
}

describe('ApiDocsView', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    dark.value = false
  })

  it('renders the document with Scalar over the whole width, with no page frame, and the way back in Scalar\'s sidebar', async () => {
    vi.mocked(docsApi.getUserApiDocs).mockResolvedValue(DOCUMENT)
    const wrapper = await mountView()

    expect(docsApi.getUserApiDocs).toHaveBeenCalledTimes(1)
    expect(wrapper.find('.page-frame').exists()).toBe(false)
    expect(wrapper.find('.v-container').exists()).toBe(false)
    expect(wrapper.find('.top-title').exists()).toBe(false)
    const title = wrapper.get('[data-testid="api-docs-title"]')
    expect(title.text()).toBe('settings.api.docs.title')
    expect(title.classes()).toContain('d-sr-only')
    const reference = wrapper.get('[data-testid="api-docs-reference"]')
    expect(reference.get('main').text()).toBe('PanelAlpha REST API')
    expect(reference.attributes('data-dark')).toBe('false')
    expect(wrapper.findAll('[data-testid="api-docs-back"]')).toHaveLength(1)
    const back = reference.get('[data-testid="scalar-sidebar"] [data-testid="api-docs-back"]')
    expect(back.attributes('href')).toBe('/my-account?tab=api&tokens=rest')
    expect(back.text()).toBe('settings.api.docs.back')
    expect(back.find('.v-icon').exists()).toBe(true)
    expect(wrapper.find('[data-testid="api-docs-loading"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('draws the way back as one line: the arrow and the label in one link, no button frame', async () => {
    vi.mocked(docsApi.getUserApiDocs).mockResolvedValue(DOCUMENT)
    const wrapper = await mountView()

    const back = wrapper.get('[data-testid="api-docs-back"]')
    expect(back.element.tagName).toBe('A')
    expect(back.classes()).toContain('api-docs-back')
    expect(back.find('.v-btn').exists()).toBe(false)
    expect([...back.element.children].map(child => [child.classList.contains('v-icon'), child.textContent])).toEqual([[true, ''], [false, 'settings.api.docs.back']])
    wrapper.unmount()
  })

  it('follows the panel\'s dark mode', async () => {
    dark.value = true
    vi.mocked(docsApi.getUserApiDocs).mockResolvedValue(DOCUMENT)
    const wrapper = await mountView()

    expect(wrapper.get('[data-testid="api-docs-reference"]').attributes('data-dark')).toBe('true')
    wrapper.unmount()
  })

  it('shows a skeleton under the way back while the document loads', async () => {
    vi.mocked(docsApi.getUserApiDocs).mockReturnValue(new Promise(() => {}))
    const wrapper = await mountView()

    expect(wrapper.find('[data-testid="api-docs-loading"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="api-docs-back"]').attributes('href')).toBe('/my-account?tab=api&tokens=rest')
    expect(wrapper.find('[data-testid="api-docs-reference"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('says the Engine is too old for a 404, with nothing to retry', async () => {
    vi.mocked(docsApi.getUserApiDocs).mockRejectedValue(httpError(404))
    const wrapper = await mountView()

    expect(wrapper.find('[data-testid="api-docs-back"]').exists()).toBe(true)
    const state = wrapper.get('[data-testid="api-docs-too-old"]')
    expect(state.text()).toContain('settings.api.docs.too-old.title')
    expect(state.text()).toContain('settings.api.docs.too-old.desc')
    expect(wrapper.find('[data-testid="api-docs-retry"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="api-docs-reference"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('says the Engine does not answer for a 503 and loads again on Retry', async () => {
    vi.mocked(docsApi.getUserApiDocs).mockRejectedValueOnce(httpError(503)).mockResolvedValue(DOCUMENT)
    const wrapper = await mountView()

    expect(wrapper.get('[data-testid="api-docs-unreachable"]').text()).toContain('settings.api.docs.unreachable.title')
    await wrapper.get('[data-testid="api-docs-retry"]').trigger('click')
    await flushPromises()

    expect(docsApi.getUserApiDocs).toHaveBeenCalledTimes(2)
    expect(wrapper.find('[data-testid="api-docs-unreachable"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="api-docs-reference"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('offers Retry for any other failure', async () => {
    vi.mocked(docsApi.getUserApiDocs).mockRejectedValue(new Error('offline'))
    const wrapper = await mountView()

    expect(wrapper.get('[data-testid="api-docs-failed"]').text()).toContain('settings.api.docs.failed.title')
    expect(wrapper.find('[data-testid="api-docs-retry"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('shows the empty state, not Scalar, when the document has no operation', async () => {
    vi.mocked(docsApi.getUserApiDocs).mockResolvedValue({ ...DOCUMENT, paths: {} })
    const wrapper = await mountView()

    expect(wrapper.get('[data-testid="api-docs-empty"]').text()).toContain('settings.api.docs.empty.title')
    expect(wrapper.find('[data-testid="api-docs-reference"]').exists()).toBe(false)
    wrapper.unmount()
  })
})
