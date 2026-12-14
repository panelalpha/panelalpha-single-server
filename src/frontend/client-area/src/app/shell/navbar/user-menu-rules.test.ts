import type { HomeCapabilities } from '@/shared/session/capabilities'
import type { HomeResponse } from '@/shared/session/session.api'
import { describe, expect, it } from 'vitest'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import {
  allowToChangeMode,
  DISCORD_URL,
  hasTrialOrSuspendedService,
  helpMenuItem,
  showMyServerItem,
  showSettingsItem,
  showTasksItem,
  tasksDot,
  userBadge,
  userBadgeWarning,
  userMenuItems,
} from './user-menu-rules'

function home (over: Record<string, unknown> = {}, user: Record<string, unknown> = {}): HomeResponse {
  return { app: { name: 'x', ...over }, user: { email: 'a@b.c', ...user } } as unknown as HomeResponse
}

// What the backend sends on each kind of panel (`capabilities.fixtures`).
const COMMUNITY = editionApp('single-server-community')
const DEMO = { ...editionApp('single-server-community', { upgrade: false }), demo_mode: true }
const PRO = editionApp('single-server-pro')
const BUSINESS = editionApp('single-server-business')
const MULTI = editionApp('multi-server-business')
const paid = (edition: string, overrides: Partial<HomeCapabilities> = {}) => editionApp(edition, overrides)

describe('user-menu-rules', () => {
  it('hasTrialOrSuspendedService: suspended or active trial', () => {
    expect(hasTrialOrSuspendedService(undefined)).toBe(false)
    expect(hasTrialOrSuspendedService([{ status: 'active', is_trial: false }] as never)).toBe(false)
    expect(hasTrialOrSuspendedService([{ status: 'active', is_trial: true }] as never)).toBe(true)
    expect(hasTrialOrSuspendedService([{ status: 'suspended' }] as never)).toBe(true)
    expect(hasTrialOrSuspendedService([{ status: 'terminated', is_trial: true }] as never)).toBe(false)
  })

  it('badge: warning only with billing_enabled and a trial or suspended service', () => {
    const services = [{ status: 'active', is_trial: true }]
    expect(userBadge(home({ billing_enabled: true }, { services }))).toBe('warning')
    expect(userBadge(home({ billing_enabled: false }, { services }))).toBe('')
    expect(userBadge(home({ billing_enabled: true }, { services: [] }))).toBe('')
    expect(userBadge(null)).toBe('')
  })

  it('badge: hub_paired false gives no badge, only a trial or suspended service does (the same as the My Plans dot)', () => {
    const hubOnly = home({ ...COMMUNITY, hub_paired: false })
    expect(userBadge(hubOnly)).toBe('')
    expect(userBadgeWarning(hubOnly)).toBe(false)
    const services = [{ status: 'suspended' }]
    const billing = home({ ...COMMUNITY, hub_paired: true, billing_enabled: true }, { services })
    expect(userBadge(billing)).toBe('warning')
    expect(userBadgeWarning(billing)).toBe(true)
    expect(userBadge(home({ ...COMMUNITY, hub_paired: true }))).toBe('')
  })

  it('allowToChangeMode: the capability the backend sends, in every edition', () => {
    for (const app of [COMMUNITY, DEMO, PRO, BUSINESS, MULTI]) {
      expect(allowToChangeMode(home(app))).toBe(true)
    }
    // The saved theme forbids the switch: the backend turns the capability off.
    for (const edition of ['single-server-business', 'multi-server-business']) {
      expect(allowToChangeMode(home(paid(edition, { dark_mode_switch: false })))).toBe(false)
    }
    // Neither the theme's own flag nor an impersonating admin is read here.
    expect(allowToChangeMode({ ...home(MULTI), admin: { app_url: 'x' } } as HomeResponse)).toBe(true)
    expect(allowToChangeMode(home({ theme: { style: { allowToChangeMode: true } } }))).toBe(false)
    expect(allowToChangeMode(home())).toBe(false)
    expect(allowToChangeMode(null)).toBe(false)
  })

  it('menu items keep the order', () => {
    expect(userMenuItems(home())).toEqual(['account', 'logout'])
    expect(userMenuItems(home({ billing_enabled: true, support_link: 'https://s', capabilities: { dark_mode_switch: true, services_page: true } })))
      .toEqual(['dark-mode', 'account', 'plans', 'billing', 'support', 'logout'])
  })

  it('the matrix: one menu, more or less of it on each panel', () => {
    expect(userMenuItems(home(COMMUNITY))).toEqual(['dark-mode', 'account', 'tasks', 'settings', 'support', 'logout'])
    expect(userMenuItems(home(DEMO))).toEqual(['dark-mode', 'account', 'tasks', 'settings', 'support', 'logout'])
    // A paid panel's client: no help item without a support link, Support with one.
    for (const edition of ['single-server-pro', 'single-server-business', 'multi-server-business']) {
      expect(userMenuItems(home(paid(edition)))).toEqual(['dark-mode', 'account', 'tasks', 'plans', 'logout'])
      expect(userMenuItems(home({ ...paid(edition, { help: 'support' }), support_link: 'https://s' })))
        .toEqual(['dark-mode', 'account', 'tasks', 'plans', 'support', 'logout'])
    }
  })

  it('plans on the services page capability, billing on billing_enabled only (ID-56)', () => {
    expect(userMenuItems(home({ ...PRO, billing_enabled: false }))).toEqual(['dark-mode', 'account', 'tasks', 'plans', 'logout'])
    expect(userMenuItems(home({ ...MULTI, billing_enabled: true }))).toEqual(['dark-mode', 'account', 'tasks', 'plans', 'billing', 'logout'])
    expect(userMenuItems(home({ ...COMMUNITY, billing_enabled: false }))).not.toContain('plans')
    expect(userBadgeWarning(home({ ...PRO, billing_enabled: false }, { services: [{ status: 'suspended' }] }))).toBe(false)
  })

  // My Server wherever the backend offers a page its menu lists (`user.hosting.pages`).
  const usage = { has_hosting_access: true, hosting: { pages: ['usage', 'containers'], service_switcher: false } }

  it('my-server item: with hosting access and Usage, second after account', () => {
    expect(showMyServerItem(home(COMMUNITY, usage))).toBe(true)
    expect(showMyServerItem(home(COMMUNITY, { ...usage, has_hosting_access: false }))).toBe(false)
    expect(showMyServerItem(null)).toBe(false)
    expect(userMenuItems(home(COMMUNITY, usage)))
      .toEqual(['dark-mode', 'account', 'my-server', 'tasks', 'settings', 'support', 'logout'])
    expect(userMenuItems(home(COMMUNITY, { ...usage, has_hosting_access: false }))).not.toContain('my-server')
  })

  it('my-server item: the same rule in Pro, Business and Multi, by the offered pages a client may open (no server Usage)', () => {
    const withDns = { has_hosting_access: true, hosting: { pages: ['usage', 'containers', 'dns'], service_switcher: false } }
    for (const app of [PRO, BUSINESS]) {
      // Usage is the only page the backend lists, and a paid panel shows a client none: no item rather than an empty frame.
      expect(showMyServerItem(home(app, usage))).toBe(false)
      expect(userMenuItems(home(app, usage))).toEqual(['dark-mode', 'account', 'tasks', 'plans', 'logout'])
      expect(showMyServerItem(home(app, withDns))).toBe(true)
      expect(userMenuItems(home(app, withDns))).toEqual(['dark-mode', 'account', 'my-server', 'tasks', 'plans', 'logout'])
      expect(showMyServerItem(home(app, { has_hosting_access: true }))).toBe(false)
      expect(showMyServerItem(home(app, { ...usage, hosting: { pages: [], service_switcher: false } }))).toBe(false)
    }
    // Multi: no Usage. The all-projects Containers page has no menu item, so it alone gives no My Server; DNS or e-mail does.
    const multi = (pages: string[]) => ({ has_hosting_access: true, hosting: { pages, service_switcher: true } })
    expect(showMyServerItem(home(MULTI, multi(['containers'])))).toBe(false)
    expect(showMyServerItem(home(MULTI, multi(['containers', 'dns'])))).toBe(true)
    expect(showMyServerItem(home(MULTI, multi(['containers', 'email-addresses', 'email-forwarders'])))).toBe(true)
    // The edition name decides nothing.
    expect(showMyServerItem(home({ edition: 'multi-server-business' }, usage))).toBe(true)
  })

  it('tasks item: where the backend offers the Tasks page, after account and before plans', () => {
    expect(showTasksItem(home(COMMUNITY))).toBe(true)
    expect(showTasksItem(home(DEMO))).toBe(true)
    // A paid client's own and shared projects' tasks.
    expect(showTasksItem(home(PRO))).toBe(true)
    expect(showTasksItem(home(MULTI))).toBe(true)
    expect(showTasksItem(home(editionApp('multi-server-business', { tasks_page: false })))).toBe(false)
    expect(showTasksItem(home())).toBe(false)
    expect(showTasksItem(null)).toBe(false)
    expect(userMenuItems(home({ ...editionApp('single-server-community', { services_page: true }), billing_enabled: true })))
      .toEqual(['dark-mode', 'account', 'tasks', 'settings', 'plans', 'billing', 'support', 'logout'])
    expect(userMenuItems(home({ billing_enabled: true }))).not.toContain('tasks')
  })

  it('tasks dot: running tasks only', () => {
    expect(tasksDot(home({ single_server: { has_running_tasks: true } }))).toBe(true)
    expect(tasksDot(home({ single_server: { has_running_tasks: false } }))).toBe(false)
    expect(tasksDot(home())).toBe(false)
    expect(tasksDot(undefined)).toBe(false)
  })

  it('Settings item where the backend offers any Settings tab, after Tasks', () => {
    expect(showSettingsItem(home(COMMUNITY))).toBe(true)
    expect(showSettingsItem(home(editionApp('single-server-community', { settings: ['api'] })))).toBe(true)
    expect(showSettingsItem(home(editionApp('single-server-community', { settings: [] })))).toBe(false)
    for (const app of [PRO, BUSINESS, MULTI]) {
      expect(showSettingsItem(home(app))).toBe(false)
      expect(userMenuItems(home(app))).not.toContain('settings')
    }
    expect(showSettingsItem(null)).toBe(false)
  })

  it('help item: Support with the link when support_link is set, on every panel', () => {
    for (const app of [COMMUNITY, DEMO, PRO, BUSINESS, MULTI, paid('multi-server-business', { help: 'support' }), {}]) {
      expect(helpMenuItem(home({ ...app, support_link: 'https://s' }))).toEqual({ key: 'support', href: 'https://s' })
    }
  })

  it('help item: PanelAlpha\'s community (Discord) without a support link where the backend names it (the Community panel)', () => {
    for (const app of [COMMUNITY, DEMO]) {
      expect(helpMenuItem(home({ ...app, support_link: null }))).toEqual({ key: 'discord', href: DISCORD_URL })
      expect(helpMenuItem(home({ ...app, support_link: '' }))).toEqual({ key: 'discord', href: DISCORD_URL })
      expect(helpMenuItem(home(app))).toEqual({ key: 'discord', href: DISCORD_URL })
    }
  })

  it('help item: none for a paid panel\'s client without a support link, nor where the help is unknown', () => {
    for (const app of [PRO, BUSINESS, MULTI]) {
      expect(helpMenuItem(home({ ...app, support_link: null }))).toBeNull()
      expect(helpMenuItem(home({ ...app, support_link: '' }))).toBeNull()
    }
    // `support` names the provider's link: without one there is nothing to open.
    expect(helpMenuItem(home({ ...paid('single-server-business', { help: 'support' }), support_link: null }))).toBeNull()
    expect(helpMenuItem(home({ support_link: null }))).toBeNull()
    expect(helpMenuItem(home())).toBeNull()
    expect(helpMenuItem(null)).toBeNull()
  })
})
