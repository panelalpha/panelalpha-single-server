import type { HostingService } from './hosting.types'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it } from 'vitest'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import { makeService } from './hosting.fixtures'
import { useHostingStore } from './hosting.store'
import HostingPagesSidebar from './HostingPagesSidebar.vue'

const Page = defineComponent({ render: () => h('div') })

// The `user.hosting.pages` the backend offers, here with DNS and e-mail servers on the user's services: a panel that is one server
// has Usage, a multi-server panel does not, and a paid panel leaves it out (`hostingPages`). The menu is the same component everywhere;
// only this list differs.
const SERVER_PAGES = ['usage', 'containers', 'dns', 'email-addresses', 'email-forwarders']
const MULTI_PAGES = ['containers', 'dns', 'email-addresses', 'email-forwarders']

interface HomeOptions {
  edition?: string
  pages?: string[]
  serviceSwitcher?: boolean
}

function homeOf ({ edition = 'single-server-community', pages = SERVER_PAGES, serviceSwitcher = true }: HomeOptions = {}) {
  return {
    app: { ...editionApp(edition) },
    user: { hosting: { pages, service_switcher: serviceSwitcher } },
  }
}

const width = window.innerWidth

interface SidebarOptions extends HomeOptions {
  innerWidth: number
  service?: HostingService
  services?: HostingService[]
  dot?: boolean
}

async function mountSidebar (path: string, options: SidebarOptions) {
  window.innerWidth = options.innerWidth
  const pinia = createPinia()
  setActivePinia(pinia)
  useSessionStore().hydrateHome(homeOf(options) as never)
  if (options.dot) {
    const hosting = useHostingStore()
    hosting.showEmailRecordConfiguration = true
    hosting.isEmailRecordsConfigured = false
  }
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/my-server', component: Page }, { path: '/hosting/:page', component: Page }],
  })
  await router.push(path)
  await router.isReady()
  const service = options.service ?? { ...makeService({ id: 1, privileges: ['hosting.manage_ftp', 'hosting.manage_email'] }), email_server_enabled: true } as HostingService
  // The plan selector shows from two services, so the default case has a second one.
  const others = options.service === undefined ? [makeService({ id: 2, domain: 'second.example.com' })] : []
  const wrapper = await mountKit(HostingPagesSidebar, {
    props: { services: options.services ?? [service, ...others], activeService: service },
    global: { plugins: [pinia, router] },
  })
  await flushPromises()
  return wrapper
}

// Mobile viewport: the tabs variant of the sidebar renders below the `lg` breakpoint (976 px).
describe('HostingPagesSidebar tabs', () => {
  afterEach(() => {
    window.innerWidth = width
  })

  it('selects the tab of the current route', async () => {
    const wrapper = await mountSidebar('/my-server', { innerWidth: 500 })

    expect(wrapper.get('[data-testid="hosting-tab-usage"]').classes()).toContain('v-tab--selected')
    wrapper.unmount()
  })

  it('selects no tab on a route without its own tab (the Containers page, which opens by its address)', async () => {
    const wrapper = await mountSidebar('/hosting/containers', { innerWidth: 500 })

    expect(wrapper.findAll('.v-tab').length).toBeGreaterThan(0)
    expect(wrapper.findAll('.v-tab--selected')).toHaveLength(0)
    wrapper.unmount()
  })
})

describe('HostingPagesSidebar list and tabs (kit-pages-sidebar-advanced)', () => {
  beforeEach(() => {
    window.innerWidth = width
  })

  afterEach(() => {
    window.innerWidth = width
  })

  it('lista: selektor planu, grupy Manage i Email, kropka, aktywna z trasy', async () => {
    const wrapper = await mountSidebar('/my-server', { innerWidth: 1500, dot: true })

    expect(wrapper.get('[data-testid="hosting-plan-selector"]').exists()).toBe(true)
    expect(wrapper.findAll('.v-list-subheader').map(item => item.text()))
      .toEqual(['heading.hosting.sidebar.manage.title', 'heading.hosting.sidebar.email.title'])
    expect(wrapper.findAll('.v-list-item').map(item => item.attributes('data-testid')))
      .toEqual(['hosting-sidebar-usage', 'hosting-sidebar-email-addresses', 'hosting-sidebar-email-forwarders'])
    expect(wrapper.get('[data-testid="hosting-sidebar-email-addresses"]').find('[data-testid="hosting-sidebar-email-dot"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="hosting-sidebar-usage"]').classes()).toContain('v-list-item--active')
    expect(wrapper.get('[data-testid="hosting-sidebar-email-addresses"]').attributes('href')).toBe('/hosting/email-addresses')
    wrapper.unmount()
  })

  it('lista bez pozycji e-mail nie ma grupy Email', async () => {
    const wrapper = await mountSidebar('/my-server', {
      innerWidth: 1500,
      service: makeService({ id: 1, privileges: ['hosting.manage_ftp'] }),
    })

    expect(wrapper.findAll('.v-list-subheader').map(item => item.text()))
      .toEqual(['heading.hosting.sidebar.manage.title'])
    expect(wrapper.find('[data-testid="hosting-sidebar-email-dot"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('zakładki: pozycje po kolei, kropka, selektor nad paskiem', async () => {
    const wrapper = await mountSidebar('/my-server', { innerWidth: 500, dot: true })

    expect(wrapper.get('[data-testid="hosting-tabs"]').exists()).toBe(true)
    expect(wrapper.findAll('.v-tab').map(tab => tab.attributes('data-testid')))
      .toEqual(['hosting-tab-usage', 'hosting-tab-email-addresses', 'hosting-tab-email-forwarders'])
    expect(wrapper.find('[data-testid="hosting-tab-email-dot"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="hosting-plan-selector"]').exists()).toBe(true)
    wrapper.unmount()
  })
})

// One menu in every edition: the list follows the offered pages and the service, the switcher `user.hosting.service_switcher`.
describe('HostingPagesSidebar on each kind of panel', () => {
  afterEach(() => {
    window.innerWidth = width
  })

  // A service with every privilege and both servers: only the offered pages limit the list.
  const full = {
    ...makeService({ id: 1, privileges: ['hosting.manage_domains', 'hosting.manage_ftp', 'hosting.manage_sftp', 'hosting.manage_mysql', 'hosting.manage_cron', 'hosting.manage_file_manager', 'hosting.manage_dns', 'hosting.manage_email', 'hosting.manage_containers'] }),
    dns_server_enabled: true,
    email_server_enabled: true,
    plan_settings: { dns_management_enabled: true },
  } as HostingService
  const second = makeService({ id: 2, domain: 'second.example.com' })
  const items = (wrapper: Awaited<ReturnType<typeof mountSidebar>>) => wrapper.findAll('.v-list-item').map(item => item.attributes('data-testid'))

  it.each([
    ['single-server-community', ['usage', 'containers'], ['hosting-sidebar-usage']],
    ['single-server-pro', SERVER_PAGES, ['hosting-sidebar-dns', 'hosting-sidebar-email-addresses', 'hosting-sidebar-email-forwarders']],
    ['single-server-business', SERVER_PAGES, ['hosting-sidebar-dns', 'hosting-sidebar-email-addresses', 'hosting-sidebar-email-forwarders']],
    ['multi-server-business', MULTI_PAGES, ['hosting-sidebar-dns', 'hosting-sidebar-email-addresses', 'hosting-sidebar-email-forwarders']],
  ])('%s: the offered pages of the one menu, never Containers or a project\'s hosting sections', async (edition, pages, expected) => {
    const wrapper = await mountSidebar('/hosting/dns', { innerWidth: 1500, edition, pages, service: full, services: [full, second], serviceSwitcher: false })
    expect(items(wrapper)).toEqual(expected)
    expect(wrapper.find('[data-testid="hosting-plan-selector"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('the same offered pages give the same menu on every paid panel, and Community adds Usage first', async () => {
    const lists: Array<Array<string | undefined>> = []
    for (const edition of ['single-server-community', 'single-server-pro', 'single-server-business', 'multi-server-business']) {
      const wrapper = await mountSidebar('/hosting/dns', { innerWidth: 1500, edition, pages: SERVER_PAGES, service: full, services: [full] })
      lists.push(items(wrapper))
      wrapper.unmount()
    }
    expect(lists[0]).toEqual(['hosting-sidebar-usage', 'hosting-sidebar-dns', 'hosting-sidebar-email-addresses', 'hosting-sidebar-email-forwarders'])
    for (const paid of lists.slice(1)) {
      expect(paid).toEqual(['hosting-sidebar-dns', 'hosting-sidebar-email-addresses', 'hosting-sidebar-email-forwarders'])
    }
  })

  it.each([['single-server-pro', SERVER_PAGES], ['multi-server-business', MULTI_PAGES]])('%s: the switcher for several services when /home names it, and not otherwise', async (edition, pages) => {
    const on = await mountSidebar('/hosting/dns', { innerWidth: 1500, edition, pages, service: full, services: [full, second], serviceSwitcher: true })
    expect(on.find('[data-testid="hosting-plan-selector"]').exists()).toBe(true)
    on.unmount()

    const off = await mountSidebar('/hosting/dns', { innerWidth: 1500, edition, pages, service: full, services: [full, second], serviceSwitcher: false })
    expect(off.find('[data-testid="hosting-plan-selector"]').exists()).toBe(false)
    off.unmount()
  })
})
