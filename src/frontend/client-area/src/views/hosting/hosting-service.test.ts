import { describe, expect, it } from 'vitest'
import { hasAnyHostingPrivilege, hasPrivilege } from '@/entities/hosting-account/hosting-privileges'
import { sidebarItems } from '@/entities/hosting-account/hosting-sidebar-items'
import {
  firstHostingPage,
  hiddenHostingPageRedirect,
  hostingPageEntry,
  hostingPageSegment,
  NO_EMAIL_SERVER_PATH,
  resolveRequestedService,
  selectService,
  sortServices,
  splitServiceName,
} from './hosting-service'
import { makeService } from './hosting.fixtures'
import { hostingRoutes } from './hosting.routes'

describe('hosting-privileges', () => {
  it('reads privileges from the holder, a missing list is empty', () => {
    expect(hasPrivilege({ privileges: ['hosting.manage_ftp'] }, 'hosting.manage_ftp')).toBe(true)
    expect(hasPrivilege({ privileges: ['hosting.manage_ftp'] }, 'hosting.manage_cron')).toBe(false)
    expect(hasPrivilege({}, 'hosting.manage_ftp')).toBe(false)
    expect(hasPrivilege(null, 'hosting.manage_ftp')).toBe(false)
  })

  it('hasAnyHostingPrivilege needs one hosting.* entry', () => {
    expect(hasAnyHostingPrivilege({ privileges: ['general.manage_labels', 'hosting.manage_dns'] })).toBe(true)
    expect(hasAnyHostingPrivilege({ privileges: ['general.manage_labels'] })).toBe(false)
    expect(hasAnyHostingPrivilege({})).toBe(false)
  })
})

describe('sortServices', () => {
  it('maps server accounts and names the service', () => {
    const { services } = sortServices([
      makeService({
        server_accounts: [{
          id: 11,
          domain: 'example.com',
          details: { homedir: '/home/example', mysql_db_prefix: 'example_', ip_address: '192.0.2.1' },
          main_domain_nameservers: ['ns1.example.com'],
        }],
      }),
    ])

    expect(services[0]!.name).toBe('Pro - example.com')
    expect(services[0]!.server_accounts[0]).toMatchObject({
      homedir: '/home/example/',
      mysql_db_prefix: 'example_',
      nameservers: ['ns1.example.com'],
      ip_address: '192.0.2.1',
    })
  })

  it('keeps only active services with accounts and a hosting privilege; the last suspended or cancelled one wins', () => {
    const sorted = sortServices([
      makeService({ id: 1 }),
      makeService({ id: 2, status: 'suspended' }),
      makeService({ id: 3, status: 'cancelled' }),
      makeService({ id: 4, server_accounts: [] }),
      makeService({ id: 5, status: 'pending' }),
      makeService({ id: 6, privileges: ['general.manage_labels'] }),
      makeService({ id: 7 }),
    ])

    expect(sorted.services.map(service => service.id)).toEqual([1, 7])
    expect(sorted.suspended?.id).toBe(3)
    expect(sorted.all).toHaveLength(7)
  })
})

describe('splitServiceName', () => {
  it('splits at the last " - ", so a plan name with " - " keeps the domain on its own line', () => {
    expect(splitServiceName('Pro - example.com')).toEqual(['Pro', 'example.com'])
    expect(splitServiceName('WordPress - Business - example.com')).toEqual(['WordPress - Business', 'example.com'])
    expect(splitServiceName('Pro')).toEqual(['Pro', undefined])
  })
})

describe('selectService', () => {
  const sorted = sortServices([
    makeService({ id: 1 }),
    makeService({ id: 2, status: 'suspended' }),
    makeService({ id: 3 }),
  ])

  it('selects the first service without a requested id', () => {
    expect(selectService(sorted, null)?.id).toBe(1)
    expect(selectService(sorted, '')?.id).toBe(1)
  })

  it('selects the requested one, comparing ids loosely', () => {
    expect(selectService(sorted, 3)?.id).toBe(3)
    expect(selectService(sorted, '3')?.id).toBe(3)
  })

  it('falls back to the first service for an unknown id', () => {
    expect(selectService(sorted, 99)?.id).toBe(1)
  })

  it('searches the unfiltered list (quirk: a suspended id selects the suspended service)', () => {
    expect(selectService(sorted, 2)?.id).toBe(2)
  })

  it('selects nothing when no service is offered', () => {
    expect(selectService(sortServices([makeService({ status: 'suspended' })]), 1)).toBeNull()
  })
})

describe('resolveRequestedService', () => {
  it('prefers params, then session, then the query', () => {
    expect(resolveRequestedService({ fromParams: 5, fromSession: 6, fromQuery: '7' })).toEqual({ id: 5, consumeQuery: false })
    expect(resolveRequestedService({ fromSession: 6, fromQuery: '7' })).toEqual({ id: 6, consumeQuery: false })
    expect(resolveRequestedService({ fromQuery: '7' })).toEqual({ id: '7', consumeQuery: true })
    expect(resolveRequestedService({})).toEqual({ id: null, consumeQuery: false })
  })
})

// The contexts of the frame: the pages the backend offers (`user.hosting.pages`). A panel that is one server (Community, Pro,
// Business) has Usage; a multi-server panel does not.
const SERVER = { pages: ['usage', 'containers', 'dns', 'email-addresses', 'email-forwarders'] }
const MULTI = { pages: ['containers', 'dns', 'email-addresses', 'email-forwarders'] }
const dnsService = () => makeService({ privileges: ['hosting.manage_dns'], dns_server_enabled: true, plan_settings: { dns_management_enabled: true } })
const emailService = () => makeService({ privileges: ['hosting.manage_email'], email_server_enabled: true })

describe('hiddenHostingPageRedirect: the menu decides every My Server page', () => {
  // What a Community service answers: no DNS and no e-mail server, and no privilege for the sections that live in a project.
  const free = makeService({ privileges: [] })

  it('a page the menu does not offer goes to its first page (Usage where the panel has it)', () => {
    for (const page of ['summary', 'domains', 'cron', 'ftp', 'sftp', 'databases', 'file-manager', 'dns']) {
      expect([page, hiddenHostingPageRedirect(`/hosting/${page}`, free, SERVER)]).toEqual([page, '/my-server'])
    }
  })

  it('an e-mail page of a service without an e-mail server goes to the page that says so (MSB test N5)', () => {
    for (const page of ['email-addresses', 'email-forwarders']) {
      expect([page, hiddenHostingPageRedirect(`/hosting/${page}`, free, SERVER)]).toEqual([page, NO_EMAIL_SERVER_PATH])
    }
    expect(hiddenHostingPageRedirect(NO_EMAIL_SERVER_PATH, free, SERVER)).toBeNull()
  })

  it('the no-e-mail-server page sends a service with an e-mail server to its e-mail page, or its first page (PA-1097 F2-2)', () => {
    expect(hiddenHostingPageRedirect(NO_EMAIL_SERVER_PATH, emailService(), SERVER)).toBe('/hosting/email-addresses')
    expect(hiddenHostingPageRedirect(NO_EMAIL_SERVER_PATH, emailService(), MULTI)).toBe('/hosting/email-addresses')
    // An e-mail server without the privilege: the menu has no e-mail page, so its first page.
    expect(hiddenHostingPageRedirect(NO_EMAIL_SERVER_PATH, { ...emailService(), privileges: [] }, SERVER)).toBe('/my-server')
  })

  it('keeps Usage, and the Containers page, which opens by its address', () => {
    for (const path of ['/my-server', '/my-server/', '/hosting/containers', '/hosting/containers/']) {
      expect([path, hiddenHostingPageRedirect(path, free, SERVER)]).toEqual([path, null])
    }
    expect(hiddenHostingPageRedirect('/hosting/containers', free, MULTI)).toBeNull()
  })

  it('keeps the server pages the service offers, with or without a trailing slash', () => {
    expect(hiddenHostingPageRedirect('/hosting/email-addresses/', emailService(), SERVER)).toBeNull()
    expect(hiddenHostingPageRedirect('/hosting/email-forwarders', emailService(), SERVER)).toBeNull()
    expect(hiddenHostingPageRedirect('/hosting/dns', dnsService(), SERVER)).toBeNull()
    // The plan has no DNS management: the menu drops the page, so the redirect does too.
    expect(hiddenHostingPageRedirect('/hosting/dns', makeService({ privileges: ['hosting.manage_dns'], dns_server_enabled: true }), SERVER)).toBe('/my-server')
  })

  it('each server page follows the service: the server, the privilege and (DNS) the plan', () => {
    expect(hiddenHostingPageRedirect('/hosting/dns', { ...dnsService(), dns_server_enabled: false }, SERVER)).toBe('/my-server')
    expect(hiddenHostingPageRedirect('/hosting/dns', { ...dnsService(), plan_settings: { dns_management_enabled: false } }, SERVER)).toBe('/my-server')
    expect(hiddenHostingPageRedirect('/hosting/dns', { ...dnsService(), privileges: [] }, SERVER)).toBe('/my-server')
    expect(hiddenHostingPageRedirect('/hosting/email-addresses', { ...emailService(), email_server_enabled: false }, SERVER)).toBe(NO_EMAIL_SERVER_PATH)
    expect(hiddenHostingPageRedirect('/hosting/email-forwarders', { ...emailService(), privileges: [] }, SERVER)).toBe('/my-server')
  })

  it('a panel without Usage (Multi) lands on the first page the service has, or leaves the frame', () => {
    const both = makeService({
      privileges: ['hosting.manage_dns', 'hosting.manage_email'],
      dns_server_enabled: true,
      email_server_enabled: true,
      plan_settings: { dns_management_enabled: true },
    })
    expect(hiddenHostingPageRedirect('/hosting/dns', both, MULTI)).toBeNull()
    expect(hiddenHostingPageRedirect('/my-server', both, MULTI)).toBe('/hosting/dns')
    expect(hiddenHostingPageRedirect('/hosting/ftp', both, MULTI)).toBe('/hosting/dns')
    // The new service has e-mail only: the DNS page goes to its first page.
    expect(hiddenHostingPageRedirect('/hosting/dns', emailService(), MULTI)).toBe('/hosting/email-addresses')
    // Nothing for this service: out of the frame.
    expect(hiddenHostingPageRedirect('/hosting/dns', free, MULTI)).toBe('/')
    expect(hiddenHostingPageRedirect('/my-server', free, { pages: [] })).toBe('/')
  })

  it('does not touch a path that is no page of the frame', () => {
    expect(hiddenHostingPageRedirect('/hosting/', free, SERVER)).toBeNull()
    expect(hiddenHostingPageRedirect('/hosting/ftp/extra', free, SERVER)).toBeNull()
    expect(hiddenHostingPageRedirect('/projects/1/general', free, SERVER)).toBeNull()
  })
})

describe('the My Server frame gates every page it registers', () => {
  it('redirects every page the menu does not offer, and only those', () => {
    const free = makeService({ privileges: [] })
    const owned = new Set(['containers'])
    const offered = new Set(sidebarItems(free, { ...SERVER, emailRecordsDot: false }).map(item => item.to))
    const wrong: string[] = []
    const children = hostingRoutes.find(route => route.name === 'hosting')!.children!
    for (const child of children) {
      const path = String(child.path)
      const segment = path.slice(path.lastIndexOf('/') + 1)
      // `/hosting/` is the gate to the first page, no page of its own.
      let expected: string | null = path === '/hosting/' || owned.has(segment) || offered.has(path) || path === NO_EMAIL_SERVER_PATH ? null : '/my-server'
      if (expected !== null && segment.startsWith('email-')) {
        expected = NO_EMAIL_SERVER_PATH
      }
      const target = hiddenHostingPageRedirect(path, free, SERVER)
      if (target !== expected) {
        wrong.push(`${segment}: ${String(target)}`)
      }
    }
    expect(wrong).toEqual([])
  })

  it('registers the pages of the one frame only: no Summary and none of a project\'s hosting sections', () => {
    const children = hostingRoutes.find(route => route.name === 'hosting')!.children!
    expect(children.map(child => String(child.path)).toSorted()).toEqual([
      '/hosting/',
      '/hosting/containers',
      '/hosting/dns',
      '/hosting/email-addresses',
      '/hosting/email-forwarders',
      '/hosting/no-email-server',
      '/my-server',
    ])
  })
})

// Every hosting page opens only when the backend offers it (`user.hosting.pages`, without Usage on a paid panel); `/hosting/` leads to
// the first page the menu lists.
describe('hosting page entry', () => {
  const COMMUNITY = ['usage', 'containers']
  const PRO_WITH_SERVERS = ['usage', 'containers', 'dns', 'email-addresses', 'email-forwarders']
  const MULTI_WITH_SERVERS = ['containers', 'dns', 'email-addresses', 'email-forwarders']

  it('opens an offered page and sends any other one to the first offered page', () => {
    expect(hostingPageEntry(PRO_WITH_SERVERS, 'dns')).toBe(true)
    expect(hostingPageEntry(PRO_WITH_SERVERS, 'email-addresses')).toBe(true)
    expect(hostingPageEntry(COMMUNITY, 'containers')).toBe(true)
    expect(hostingPageEntry(COMMUNITY, 'dns')).toBe('/my-server')
    expect(hostingPageEntry(COMMUNITY, 'ftp')).toBe('/my-server')
    expect(hostingPageEntry(COMMUNITY, 'summary')).toBe('/my-server')
  })

  it('a panel without Usage: Usage goes on to the first page the menu lists, before the Containers page', () => {
    expect(hostingPageEntry(MULTI_WITH_SERVERS, 'usage')).toBe('/hosting/dns')
    expect(hostingPageEntry(MULTI_WITH_SERVERS, 'containers')).toBe(true)
    expect(firstHostingPage(MULTI_WITH_SERVERS)).toBe('/hosting/dns')
    // Only the page without a menu item is offered: it is the one to open.
    expect(firstHostingPage(['containers'])).toBe('/hosting/containers')
    expect(hostingPageEntry(['containers'], 'usage')).toBe('/hosting/containers')
  })

  it('sends an e-mail page without an e-mail server to the page that says so (MSB test N5)', () => {
    expect(hostingPageEntry(COMMUNITY, 'email-addresses')).toBe(NO_EMAIL_SERVER_PATH)
    expect(hostingPageEntry(['containers'], 'email-forwarders')).toBe(NO_EMAIL_SERVER_PATH)
    expect(hostingPageEntry(['containers'], 'dns')).toBe('/hosting/containers')
  })

  it('Usage is /my-server, every other page /hosting/<segment>', () => {
    expect(firstHostingPage(COMMUNITY)).toBe('/my-server')
    expect(hostingPageSegment('/my-server')).toBe('usage')
    expect(hostingPageSegment('/my-server/')).toBe('usage')
    expect(hostingPageSegment('/hosting/dns')).toBe('dns')
    expect(hostingPageSegment('/my-server/x')).toBeNull()
  })

  it('sends the user home without any hosting page', () => {
    expect(hostingPageEntry([], 'usage')).toBe('/')
    expect(firstHostingPage([])).toBe('/')
  })
})
