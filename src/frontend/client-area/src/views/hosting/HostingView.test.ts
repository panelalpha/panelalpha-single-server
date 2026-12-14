import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { hostingPages } from '@/shared/session/home-access'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import { noEmailServerEntry } from './hosting-service'
import * as hostingApi from './hosting.api'
import { makeService } from './hosting.fixtures'
import HostingPagesSidebar from './HostingPagesSidebar.vue'
import HostingView from './HostingView.vue'

vi.mock('./hosting.api', () => ({ listServices: vi.fn(), getEmailDomains: vi.fn() }))

const Page = defineComponent({ props: { service: { type: Object, default: null } }, render: () => h('div', { 'data-testid': 'child-page' }) })
const Root = defineComponent({ render: () => h(RouterView) })

// The service-server children record their mount, so a test can prove that a page the service does not offer is never mounted (its GET
// would answer 404 with an error toast).
let mountedChildren: string[] = []
function probe (name: string) {
  return defineComponent({
    props: { service: { type: Object, default: null } },
    mounted () {
      mountedChildren.push(name)
    },
    render: () => h('div', { 'data-testid': 'child-page' }),
  })
}
const EmailAddressesProbe = probe('email-addresses')
const DnsProbe = probe('dns')
const EmailForwardersProbe = probe('email-forwarders')

// The `/home` of a single-server and a multi-server panel: `user.hosting` names the pages the backend offers, here with DNS and
// e-mail servers. The frame is the same; a multi-server panel has no one server, so no Usage. Usage is the Community panel's alone:
// a paid single-server panel lists it too, and the frame leaves it out (`hostingPages`).
const SINGLE_PAGES = ['usage', 'containers', 'dns', 'email-addresses', 'email-forwarders']
const MULTI_PAGES = ['containers', 'dns', 'email-addresses', 'email-forwarders']

function homeOf (singleServer: boolean, user: Record<string, unknown>, serviceSwitcher = !singleServer): Record<string, unknown> {
  return singleServer
    ? { app: { ...editionApp('single-server-community'), single_server: { active: true } }, user: { hosting: { pages: SINGLE_PAGES, service_switcher: false }, ...user } }
    : { app: { ...editionApp('multi-server-business'), single_server: { active: false } }, user: { hosting: { pages: MULTI_PAGES, service_switcher: serviceSwitcher }, ...user } }
}

// `gated`: `/hosting/no-email-server` has the gate of `hosting.routes.ts`, which reads the panel's pages, not the selected service.
async function mountFrame (path: string, hasHostingAccess: boolean, singleServer = false, serviceSwitcher = !singleServer, gated = false) {
  mountedChildren = []
  const pinia = createPinia()
  setActivePinia(pinia)
  useSessionStore().hydrateHome(homeOf(singleServer, { has_hosting_access: hasHostingAccess }, serviceSwitcher) as never)
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/instances', name: 'instances', component: { render: () => h('div', 'instances') } },
      { path: '/', component: { render: () => h('div', 'home') } },
      { path: '/hosting/', component: HostingView, redirect: '/my-server', children: [
        { path: '/my-server', component: Page },
        { path: '/hosting/email-addresses', component: EmailAddressesProbe },
        { path: '/hosting/email-forwarders', component: EmailForwardersProbe },
        { path: '/hosting/dns', component: DnsProbe },
        { path: '/hosting/containers', component: Page },
        { path: '/hosting/no-email-server', component: Page, ...(gated ? { beforeEnter: () => noEmailServerEntry(hostingPages(useSessionStore().home)) } : {}) },
      ] },
    ],
  })
  await router.push(path)
  await router.isReady()
  const wrapper = await mountKit(Root, { global: { plugins: [pinia, router] } })
  await flushPromises()
  return { wrapper, router }
}

function withDns (id = 1) {
  return makeService({
    id,
    privileges: ['hosting.manage_dns'],
    dns_server_enabled: true,
    plan_settings: { dns_management_enabled: true },
  })
}

describe('HostingView', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    sessionStorage.clear()
  })

  it('redirects to Instances without hosting access and never loads services', async () => {
    const { wrapper, router } = await mountFrame('/hosting/dns', false)

    expect(router.currentRoute.value.name).toBe('instances')
    expect(hostingApi.listServices).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('renders the title, the sidebar and the routed page for the selected service', async () => {
    vi.mocked(hostingApi.listServices).mockResolvedValue([withDns()])
    const { wrapper } = await mountFrame('/hosting/dns', true)

    // My Server in every edition: the Community frame, never the old multi-server My Hosting.
    expect(wrapper.get('[data-testid="hosting-title"]').text()).toBe('heading.navbar.tab.myServer')
    expect(wrapper.find('[data-testid="hosting-sidebar"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="child-page"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('shows the suspended view when the only service is suspended', async () => {
    vi.mocked(hostingApi.listServices).mockResolvedValue([makeService({ id: 1, status: 'suspended' })])
    const { wrapper } = await mountFrame('/hosting/dns', true)

    expect(wrapper.find('[data-testid="hosting-suspended-card"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="hosting-sidebar"]').exists()).toBe(false)
    wrapper.unmount()
  })

  const tabIds = (wrapper: Awaited<ReturnType<typeof mountFrame>>['wrapper']) => wrapper.findAll('[data-testid^="hosting-tab-"]').map(tab => tab.attributes('data-testid'))

  it('single-server without a service: the server Usage with no sidebar and a full width body', async () => {
    vi.mocked(hostingApi.listServices).mockResolvedValue([])
    const { wrapper, router } = await mountFrame('/my-server', true, true)

    expect(router.currentRoute.value.path).toBe('/my-server')
    expect(wrapper.find('[data-testid="hosting-server-usage-only"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="child-page"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="hosting-sidebar"]').exists()).toBe(false)
    expect(wrapper.find('.page-frame__body .v-col--cols-lg-12').exists()).toBe(true)
    wrapper.unmount()
  })

  it('single-server: one service without DNS or e-mail has no sidebar', async () => {
    vi.mocked(hostingApi.listServices).mockResolvedValue([makeService({ id: 1 })])
    const { wrapper } = await mountFrame('/my-server', true, true)

    expect(wrapper.find('[data-testid="child-page"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="hosting-sidebar"]').exists()).toBe(false)
    expect(wrapper.find('.page-frame__body .v-col--cols-lg-12').exists()).toBe(true)
    wrapper.unmount()
  })

  it('single-server: the sidebar lists Usage first when the service has DNS', async () => {
    vi.mocked(hostingApi.listServices).mockResolvedValue([withDns()])
    const { wrapper } = await mountFrame('/my-server', true, true)

    expect(wrapper.find('[data-testid="hosting-sidebar"]').exists()).toBe(true)
    // jsdom is narrower than 1200px, so the sidebar shows its tabs.
    expect(tabIds(wrapper)).toEqual(['hosting-tab-usage', 'hosting-tab-dns'])
    expect(wrapper.find('.page-frame__body .v-col--cols-lg-10').exists()).toBe(true)
    wrapper.unmount()
  })

  it('single-server: the sidebar lists Usage first when the service has e-mail only (review F6)', async () => {
    vi.mocked(hostingApi.listServices).mockResolvedValue([makeService({ id: 1, privileges: ['hosting.manage_email'], email_server_enabled: true })])
    const { wrapper } = await mountFrame('/my-server', true, true)

    expect(wrapper.find('[data-testid="hosting-sidebar"]').exists()).toBe(true)
    expect(tabIds(wrapper)).toEqual(['hosting-tab-usage', 'hosting-tab-email-addresses', 'hosting-tab-email-forwarders'])
    expect(wrapper.find('.page-frame__body .v-col--cols-lg-10').exists()).toBe(true)
    wrapper.unmount()
  })

  // The switcher is multi-server's (`user.hosting.service_switcher`), so two single-server services without DNS or
  // e-mail leave Usage alone, without a sidebar.
  it('single-server: two services without DNS or e-mail have no sidebar and no plan selector', async () => {
    vi.mocked(hostingApi.listServices).mockResolvedValue([makeService({ id: 1 }), makeService({ id: 2, domain: 'second.example.com' })])
    const { wrapper } = await mountFrame('/my-server', true, true)

    expect(wrapper.find('[data-testid="hosting-sidebar"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="hosting-plan-selector"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('single-server: Containers has no menu item, so the containers privilege alone brings no sidebar', async () => {
    vi.mocked(hostingApi.listServices).mockResolvedValue([makeService({ id: 1, privileges: ['hosting.manage_containers'] })])
    const { wrapper } = await mountFrame('/my-server', true, true)

    expect(wrapper.find('[data-testid="hosting-sidebar"]').exists()).toBe(false)
    expect(tabIds(wrapper)).toEqual([])
    wrapper.unmount()
  })

  it('multi-server: the plan selector shows for several services when /home names the switcher, and not otherwise', async () => {
    vi.mocked(hostingApi.listServices).mockResolvedValue([withDns(1), { ...withDns(2), domain: 'second.example.com' }])
    const withSwitcher = await mountFrame('/hosting/dns', true, false, true)
    expect(withSwitcher.wrapper.find('[data-testid="hosting-plan-selector"]').exists()).toBe(true)
    expect(withSwitcher.wrapper.text()).toContain('heading.navbar.tab.myServer')
    expect(withSwitcher.wrapper.text()).not.toContain('heading.navbar.tab.myHosting')
    withSwitcher.wrapper.unmount()

    // DNS alone is one menu item: without the switcher the frame needs no sidebar.
    const without = await mountFrame('/hosting/dns', true, false, false)
    expect(without.wrapper.find('[data-testid="hosting-sidebar"]').exists()).toBe(false)
    expect(without.wrapper.find('[data-testid="hosting-plan-selector"]').exists()).toBe(false)
    expect(without.wrapper.find('[data-testid="child-page"]').exists()).toBe(true)
    without.wrapper.unmount()
  })

  it('single-server: Usage renders with no sidebar while GET /services runs, and stays mounted when the service with DNS arrives', async () => {
    let release: (services: ReturnType<typeof makeService>[]) => void = () => {}
    vi.mocked(hostingApi.listServices).mockReturnValue(new Promise(resolve => {
      release = resolve
    }))
    const { wrapper } = await mountFrame('/my-server', true, true)

    const page = wrapper.get('[data-testid="child-page"]')
    expect(wrapper.find('[data-testid="hosting-sidebar"]').exists()).toBe(false)

    release([withDns()])
    await flushPromises()
    expect(wrapper.find('[data-testid="hosting-sidebar"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="child-page"]').element).toBe(page.element)
    wrapper.unmount()
  })

  describe('a paid single-server panel', () => {
    async function mountPaid (path: string, edition: string) {
      mountedChildren = []
      const pinia = createPinia()
      setActivePinia(pinia)
      useSessionStore().hydrateHome({
        app: { ...editionApp(edition), single_server: { active: true } },
        user: { has_hosting_access: true, hosting: { pages: SINGLE_PAGES, service_switcher: false } },
      } as never)
      const router = createRouter({
        history: createMemoryHistory(),
        routes: [{ path: '/hosting/', component: HostingView, children: [
          { path: '/my-server', component: Page },
          { path: '/hosting/dns', component: DnsProbe },
          { path: '/hosting/email-addresses', component: EmailAddressesProbe },
          { path: '/hosting/email-forwarders', component: EmailForwardersProbe },
          { path: '/hosting/containers', component: Page },
        ] }],
      })
      await router.push(path)
      await router.isReady()
      const wrapper = await mountKit(Root, { global: { plugins: [pinia, router] } })
      await flushPromises()
      return { wrapper, router }
    }

    it.each(['single-server-pro', 'single-server-business'])('%s: the menu has no Usage and Usage goes to the first page it lists', async edition => {
      vi.mocked(hostingApi.listServices).mockResolvedValue([makeService({
        id: 1,
        privileges: ['hosting.manage_dns', 'hosting.manage_email'],
        dns_server_enabled: true,
        email_server_enabled: true,
        plan_settings: { dns_management_enabled: true },
      })])
      const { wrapper, router } = await mountPaid('/my-server', edition)

      expect(router.currentRoute.value.path).toBe('/hosting/dns')
      expect(tabIds(wrapper)).toEqual(['hosting-tab-dns', 'hosting-tab-email-addresses', 'hosting-tab-email-forwarders'])
      expect(wrapper.find('[data-testid="hosting-server-usage-only"]').exists()).toBe(false)
      wrapper.unmount()
    })

    it('without a service: no server Usage, nothing below the title', async () => {
      vi.mocked(hostingApi.listServices).mockResolvedValue([])
      const { wrapper, router } = await mountPaid('/my-server', 'single-server-pro')

      expect(router.currentRoute.value.path).toBe('/my-server')
      expect(wrapper.find('[data-testid="hosting-server-usage-only"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="child-page"]').exists()).toBe(false)
      wrapper.unmount()
    })
  })

  describe('admin button in the frame head', () => {
    async function mountAdmin (path: string) {
      vi.mocked(hostingApi.listServices).mockResolvedValue([withDns()])
      const pinia = createPinia()
      setActivePinia(pinia)
      // The server offers the Admin Area to the panel's own administrator (`admin_area`).
      useSessionStore().hydrateHome({
        app: { ...editionApp('single-server-pro', { admin_area: true }), single_server: { active: true } },
        user: { has_hosting_access: true, is_ss_default: true, hosting: { pages: SINGLE_PAGES, service_switcher: false } },
        admin: { app_url: 'https://admin.example.com' },
      } as never)
      const router = createRouter({
        history: createMemoryHistory(),
        routes: [{ path: '/hosting/', component: HostingView, children: [
          { path: '/my-server', component: Page },
          { path: '/hosting/dns', component: DnsProbe },
          { path: '/hosting/containers', component: Page },
        ] }],
      })
      await router.push(path)
      await router.isReady()
      const wrapper = await mountKit(Root, { global: { plugins: [pinia, router] } })
      await flushPromises()
      return { wrapper, router }
    }

    it('never shows on a paid panel, even for its own administrator: the frame has no Usage there and opens DNS', async () => {
      const { wrapper, router } = await mountAdmin('/my-server')

      expect(router.currentRoute.value.path).toBe('/hosting/dns')
      expect(wrapper.find('[data-testid="usage-admin-button"]').exists()).toBe(false)
      wrapper.unmount()
    })

    it('is hidden where the server does not offer the Admin Area (admin_area), and without the admin app_url', async () => {
      vi.mocked(hostingApi.listServices).mockResolvedValue([makeService({ id: 1 })])
      for (const [adminArea, admin] of [[false, { app_url: 'https://admin.example.com' }], [true, {}]] as const) {
        const { wrapper } = await mountFrame('/my-server', true, true)
        useSessionStore().hydrateHome({ app: { ...editionApp('single-server-pro', { admin_area: adminArea }), single_server: { active: true } }, user: { has_hosting_access: true, is_ss_default: true, hosting: { pages: SINGLE_PAGES, service_switcher: false } }, admin } as never)
        await flushPromises()
        expect(wrapper.find('[data-testid="usage-admin-button"]').exists()).toBe(false)
        wrapper.unmount()
      }
    })

    it('is hidden on the Community panel and on a multi-server panel, even for the admin with an app_url (review F6)', async () => {
      vi.mocked(hostingApi.listServices).mockResolvedValue([makeService({ id: 1 })])
      for (const app of [{ single_server: { active: true }, ...editionApp('single-server-community') }, { single_server: { active: false }, ...editionApp('multi-server-business') }]) {
        const { wrapper } = await mountFrame('/my-server', true, true)
        useSessionStore().hydrateHome({ app, user: { has_hosting_access: true, is_ss_default: true }, admin: { app_url: 'https://admin.example.com' } } as never)
        await flushPromises()
        expect(wrapper.find('[data-testid="usage-admin-button"]').exists()).toBe(false)
        wrapper.unmount()
      }
    })
  })

  it('single-server: another page waits for GET /services, as legacy', async () => {
    vi.mocked(hostingApi.listServices).mockReturnValue(new Promise(() => {}))
    const { wrapper } = await mountFrame('/hosting/dns', true, true)

    expect(wrapper.find('[data-testid="child-page"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="hosting-sidebar"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('single-server without a service: another page goes to Usage', async () => {
    vi.mocked(hostingApi.listServices).mockResolvedValue([])
    const { wrapper, router } = await mountFrame('/hosting/dns', true, true)

    await vi.waitFor(() => expect(router.currentRoute.value.path).toBe('/my-server'))
    expect(wrapper.find('[data-testid="child-page"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('single-server: no page the menu does not offer mounts, whatever the service would allow', async () => {
    // The service grants every section, as the paid editions' services do, but has no DNS or e-mail server: the menu offers Usage
    // only (the other sections are in each project's Advanced tab).
    vi.mocked(hostingApi.listServices).mockResolvedValue([makeService({
      id: 1,
      privileges: ['hosting.manage_domains', 'hosting.manage_ftp', 'hosting.manage_sftp', 'hosting.manage_mysql', 'hosting.manage_cron', 'hosting.manage_file_manager', 'hosting.manage_email', 'hosting.manage_dns'],
    })])
    for (const page of ['email-addresses', 'email-forwarders', 'dns']) {
      const { wrapper, router } = await mountFrame(`/hosting/${page}`, true, true)

      // An e-mail page without an e-mail server says so; DNS goes on to Usage.
      const target = page === 'dns' ? '/my-server' : '/hosting/no-email-server'
      await vi.waitFor(() => expect([page, router.currentRoute.value.path]).toEqual([page, target]))
      expect([page, mountedChildren]).toEqual([page, []])
      wrapper.unmount()
    }
    expect(hostingApi.getEmailDomains).not.toHaveBeenCalled()
  })

  it('single-server: a direct visit to the e-mail pages without an e-mail server says so and never mounts them', async () => {
    vi.mocked(hostingApi.listServices).mockResolvedValue([makeService({ id: 1, privileges: ['hosting.manage_email'] })])
    const { wrapper, router } = await mountFrame('/hosting/email-addresses', true, true)

    await vi.waitFor(() => expect(router.currentRoute.value.path).toBe('/hosting/no-email-server'))
    expect(mountedChildren).not.toContain('email-addresses')
    expect(wrapper.find('[data-testid="child-page"]').exists()).toBe(true)
    // The store only asks for the address records when the service sends an e-mail server.
    expect(hostingApi.getEmailDomains).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('single-server: the e-mail page stays when the service offers an e-mail server', async () => {
    vi.mocked(hostingApi.listServices).mockResolvedValue([makeService({
      id: 1,
      privileges: ['hosting.manage_email'],
      email_server_enabled: true,
    })])
    const { wrapper, router } = await mountFrame('/hosting/email-addresses', true, true)

    expect(router.currentRoute.value.path).toBe('/hosting/email-addresses')
    expect(mountedChildren).toContain('email-addresses')
    wrapper.unmount()
  })

  // The panel offers the e-mail pages because another service has an e-mail server. The frame sends the selected service, which has
  // none, to the no-e-mail-server page, whose gate must not send it back (no page, no notice, no request).
  describe('two services, one with an e-mail server', () => {
    const withoutEmail = makeService({ id: 1, privileges: ['hosting.manage_email'] })
    const withEmail = makeService({ id: 2, privileges: ['hosting.manage_email'], email_server_enabled: true })

    it.each([true, false])('the service without one shows the no-e-mail-server page (single server: %s)', async singleServer => {
      vi.mocked(hostingApi.listServices).mockResolvedValue([withoutEmail, withEmail])
      for (const path of ['/hosting/email-addresses', '/hosting/no-email-server']) {
        sessionStorage.setItem('selectedPlanId', '1')
        const { wrapper, router } = await mountFrame(path, true, singleServer, true, true)

        await vi.waitFor(() => expect([path, router.currentRoute.value.path]).toEqual([path, '/hosting/no-email-server']))
        await vi.waitFor(() => expect([path, wrapper.find('[data-testid="child-page"]').exists()]).toEqual([path, true]))
        expect(mountedChildren).not.toContain('email-addresses')
        wrapper.unmount()
      }
      expect(hostingApi.getEmailDomains).not.toHaveBeenCalled()
    })

    it('the service with one leaves the no-e-mail-server page for its e-mail page', async () => {
      sessionStorage.setItem('selectedPlanId', '2')
      vi.mocked(hostingApi.listServices).mockResolvedValue([withoutEmail, withEmail])
      const { wrapper, router } = await mountFrame('/hosting/no-email-server', true, true, true, true)

      await vi.waitFor(() => expect(router.currentRoute.value.path).toBe('/hosting/email-addresses'))
      await vi.waitFor(() => expect(mountedChildren).toContain('email-addresses'))
      wrapper.unmount()
    })
  })

  it('multi-server: a DNS page without a DNS server goes to the first page the menu lists and never mounts', async () => {
    vi.mocked(hostingApi.listServices).mockResolvedValue([makeService({ id: 1, privileges: ['hosting.manage_dns', 'hosting.manage_email'], email_server_enabled: true })])
    const { router } = await mountFrame('/hosting/dns', true, false)

    await vi.waitFor(() => expect(router.currentRoute.value.path).toBe('/hosting/email-addresses'))
    expect(mountedChildren).not.toContain('dns')
  })

  it('single-server: a failed GET /services keeps the frame empty (title and alert only)', async () => {
    vi.mocked(hostingApi.listServices).mockRejectedValue(new Error('offline'))
    const { wrapper } = await mountFrame('/my-server', true, true)

    expect(wrapper.find('[data-testid="hosting-server-usage-only"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="child-page"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('multi-server without a service still renders nothing below the title', async () => {
    vi.mocked(hostingApi.listServices).mockResolvedValue([])
    const { wrapper } = await mountFrame('/hosting/dns', true)

    expect(wrapper.find('[data-testid="hosting-server-usage-only"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="child-page"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('selects the service of ?id= and removes the id from the query', async () => {
    vi.mocked(hostingApi.listServices).mockResolvedValue([withDns(1), withDns(2)])
    const { wrapper, router } = await mountFrame('/hosting/dns?id=2', true)

    await vi.waitFor(() => expect(router.currentRoute.value.query.id).toBeUndefined())
    expect(wrapper.get('[data-testid="hosting-sidebar"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('prefers the plan remembered in sessionStorage over ?id=', async () => {
    sessionStorage.setItem('selectedPlanId', '2')
    vi.mocked(hostingApi.listServices).mockResolvedValue([withDns(1), withDns(2)])
    const { wrapper, router } = await mountFrame('/hosting/dns?id=1', true)

    expect(router.currentRoute.value.query.id).toBe('1')
    wrapper.unmount()
  })

  describe('plan change', () => {
    // The DNS page needs a service that offers DNS, otherwise the entry rule sends the first load to Usage before the plan can change.
    const withDnsService = makeService({
      id: 1,
      privileges: ['hosting.manage_dns'],
      dns_server_enabled: true,
      plan_settings: { dns_management_enabled: true },
    })
    const withoutDns = makeService({ id: 2, privileges: [] })

    async function changePlan (path: string, singleServer: boolean, target: ReturnType<typeof makeService>) {
      vi.mocked(hostingApi.listServices).mockResolvedValue([withDnsService, withoutDns])
      const { wrapper, router } = await mountFrame(path, true, singleServer)
      const push = vi.spyOn(router, 'push')
      wrapper.findComponent(HostingPagesSidebar).vm.$emit('update:active-service', target)
      await flushPromises()
      return { wrapper, router, push }
    }

    it('single-server: a page the service does not offer is gone before the plan change', async () => {
      const { wrapper, router, push } = await changePlan('/hosting/email-addresses', true, withDnsService)

      expect(push).not.toHaveBeenCalled()
      // No e-mail server on the service: the page that says so.
      expect(router.currentRoute.value.path).toBe('/hosting/no-email-server')
      wrapper.unmount()
    })

    it('single-server: stays on Usage', async () => {
      const { wrapper, router, push } = await changePlan('/my-server', true, withoutDns)

      expect(push).not.toHaveBeenCalled()
      expect(router.currentRoute.value.path).toBe('/my-server')
      wrapper.unmount()
    })

    it('single-server: stays on DNS when the new service has DNS', async () => {
      const withDns = makeService({
        id: 3,
        dns_server_enabled: true,
        privileges: ['hosting.manage_dns'],
        plan_settings: { dns_management_enabled: true },
      })
      const { wrapper, router, push } = await changePlan('/hosting/dns', true, withDns)

      expect(push).not.toHaveBeenCalled()
      expect(router.currentRoute.value.path).toBe('/hosting/dns')
      wrapper.unmount()
    })

    it('single-server: DNS without DNS for the new service goes to Usage', async () => {
      const { wrapper, router, push } = await changePlan('/hosting/dns', true, withoutDns)

      expect(push).toHaveBeenCalledTimes(1)
      expect(push).toHaveBeenCalledWith('/my-server')
      expect(router.currentRoute.value.path).toBe('/my-server')
      wrapper.unmount()
    })

    it('multi-server: a service without DNS sends the page to the first one its menu lists', async () => {
      const emailOnly = makeService({ id: 3, privileges: ['hosting.manage_email'], email_server_enabled: true })
      const { wrapper, router, push } = await changePlan('/hosting/dns', false, emailOnly)

      expect(push).toHaveBeenCalledWith('/hosting/email-addresses')
      expect(router.currentRoute.value.path).toBe('/hosting/email-addresses')
      wrapper.unmount()
    })
  })
})
