import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { resolveSetupGuardRedirect } from '@/app/router/setup-guard'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { hostingPageSegment } from './hosting-service'
import { hostingRoutes, REMOVED_HOSTING_PAGE_TARGET } from './hosting.routes'

// The `user.hosting.pages` the backend sends: a panel that is one server has Usage, a multi-server panel does not; DNS and the e-mail
// pages come with the services' servers. A paid panel's client never gets Usage (`planUsageOnServices`): only Community keeps it.
const COMMUNITY = ['usage', 'containers']
const PRO = ['usage', 'containers', 'dns', 'email-addresses', 'email-forwarders']
const MULTI = ['containers', 'dns', 'email-addresses', 'email-forwarders']
const MULTI_BARE = ['containers']

describe('hosting routes', () => {
  it('sends /hosting/ to the first page the menu lists: Usage on Community only', () => {
    setActivePinia(createPinia())
    const frame = hostingRoutes.find(route => route.name === 'hosting')!
    expect(frame.redirect).toBeUndefined()
    const first = frame.children!.find(route => route.name === 'hosting-first-page')!
    expect(first.path).toBe('/hosting/')
    const enter = first.beforeEnter as () => unknown

    expect(enter()).toBe('/')
    useSessionStore().hydrateHome({ app: { ...editionApp('single-server-community') }, user: { hosting: { pages: COMMUNITY, service_switcher: false } } } as never)
    expect(enter()).toBe('/my-server')
    useSessionStore().hydrateHome({ app: { ...editionApp('single-server-pro') }, user: { hosting: { pages: PRO, service_switcher: false } } } as never)
    expect(enter()).toBe('/hosting/dns')
    useSessionStore().hydrateHome({ app: { ...editionApp('single-server-pro') }, user: { hosting: { pages: COMMUNITY, service_switcher: false } } } as never)
    expect(enter()).toBe('/hosting/containers')
    useSessionStore().hydrateHome({ app: { ...editionApp('multi-server-business') }, user: { hosting: { pages: MULTI, service_switcher: true } } } as never)
    expect(enter()).toBe('/hosting/dns')
    useSessionStore().hydrateHome({ app: { ...editionApp('multi-server-business') }, user: { hosting: { pages: MULTI_BARE, service_switcher: false } } } as never)
    expect(enter()).toBe('/hosting/containers')
  })

  it('opens Usage on Community and sends it on to the first page of the menu on a paid panel', () => {
    setActivePinia(createPinia())
    const frame = hostingRoutes.find(route => route.name === 'hosting')!
    const enter = frame.children!.find(route => route.path === '/my-server')!.beforeEnter as () => unknown

    useSessionStore().hydrateHome({ app: { ...editionApp('single-server-community') }, user: { hosting: { pages: COMMUNITY, service_switcher: false } } } as never)
    expect(enter()).toBe(true)
    for (const edition of ['single-server-pro', 'single-server-business']) {
      useSessionStore().hydrateHome({ app: { ...editionApp(edition) }, user: { hosting: { pages: PRO, service_switcher: false } } } as never)
      expect([edition, enter()]).toEqual([edition, '/hosting/dns'])
      useSessionStore().hydrateHome({ app: { ...editionApp(edition) }, user: { hosting: { pages: COMMUNITY, service_switcher: false } } } as never)
      expect([edition, enter()]).toEqual([edition, '/hosting/containers'])
    }
  })

  it('is one frame in every edition: no Summary and none of the sections that live in a project\'s Advanced tab', () => {
    const frame = hostingRoutes.find(route => route.name === 'hosting')!
    expect(frame.children!.map(route => route.path)).toEqual([
      '/hosting/',
      '/my-server',
      '/hosting/email-addresses',
      '/hosting/email-forwarders',
      '/hosting/dns',
      '/hosting/no-email-server',
      '/hosting/containers',
    ])
    for (const removed of ['summary', 'domains', 'ftp', 'sftp', 'databases', 'cron', 'file-manager']) {
      expect(frame.children!.some(route => route.path === `/hosting/${removed}`)).toBe(false)
    }
  })

  it('has /hosting/email-addresses as a child of the frame with the email-addresses title and a lazy view', () => {
    const frame = hostingRoutes.find(route => route.name === 'hosting')!
    const emailAddresses = frame.children!.find(route => route.path === '/hosting/email-addresses')!

    expect(emailAddresses.name).toBe('hosting-email-addresses')
    expect(emailAddresses.meta).toEqual({ title: 'email-addresses' })
    expect(typeof emailAddresses.component).toBe('function')
  })

  it('has /hosting/email-forwarders as a child of the frame with the email-forwarders title and a lazy view', () => {
    const frame = hostingRoutes.find(route => route.name === 'hosting')!
    const emailForwarders = frame.children!.find(route => route.path === '/hosting/email-forwarders')!

    expect(emailForwarders.name).toBe('hosting-email-forwarders')
    expect(emailForwarders.meta).toEqual({ title: 'email-forwarders' })
    expect(typeof emailForwarders.component).toBe('function')
  })

  it('has /hosting/containers as a child of the frame with the containers title and a lazy view', () => {
    const frame = hostingRoutes.find(route => route.name === 'hosting')!
    const containers = frame.children!.find(route => route.path === '/hosting/containers')!

    expect(containers.name).toBe('hosting-containers')
    expect(containers.meta).toEqual({ title: 'containers' })
    expect(typeof containers.component).toBe('function')
  })

  it('has /hosting/dns as a child of the frame with the dns title and a lazy view', () => {
    const frame = hostingRoutes.find(route => route.name === 'hosting')!
    const dns = frame.children!.find(route => route.path === '/hosting/dns')!

    expect(dns.name).toBe('hosting-dns')
    expect(dns.meta).toEqual({ title: 'dns' })
    expect(typeof dns.component).toBe('function')
  })

  it('keeps /hosting/email-addresses behind the login guard through the frame meta', () => {
    const frame = hostingRoutes.find(route => route.name === 'hosting')!
    const emailAddresses = frame.children!.find(route => route.path === '/hosting/email-addresses')!

    expect(frame.meta).toMatchObject({ requiresAuth: true })
    expect(emailAddresses).toBeDefined()
  })
})

// Each page opens when `user.hosting.pages` offers it, whatever the edition.
describe('hosting routes: the offered pages', () => {
  const frame = hostingRoutes.find(route => route.name === 'hosting')!
  const children = frame.children!
  const pages = frame.children!.map(child => ({ path: child.path, matched: [frame, child].map(record => ({ meta: record.meta ?? {} })) }))

  function enterAll (edition: string, offered: string[]): Record<string, unknown> {
    setActivePinia(createPinia())
    useSessionStore().hydrateHome({ app: { ...editionApp(edition) }, user: { hosting: { pages: offered, service_switcher: false } } } as never)
    return Object.fromEntries(children.map(child => [hostingPageSegment(child.path) ?? '', (child.beforeEnter as () => unknown)()]))
  }

  it('needs no capability of its own: the setup guard lets every panel in', () => {
    expect(frame.meta).not.toHaveProperty('capability')
    for (const edition of ['single-server-community', 'single-server-pro', 'multi-server-business']) {
      for (const page of pages) {
        expect(resolveSetupGuardRedirect(page, { app: { ...editionApp(edition) } }, true)).toBeUndefined()
      }
    }
  })

  it('gates every page on the offered pages', () => {
    expect(children.length).toBe(7)
    for (const child of children) {
      expect([child.path, typeof child.beforeEnter]).toEqual([child.path, 'function'])
    }
  })

  it.each([
    ['single-server-community', COMMUNITY],
    ['single-server-pro', PRO],
    ['single-server-business', PRO],
    ['multi-server-business', MULTI],
    ['multi-server-business', MULTI_BARE],
  ])('%s opens its offered pages and sends any other one to the first page of its menu', (edition, offered) => {
    // A paid panel never opens Usage, whatever the backend lists.
    const open = edition === 'single-server-community' ? offered : offered.filter(page => page !== 'usage')
    const first = open.find(page => page !== 'containers') ?? open[0]
    const entries = enterAll(edition, offered)
    const firstPath = first === 'usage' ? '/my-server' : `/hosting/${first}`
    for (const [segment, entry] of Object.entries(entries)) {
      let expected: true | string = open.includes(segment) ? true : firstPath
      if (segment === '') {
        expected = firstPath
      } else if (segment === 'no-email-server') {
        // It stands: whether the selected service has an e-mail server is the frame's call.
        expected = true
      } else if (!open.includes(segment) && segment.startsWith('email-')) {
        // An e-mail page without an e-mail server says so instead of opening another page.
        expected = '/hosting/no-email-server'
      }
      expect([segment, entry]).toEqual([segment, expected])
    }
  })

  it('opens the no-e-mail-server page on a panel whose e-mail pages another service offers (PA-1097 F2-2)', () => {
    // The panel lists the e-mail pages when any service has an e-mail server; sending this page back to them looped with the frame,
    // which sends a service without one here, and both pages stayed blank.
    for (const [edition, offered] of [['single-server-business', PRO], ['multi-server-business', MULTI]] as const) {
      expect([edition, enterAll(edition, [...offered])['no-email-server']]).toEqual([edition, true])
    }
  })

  it('a paid single-server user with DNS and e-mail servers opens /hosting/dns and the e-mail pages', () => {
    const entries = enterAll('single-server-pro', PRO)
    expect(entries.dns).toBe(true)
    expect(entries['email-addresses']).toBe(true)
    expect(entries['email-forwarders']).toBe(true)
    expect(entries.containers).toBe(true)
  })

  it('sends every page home without user.hosting (a guest, no /home yet)', () => {
    setActivePinia(createPinia())
    for (const child of children) {
      expect((child.beforeEnter as () => unknown)()).toBe('/')
    }
  })
})

describe('hosting routes: email-forwarders login guard', () => {
  it('keeps /hosting/email-forwarders behind the login guard', () => {
    const frame = hostingRoutes.find(route => route.name === 'hosting')!
    const emailForwarders = frame.children!.find(route => route.path === '/hosting/email-forwarders')!
    const matched = [frame, emailForwarders]

    expect(matched.some(record => record.meta?.requiresAuth === true)).toBe(true)
  })

  describe('the old My Hosting addresses', () => {
    const Plain = { render: () => null }

    function testRouter () {
      return createRouter({
        history: createMemoryHistory(),
        routes: [
          ...hostingRoutes,
          { path: '/projects', name: 'instances', component: Plain },
          { path: '/:pathMatch(.*)*', name: 'error', component: Plain },
        ],
      })
    }

    it.each([
      '/hosting/summary',
      '/hosting/domains',
      '/hosting/ftp',
      '/hosting/sftp',
      '/hosting/databases',
      '/hosting/cron',
      '/hosting/file-manager',
      '/hosting/summary?service=5',
      '/hosting/domains?service=5#top',
      '/hosting/file-manager/public_html',
      '/hosting/anything-else',
    ])('send %s to My Projects', async address => {
      const router = testRouter()

      await router.push(address)

      expect(REMOVED_HOSTING_PAGE_TARGET).toBe('/projects')
      expect(router.currentRoute.value.fullPath).toBe('/projects')
      expect(router.currentRoute.value.redirectedFrom?.path).toBe(address.split(/[?#]/, 1)[0])
    })

    it.each([
      ['/hosting/usage', '/my-server'],
      ['/hosting/usage/', '/my-server'],
      ['/hosting/usage?period=last-hour#graphs', '/my-server?period=last-hour#graphs'],
    ])('send %s, the old address of Usage, to %s', async (address, target) => {
      // The old address only: the page's own gate is the frame's (above).
      const router = createRouter({
        history: createMemoryHistory(),
        routes: [
          ...hostingRoutes.filter(route => route.name !== 'hosting'),
          { path: '/my-server', name: 'hosting-usage', component: Plain },
          { path: '/projects', name: 'instances', component: Plain },
        ],
      })

      await router.push(address)

      expect(router.currentRoute.value.fullPath).toBe(target)
      expect(router.currentRoute.value.name).toBe('hosting-usage')
    })

    it.each([
      ['/my-server', 'hosting-usage'],
      ['/hosting/email-addresses', 'hosting-email-addresses'],
      ['/hosting/email-forwarders', 'hosting-email-forwarders'],
      ['/hosting/dns', 'hosting-dns'],
      ['/hosting/containers', 'hosting-containers'],
      ['/hosting/', 'hosting-first-page'],
      ['/hosting', 'hosting-first-page'],
    ])('keep %s, a page of My Server', (address, name) => {
      expect(testRouter().resolve(address).name).toBe(name)
    })
  })
})
