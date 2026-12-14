import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import { resolveSetupGuardRedirect } from '@/app/router/setup-guard'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import * as hostingApi from './hosting.api'
import { makeService } from './hosting.fixtures'
import { hostingRoutes } from './hosting.routes'

// Every edition reaches the one My Server frame through the real routes (the page gate on `user.hosting.pages`, the frame and
// its service rule): the server decides which pages a panel offers, the frame is the same. The pages themselves are probes: this
// is about who gets in, the pages have their own tests.

vi.mock('./hosting.api', () => ({ listServices: vi.fn(), getEmailDomains: vi.fn(async () => []) }))

let mounted: string[] = []
function probe (name: string) {
  return { default: defineComponent({ props: { service: { type: Object, default: null } }, mounted: () => mounted.push(name), render: () => h('div', { 'data-testid': `page-${name}` }) }) }
}
vi.mock('@/views/hosting/dns/DnsView.vue', () => probe('dns'))
vi.mock('@/views/hosting/email-addresses/EmailAddressesView.vue', () => probe('email-addresses'))
vi.mock('@/views/hosting/email-forwarders/EmailForwardersView.vue', () => probe('email-forwarders'))
vi.mock('@/views/hosting/usage/UsageView.vue', () => probe('usage'))
vi.mock('@/views/hosting/containers/ContainersView.vue', () => probe('containers'))

const Root = defineComponent({ render: () => h(RouterView) })

/** A Pro service with a DNS and an e-mail server, DNS management on its plan and the privileges for both. */
const service = makeService({
  id: 1,
  privileges: ['hosting.manage_dns', 'hosting.manage_email'],
  dns_server_enabled: true,
  email_server_enabled: true,
  plan_settings: { dns_management_enabled: true },
})

async function open (path: string, edition: string, pages: string[]) {
  mounted = []
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.hydrateHome({
    app: editionApp(edition),
    user: { has_hosting_access: true, hosting: { pages, service_switcher: false } },
  } as never)
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/', component: { render: () => h('div', 'home') } }, { path: '/projects', name: 'instances', component: { render: () => h('div') } }, ...hostingRoutes],
  })
  // The app's global guard: the setup gate (the old `meta.storeSetup` rule lived there).
  router.beforeEach(to => resolveSetupGuardRedirect(to, session.home, true) ?? true)
  await router.push(path)
  await router.isReady()
  const wrapper = await mountKit(Root, { global: { plugins: [pinia, router] } })
  await flushPromises()
  return { wrapper, router }
}

describe('the My Server pages a panel offers', () => {
  beforeEach(() => {
    vi.mocked(hostingApi.listServices).mockResolvedValue([service])
  })

  // What the backend lists in `user.hosting.pages` for this service: a single-server panel's Usage, a multi-server panel without it.
  const SINGLE = ['usage', 'containers', 'dns', 'email-addresses', 'email-forwarders']
  const MULTI = ['containers', 'dns', 'email-addresses', 'email-forwarders']

  it.each([
    ['single-server-pro', SINGLE],
    ['single-server-business', SINGLE],
    ['multi-server-business', MULTI],
  ])('%s opens DNS and the e-mail pages of a service with those servers, in My Server', async (edition, pages) => {
    for (const path of ['/hosting/dns', '/hosting/email-addresses', '/hosting/email-forwarders']) {
      const { wrapper, router } = await open(path, edition, pages)
      expect(router.currentRoute.value.path).toBe(path)
      expect(mounted).toEqual([path.replace('/hosting/', '')])
      expect(wrapper.text()).toContain('heading.navbar.tab.myServer')
      expect(wrapper.text()).not.toContain('heading.navbar.tab.myHosting')
      wrapper.unmount()
    }
  })

  it('the Community panel: /hosting/ lands on Usage, at /my-server', async () => {
    const { wrapper, router } = await open('/hosting/', 'single-server-community', ['usage', 'containers'])
    expect(router.currentRoute.value.path).toBe('/my-server')
    expect(mounted).toEqual(['usage'])
    wrapper.unmount()
  })

  it('the Community panel: the old /hosting/usage leads to /my-server, with its query and hash', async () => {
    const { wrapper, router } = await open('/hosting/usage?period=last-hour#graphs', 'single-server-community', ['usage', 'containers'])
    expect(router.currentRoute.value.fullPath).toBe('/my-server?period=last-hour#graphs')
    expect(mounted).toEqual(['usage'])
    wrapper.unmount()
  })

  it.each(['single-server-pro', 'single-server-business'])('%s shows a client no server Usage: /hosting/, /my-server and /hosting/usage land on the first page its menu lists', async edition => {
    for (const path of ['/hosting/', '/my-server', '/hosting/usage']) {
      const { wrapper, router } = await open(path, edition, SINGLE)
      expect(router.currentRoute.value.path).toBe('/hosting/dns')
      expect(mounted).toEqual(['dns'])
      wrapper.unmount()
    }
  })

  it('a paid panel without DNS or e-mail: /my-server and /hosting/usage lead to the only page left, the all-projects Containers', async () => {
    for (const path of ['/my-server', '/hosting/usage']) {
      const { wrapper, router } = await open(path, 'single-server-pro', ['usage', 'containers'])
      expect(router.currentRoute.value.path).toBe('/hosting/containers')
      expect(mounted).not.toContain('usage')
      wrapper.unmount()
    }
  })

  it('a multi-server panel offers no Usage: /hosting/, /my-server and /hosting/usage land on the first page its menu lists', async () => {
    for (const path of ['/hosting/', '/my-server', '/hosting/usage']) {
      const { wrapper, router } = await open(path, 'multi-server-business', MULTI)
      expect(router.currentRoute.value.path).toBe('/hosting/dns')
      expect(mounted).not.toContain('usage')
      expect(wrapper.text()).toContain('heading.navbar.tab.myServer')
      wrapper.unmount()
    }
  })

  it('the old My Hosting pages (Summary, FTP) are no routes of the frame in any edition: their addresses lead to My Projects', async () => {
    for (const edition of ['single-server-community', 'single-server-pro', 'multi-server-business']) {
      const { wrapper, router } = await open('/hosting/summary', edition, edition.startsWith('multi') ? MULTI : SINGLE)
      expect(router.currentRoute.value.path).toBe('/projects')
      expect(router.currentRoute.value.matched.map(record => record.name)).toEqual(['instances'])
      expect(mounted).toEqual([])
      wrapper.unmount()
    }
    expect(hostingRoutes[0]!.children!.map(route => route.path)).not.toContain('/hosting/ftp')
  })

  it('Community: DNS is not offered, so the page goes to Usage', async () => {
    const { wrapper, router } = await open('/hosting/dns', 'single-server-community', ['usage', 'containers'])
    expect(router.currentRoute.value.path).toBe('/my-server')
    expect(mounted).not.toContain('dns')
    wrapper.unmount()
  })

  it('a user without hosting pages lands home', async () => {
    const { wrapper, router } = await open('/hosting/usage', 'single-server-pro', [])
    expect(router.currentRoute.value.path).toBe('/')
    wrapper.unmount()
  })
})
