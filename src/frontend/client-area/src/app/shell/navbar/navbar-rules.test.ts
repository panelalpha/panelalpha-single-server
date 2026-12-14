import type { HomeResponse } from '@/shared/session/session.api'
import { describe, expect, it } from 'vitest'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import defaultLogoLightUrl from '@/shared/ui/assets/brand/panelalpha-logo-black.svg'
import defaultLogoDarkUrl from '@/shared/ui/assets/brand/panelalpha-logo-white.svg'
import {
  activeTabKey,
  hasResellerAreaAccess,
  isInstanceDetails,
  navbarHeight,
  navTabs,
  resolveNavbarLogo,
  showAddNewButton,
  showFloatingButton,
  tabsPlacement,
} from './navbar-rules'

function home (user: Record<string, unknown> = {}, app: Record<string, unknown> = {}): HomeResponse {
  return { app, user: { email: 'a@b.c', ...user } } as HomeResponse
}

const keys = (h: HomeResponse | null) => navTabs(h).map(tab => tab.key)

// What the backend sends on each kind of panel (`capabilities.fixtures`): a paid client has MCP on and REST off.
const COMMUNITY = editionApp('single-server-community')
const DEMO = { ...editionApp('single-server-community', { upgrade: false }), demo_mode: true }
const PRO = editionApp('single-server-pro')
const BUSINESS = editionApp('single-server-business')
const MULTI = editionApp('multi-server-business')
const PANELS = { COMMUNITY, DEMO, PRO, BUSINESS, MULTI }
const PROJECTS_TAB = { key: 'my-instances', labelKey: 'heading.navbar.tab.myProjects', route: '/projects/', exact: true }
const CONNECT_AI_TAB = { key: 'connect-ai', labelKey: 'heading.navbar.tab.connectAi', route: '/connect-ai' }

describe('navTabs', () => {
  it.each(Object.entries(PANELS))('starts with My Projects on /projects in %s', (_name, app) => {
    expect(navTabs(home({}, app))[0]).toEqual(PROJECTS_TAB)
  })

  it('shows only My Projects for a plain user without capabilities, also before /home', () => {
    expect(navTabs(home())).toEqual([PROJECTS_TAB])
    expect(navTabs(null)).toEqual([PROJECTS_TAB])
  })

  // One navigation in every edition: the old multi-server "My Hosting" tab does not exist; My Server is a user menu item.
  it.each(Object.entries(PANELS))('has no hosting tab in %s, whatever hosting the user has', (_name, app) => {
    const user = { has_hosting_access: true, hosting: { pages: ['usage', 'containers', 'dns', 'summary', 'domains'], service_switcher: true } }
    expect(navTabs(home(user, app)).some(tab => tab.route.startsWith('/hosting') || tab.labelKey.includes('myHosting'))).toBe(false)
  })

  it('adds the reseller area where the panel has one and reseller_settings is present and not null (an empty object counts)', () => {
    expect(keys(home({ reseller_settings: {} }, { capabilities: { reseller_area: true } }))).toEqual(['my-instances', 'reseller-area'])
    expect(keys(home({ reseller_settings: null }, { capabilities: { reseller_area: true } }))).toEqual(['my-instances'])
    expect(hasResellerAreaAccess(home({ reseller_settings: undefined }, MULTI))).toBe(true)
    expect(hasResellerAreaAccess({ app: MULTI } as HomeResponse)).toBe(false)
    // Without the capability the user's data alone opens nothing (the Community panel, no /home yet).
    expect(hasResellerAreaAccess(home({ reseller_settings: {} }, COMMUNITY))).toBe(false)
    expect(hasResellerAreaAccess(home({ reseller_settings: {} }))).toBe(false)
  })

  it.each(Object.entries(PANELS))('adds Connect AI in %s where the backend offers it, with its gradient', (_name, app) => {
    expect(navTabs(home({}, app))).toEqual([PROJECTS_TAB, CONNECT_AI_TAB])
  })

  it('has no Connect AI where the backend does not offer it (a user without MCP access, a guest, before /home)', () => {
    for (const edition of ['single-server-pro', 'multi-server-business', 'single-server-community']) {
      expect(keys(home({}, editionApp(edition, { connect_ai: false })))).not.toContain('connect-ai')
    }
    expect(keys(home())).not.toContain('connect-ai')
  })

  it('reads the capability, not the edition name or user.api_access', () => {
    expect(keys(home({ api_access: { rest: true, mcp: true } }, { edition: 'single-server-pro' }))).toEqual(['my-instances'])
    expect(keys(home({ api_access: null }, { edition: 'something-new', capabilities: MULTI.capabilities }))).toEqual(['my-instances', 'connect-ai'])
  })

  // The user's keys are a tab of My Account in every edition, so no panel has an API item in the top menu.
  it.each(Object.entries(PANELS))('has no API tab in %s, wherever the user has API keys', (_name, app) => {
    const everything = { has_hosting_access: true, reseller_settings: {}, api_access: { rest: true, mcp: true } }
    const routes = navTabs(home(everything, { ...app, capabilities: { ...app.capabilities, api_reference: true }, ai_console: true })).map(tab => tab.route)
    expect(routes).not.toContain('/developer')
    expect(routes.filter(route => route.startsWith('/my-account'))).toEqual([])
  })

  it('orders every tab the same on every panel: reseller, Connect AI, then AI Console', () => {
    const everything = { has_hosting_access: true, reseller_settings: {}, api_access: { rest: true, mcp: true } }
    expect(keys(home(everything, { ...MULTI, ai_console: true }))).toEqual(['my-instances', 'reseller-area', 'connect-ai', 'ai-console'])
    expect(keys(home(everything, PRO))).toEqual(['my-instances', 'reseller-area', 'connect-ai'])
    expect(keys(home(everything, BUSINESS))).toEqual(['my-instances', 'reseller-area', 'connect-ai'])
    expect(keys(home(everything, COMMUNITY))).toEqual(['my-instances', 'connect-ai'])
    expect(keys(home(everything, DEMO))).toEqual(['my-instances', 'connect-ai'])
  })

  it('adds the AI Console tab right after Connect AI when home.app.ai_console is on', () => {
    const tabs = navTabs(home({}, { ...COMMUNITY, ai_console: true }))
    expect(tabs.map(tab => tab.key)).toEqual(['my-instances', 'connect-ai', 'ai-console'])
    expect(tabs.at(-1)).toEqual({ key: 'ai-console', labelKey: 'heading.navbar.tab.aiConsole', route: '/ai-console' })
    expect(keys(home({}, { ai_console: true }))).toEqual(['my-instances', 'ai-console'])
    expect(keys(home({}, { ai_console: false }))).toEqual(['my-instances'])
    // The console follows its own flag, with or without Connect AI.
    expect(keys(home({}, { ...editionApp('multi-server-business', { connect_ai: false }), ai_console: true }))).toEqual(['my-instances', 'ai-console'])
    expect(keys(home({}, { ...PRO, ai_console: true }))).toEqual(['my-instances', 'connect-ai', 'ai-console'])
  })

  it('marks the AI Console tab on a conversation page', () => {
    const tabs = navTabs(home({}, { ai_console: true }))
    expect(activeTabKey('/ai-console', tabs)).toBe('ai-console')
    expect(activeTabKey('/ai-console/3f1c', tabs)).toBe('ai-console')
  })

  it('has no tabs rules without a home (defensive)', () => {
    expect(keys(null)).toEqual(['my-instances'])
  })
})

describe('activeTabKey', () => {
  const tabs = navTabs(home({ reseller_settings: {} }, PRO))

  it('marks the exact My Projects tab only on its own path', () => {
    expect(activeTabKey('/projects', tabs)).toBe('my-instances')
    expect(activeTabKey('/projects/', tabs)).toBe('my-instances')
    expect(activeTabKey('/projects/12', tabs)).toBeNull()
  })

  it('marks the Reseller area on its subpages', () => {
    expect(activeTabKey('/reseller-area/clients', tabs)).toBe('reseller-area')
  })

  it('marks a tab that is not exact on its subpages only', () => {
    expect(activeTabKey('/connect-ai', tabs)).toBe('connect-ai')
    expect(activeTabKey('/connect-ai/authorize', tabs)).toBe('connect-ai')
    expect(activeTabKey('/connect-aix', tabs)).toBeNull()
    // The My Server frame has no tab.
    expect(activeTabKey('/my-server', tabs)).toBeNull()
  })

  it('does not match a path that only starts with the tab path', () => {
    expect(activeTabKey('/projectsx', tabs)).toBeNull()
    expect(activeTabKey('/account', tabs)).toBeNull()
  })
})

describe('isInstanceDetails', () => {
  // The same rule in every edition (old single-server `NavbarTopNavigation.vue:87-95`).
  it('is true below a project page, an old /instances link included, and false on the lists', () => {
    expect(isInstanceDetails('/projects/3', 'project')).toBe(true)
    expect(isInstanceDetails('/projects/12/backups', 'project-backups')).toBe(true)
    expect(isInstanceDetails('/instances/12/backups', 'instance-backups')).toBe(true)
    expect(isInstanceDetails('/projects', 'projects')).toBe(false)
    expect(isInstanceDetails('/instances', 'instances')).toBe(false)
    expect(isInstanceDetails('/hosting', 'hosting')).toBe(false)
  })
})

describe('navbarHeight', () => {
  it('is 100 at smAndDown, 64 on the rest of mobile and 88 on desktop', () => {
    expect(navbarHeight({ smAndDown: true, mobile: true })).toBe(100)
    expect(navbarHeight({ smAndDown: false, mobile: true })).toBe(64)
    expect(navbarHeight({ smAndDown: false, mobile: false })).toBe(88)
  })
})

describe('Add new, FAB and tab placement', () => {
  it('shows Add new on desktop and the FAB on mobile (only with the navbar)', () => {
    expect(showAddNewButton(false)).toBe(true)
    expect(showAddNewButton(true)).toBe(false)
    expect(showFloatingButton(true, true)).toBe(true)
    expect(showFloatingButton(true, false)).toBe(false)
    expect(showFloatingButton(false, true)).toBe(false)
    // A route that hides it (My Account).
    expect(showFloatingButton(true, true, true)).toBe(false)
  })

  it('moves the tabs to a second row at smAndDown', () => {
    expect(tabsPlacement(true)).toBe('second-row')
    expect(tabsPlacement(false)).toBe('inline')
  })
})

describe('resolveNavbarLogo', () => {
  const custom = { logo: 'data:image/png;base64,AAA', darkLogo: 'data:image/png;base64,BBB' }

  it('uses the bundled default when no custom logo is set', () => {
    expect(resolveNavbarLogo({}, false)).toBe(defaultLogoLightUrl)
    expect(resolveNavbarLogo({ logo: false }, false)).toBe(defaultLogoLightUrl)
    expect(resolveNavbarLogo({}, true)).toBe(defaultLogoDarkUrl)
  })

  it('picks darkLogo in dark and logo in light; dark without darkLogo falls back to the default', () => {
    expect(resolveNavbarLogo(custom, false)).toBe(custom.logo)
    expect(resolveNavbarLogo(custom, true)).toBe(custom.darkLogo)
    expect(resolveNavbarLogo({ logo: custom.logo }, true)).toBe(defaultLogoDarkUrl)
  })

  it('renders raw SVG markup as a data URL for the img (D4)', () => {
    expect(resolveNavbarLogo({ logo: '<svg></svg>' }, false)).toBe(`data:image/svg+xml;charset=utf-8,${encodeURIComponent('<svg></svg>')}`)
  })
})
