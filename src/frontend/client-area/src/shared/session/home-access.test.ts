import type { HomeCapabilities } from '@/shared/session/capabilities'
import type { HomeResponse } from '@/shared/session/session.api'
import { describe, expect, it } from 'vitest'
import { COMMUNITY_CAPABILITIES, DEMO_CAPABILITIES, MULTI_SERVER_CAPABILITIES, SINGLE_SERVER_CAPABILITIES } from '@/shared/session/capabilities.fixtures'
import {
  accountApi,
  adminAreaOffered,
  goLockedBehindHub,
  goSourceOffered,
  hasHostingAccess,
  hasUserApiAccess,
  hasUserRestApiAccess,
  hostingPageOffered,
  hostingPages,
  hostingServiceSwitcher,
  hubNotConnected,
  myServerMenuPages,
  planUsageOnServices,
  projectHostingSections,
  servicesPageVisible,
  settingsPageOffered,
  settingsTabOffered,
  showUpgrade,
} from './home-access'

function home (capabilities: Partial<HomeCapabilities> | null, user: Record<string, unknown> = {}, app: Record<string, unknown> = {}): HomeResponse {
  return { app: { ...app, ...(capabilities === null ? {} : { capabilities }) }, user: { email: 'a@b.c', ...user } } as HomeResponse
}

// The matrix: what the backend sends on each kind of panel.
const PANELS: Array<[string, HomeCapabilities]> = [
  ['Community', COMMUNITY_CAPABILITIES],
  ['demo', DEMO_CAPABILITIES],
  ['Pro / Single Server Business', SINGLE_SERVER_CAPABILITIES],
  ['Multi', MULTI_SERVER_CAPABILITIES],
]

describe('the shell answers follow the capabilities alone', () => {
  it.each(PANELS)('%s', (_name, sent) => {
    const source = home(sent)
    expect(adminAreaOffered(source)).toBe(sent.admin_area)
    expect(servicesPageVisible(source)).toBe(sent.services_page)
    expect(showUpgrade(source)).toBe(sent.upgrade)
    expect(accountApi(source)).toBe(sent.account_api)
    expect(hasUserApiAccess(source)).toBe(sent.account_api !== false)
    expect(hasUserRestApiAccess(source)).toBe(sent.account_api !== false && sent.api_reference)
    expect(settingsPageOffered(source)).toBe(sent.settings.length > 0)
    expect(projectHostingSections(source)).toEqual(sent.hosting_sections)
  })

  it('offers nothing while /home is unknown or sends no capabilities', () => {
    for (const source of [null, undefined, home(null), home(null, {}, { edition: 'single-server-community' })]) {
      expect(adminAreaOffered(source)).toBe(false)
      expect(servicesPageVisible(source)).toBe(false)
      expect(showUpgrade(source)).toBe(false)
      expect(hasUserApiAccess(source)).toBe(false)
      expect(accountApi(source)).toBe(false)
      expect(settingsPageOffered(source)).toBe(false)
      expect(projectHostingSections(source)).toEqual([])
      expect(goSourceOffered(source)).toBe(false)
    }
  })

  it('does not read the old edition keys: is_ss_default, billing_enabled and api_access decide nothing here', () => {
    const source = home({ ...COMMUNITY_CAPABILITIES, account_api: false }, { is_ss_default: true, api_access: { rest: true, mcp: true } }, { billing_enabled: true, edition: 'single-server-pro' })
    expect(adminAreaOffered(source)).toBe(false)
    expect(servicesPageVisible(source)).toBe(false)
    expect(hasUserApiAccess(source)).toBe(false)
  })

  it('the admin area is the capability, whoever the user is', () => {
    expect(adminAreaOffered(home({ ...SINGLE_SERVER_CAPABILITIES, admin_area: true }))).toBe(true)
    expect(adminAreaOffered(home({ ...MULTI_SERVER_CAPABILITIES, admin_area: true }))).toBe(true)
  })

  it('the REST reference needs the API tab too', () => {
    expect(hasUserRestApiAccess(home({ account_api: 'user', api_reference: true }))).toBe(true)
    expect(hasUserRestApiAccess(home({ account_api: 'owner', api_reference: true }))).toBe(true)
    expect(hasUserRestApiAccess(home({ account_api: false, api_reference: true }))).toBe(false)
    expect(hasUserRestApiAccess(home({ account_api: 'user', api_reference: false }))).toBe(false)
  })

  it('reads only the two kinds of API tab, anything else as none', () => {
    expect(accountApi(home({ account_api: 'owner' }))).toBe('owner')
    expect(accountApi(home({ account_api: 'user' }))).toBe('user')
    expect(accountApi(home({ account_api: true } as never))).toBe(false)
    expect(accountApi(home({ api_page: true } as never))).toBe(false)
  })
})

describe('settingsTabOffered', () => {
  it('names the tabs the server lists', () => {
    expect(settingsTabOffered(home(COMMUNITY_CAPABILITIES), 'backups')).toBe(true)
    expect(settingsTabOffered(home(COMMUNITY_CAPABILITIES), 'api')).toBe(false)
    expect(settingsTabOffered(home({ settings: ['general'] }), 'backups')).toBe(false)
    expect(settingsTabOffered(home(MULTI_SERVER_CAPABILITIES), 'general')).toBe(false)
  })
})

// `user.hosting` names the My Server pages the backend offers and the service switcher.
const SERVER_PAGES = ['usage', 'containers']
const MULTI_PAGES = ['containers', 'dns', 'email-addresses', 'email-forwarders']

describe('hostingPages / hostingPageOffered / hostingServiceSwitcher / hasHostingAccess', () => {
  it('reads user.hosting', () => {
    const user = { has_hosting_access: true, hosting: { pages: MULTI_PAGES, service_switcher: true } }
    expect(hostingPages(home(MULTI_SERVER_CAPABILITIES, user))).toEqual(MULTI_PAGES)
    expect(hostingPageOffered(home(MULTI_SERVER_CAPABILITIES, user), 'dns')).toBe(true)
    expect(hostingPageOffered(home(MULTI_SERVER_CAPABILITIES, user), 'usage')).toBe(false)
    expect(hostingServiceSwitcher(home(MULTI_SERVER_CAPABILITIES, user))).toBe(true)
    expect(hasHostingAccess(home(MULTI_SERVER_CAPABILITIES, user))).toBe(true)
    expect(hostingServiceSwitcher(home(MULTI_SERVER_CAPABILITIES, { hosting: { pages: MULTI_PAGES, service_switcher: false } }))).toBe(false)
  })

  it('offers nothing without user.hosting (a guest, no /home yet, an older backend) or for a malformed value', () => {
    for (const source of [null, undefined, home(COMMUNITY_CAPABILITIES), { app: {} } as HomeResponse, home(COMMUNITY_CAPABILITIES, { hosting: { pages: 'usage' } }), home(COMMUNITY_CAPABILITIES, { hosting: null })]) {
      expect(hostingPages(source)).toEqual([])
      expect(hostingServiceSwitcher(source)).toBe(false)
    }
    expect(hostingPages(home(COMMUNITY_CAPABILITIES, { hosting: { pages: ['usage', 3, null] } }))).toEqual(['usage'])
  })
})

describe('planUsageOnServices: no server Usage for a paid panel\'s client', () => {
  it('puts the plan usage on My Plans where plans have limits, and keeps the Community panel\'s server Usage', () => {
    expect(planUsageOnServices(home(COMMUNITY_CAPABILITIES))).toBe(false)
    expect(planUsageOnServices(home(DEMO_CAPABILITIES))).toBe(false)
    expect(planUsageOnServices(home(SINGLE_SERVER_CAPABILITIES))).toBe(true)
    expect(planUsageOnServices(home(MULTI_SERVER_CAPABILITIES))).toBe(true)
    expect(planUsageOnServices(null)).toBe(false)
  })

  it('leaves Usage out of the offered pages of a paid panel, whatever the backend lists', () => {
    const user = { has_hosting_access: true, hosting: { pages: ['usage', 'containers', 'dns'] } }
    expect(hostingPages(home(COMMUNITY_CAPABILITIES, user))).toEqual(['usage', 'containers', 'dns'])
    expect(hostingPageOffered(home(COMMUNITY_CAPABILITIES, user), 'usage')).toBe(true)
    expect(hostingPages(home(SINGLE_SERVER_CAPABILITIES, user))).toEqual(['containers', 'dns'])
    expect(hostingPageOffered(home(SINGLE_SERVER_CAPABILITIES, user), 'usage')).toBe(false)
    expect(myServerMenuPages(home(SINGLE_SERVER_CAPABILITIES, user))).toEqual(['dns'])
    expect(myServerMenuPages(home(SINGLE_SERVER_CAPABILITIES, { hosting: { pages: SERVER_PAGES } }))).toEqual([])
  })
})

describe('myServerMenuPages', () => {
  it('lists the offered pages but the all-projects Containers page, which has no menu item', () => {
    expect(myServerMenuPages(home(COMMUNITY_CAPABILITIES, { hosting: { pages: SERVER_PAGES } }))).toEqual(['usage'])
    expect(myServerMenuPages(home(MULTI_SERVER_CAPABILITIES, { hosting: { pages: MULTI_PAGES } }))).toEqual(['dns', 'email-addresses', 'email-forwarders'])
    expect(myServerMenuPages(home(MULTI_SERVER_CAPABILITIES, { hosting: { pages: ['containers'] } }))).toEqual([])
    expect(myServerMenuPages(null)).toEqual([])
  })
})

describe('goSourceOffered / goLockedBehindHub / hubNotConnected', () => {
  it('a panel that pairs with the Hub in its Client Area always offers GO!, locked until it is paired', () => {
    expect(goSourceOffered(home(COMMUNITY_CAPABILITIES, {}, { go_catalog: false, hub_paired: false }))).toBe(true)
    expect(goLockedBehindHub(home(COMMUNITY_CAPABILITIES, {}, { go_catalog: false, hub_paired: false }))).toBe(true)
    expect(hubNotConnected(home(COMMUNITY_CAPABILITIES, {}, { hub_paired: false }))).toBe(true)
    expect(goLockedBehindHub(home(COMMUNITY_CAPABILITIES, {}, { go_catalog: true, hub_paired: true }))).toBe(false)
    // An absent `hub_paired` says nothing.
    expect(hubNotConnected(home(COMMUNITY_CAPABILITIES))).toBe(false)
  })

  it('a panel without the pairing follows app.go_catalog and never asks to connect', () => {
    for (const sent of [SINGLE_SERVER_CAPABILITIES, MULTI_SERVER_CAPABILITIES]) {
      expect(goSourceOffered(home(sent, {}, { go_catalog: true, hub_paired: false }))).toBe(true)
      expect(goSourceOffered(home(sent, {}, { go_catalog: false }))).toBe(false)
      expect(goSourceOffered(home(sent))).toBe(false)
      expect(goLockedBehindHub(home(sent, {}, { go_catalog: true, hub_paired: false }))).toBe(false)
      expect(hubNotConnected(home(sent, {}, { hub_paired: false }))).toBe(false)
    }
  })
})
