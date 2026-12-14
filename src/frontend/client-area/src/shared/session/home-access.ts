import type { HomeResponse } from '@/shared/session/session.api'
import { capabilities, capability } from '@/shared/session/capabilities'

/**
 * What the shell and the views ask of `/home`. Every answer comes from the capabilities the server sends (`app.capabilities`) and
 * the user's data; none from the edition's name.
 */

type Home = HomeResponse | null | undefined

/** The Admin Area dropdown and "Full server management": the panel's own administrator (`admin_area`). */
export function adminAreaOffered (home: Home): boolean {
  return capability(home, 'admin_area')
}

/** The My Plans page and its menu item (`services_page`). */
export function servicesPageVisible (home: Home): boolean {
  return capability(home, 'services_page')
}

/** "Upgrade": the navbar button, the user menu item, the AI Console's spent free limit and the modal they open (`upgrade`). */
export function showUpgrade (home: Home): boolean {
  return capability(home, 'upgrade')
}

export function hasHostingAccess (home: Home): boolean {
  return home?.user?.has_hosting_access === true
}

/**
 * A plan's usage is an action of My Plans, and My Server has no Usage page: on a panel whose plans have limits (`service_limits`)
 * a client sees the usage of their own hosting account, never the server's CPU, RAM and disk. The Community panel's owner is the
 * server's administrator, so its Usage page stays.
 */
export function planUsageOnServices (home: Home): boolean {
  return capability(home, 'service_limits')
}

/**
 * The `/hosting/<segment>` pages the backend offers this user (`user.hosting.pages`), in menu order, without Usage where the plan
 * usage is on My Plans ({@link planUsageOnServices}). Empty before `/home` names them, for a guest, and for a backend that does not
 * send them: then no hosting page opens.
 */
export function hostingPages (home: Home): readonly string[] {
  const pages = home?.user?.hosting?.pages
  if (!Array.isArray(pages)) {
    return []
  }
  const withoutServerUsage = planUsageOnServices(home)
  return pages.filter((page): page is string => typeof page === 'string' && !(withoutServerUsage && page === 'usage'))
}

/** Whether `/hosting/<segment>` is one of the offered pages. */
export function hostingPageOffered (home: Home, segment: string): boolean {
  return hostingPages(home).includes(segment)
}

/** The frame's service switcher (`user.hosting.service_switcher`): a user with more than one service. */
export function hostingServiceSwitcher (home: Home): boolean {
  return home?.user?.hosting?.service_switcher === true
}

/**
 * The offered pages My Server lists in its menu, in order. The all-projects Containers page has no menu item (it opens by its
 * address), so a user offered nothing else has no My Server.
 */
export function myServerMenuPages (home: Home): readonly string[] {
  return hostingPages(home).filter(page => page !== 'containers')
}

/** The hosting sections a project's Advanced tab may list (`hosting_sections`); the project's privileges still decide each. */
export function projectHostingSections (home: Home): readonly string[] {
  return capability(home, 'hosting_sections')
}

/**
 * The onboarding's PanelAlpha GO! source: `app.go_catalog` (paired with the Hub, or licensed). A panel that pairs with the Hub in its
 * Client Area (`hub_pairing`) always offers it; unpaired, its card is locked behind the Hub connect ({@see goLockedBehindHub}).
 */
export function goSourceOffered (home: Home): boolean {
  return home?.app?.go_catalog === true || capability(home, 'hub_pairing')
}

/** The Hub is not connected yet on a panel that pairs with it in its Client Area; an absent `hub_paired` says nothing. */
export function hubNotConnected (home: Home): boolean {
  return capability(home, 'hub_pairing') && home?.app?.hub_paired === false
}

/** The GO! card asks to connect to PanelAlpha Hub first ({@see hubNotConnected}). */
export function goLockedBehindHub (home: Home): boolean {
  return hubNotConnected(home)
}

/** What My Account's API tab holds (`account_api`): the owner's switches and keys, the user's own keys, or no tab (false). */
export function accountApi (home: Home): false | 'owner' | 'user' {
  return capability(home, 'account_api')
}

/** My Account's API tab: `account_api`. */
export function hasUserApiAccess (home: Home): boolean {
  return accountApi(home) !== false
}

/** The REST reference linked from the API tab (`/my-account/api/docs`): `api_reference`, with the tab. */
export function hasUserRestApiAccess (home: Home): boolean {
  return hasUserApiAccess(home) && capabilities(home).api_reference
}

/** A tab of the panel's Settings page is offered (`settings`). */
export function settingsTabOffered (home: Home, tab: string): boolean {
  return capability(home, 'settings').includes(tab)
}

/** The panel's Settings page: any of its tabs is offered. */
export function settingsPageOffered (home: Home): boolean {
  return capability(home, 'settings').length > 0
}
