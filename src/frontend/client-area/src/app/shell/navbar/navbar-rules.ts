import type { HomeResponse } from '@/shared/session/session.api'
import { capability } from '@/shared/session/capabilities'
import { type BrandLogoValues, resolveBrandLogoSrc } from '@/shared/ui/logo/brand-logo'

/**
 * Pure visibility rules of the signed-in frame: one navigation in every edition (the Community panel's), each tab shown by the
 * capability or the data `/home` sends.
 */

export type NavTabKey = 'my-instances' | 'reseller-area' | 'connect-ai' | 'ai-console'

export interface NavTab {
  key: NavTabKey
  /** Legacy i18n key under `heading.navbar.tab.*`. */
  labelKey: string
  route: string
  exact?: boolean
}

/** The Reseller Area: the panel has one (`reseller_area`) and the user is a reseller (`user.reseller_settings`). */
export function hasResellerAreaAccess (home: HomeResponse | null | undefined): boolean {
  const user = home?.user
  return capability(home, 'reseller_area') && Boolean(user) && 'reseller_settings' in user! && user!.reseller_settings !== null
}

export function navTabs (home: HomeResponse | null | undefined): NavTab[] {
  // The list is "My Projects" on `/projects/` in every edition.
  const tabs: NavTab[] = [
    { key: 'my-instances', labelKey: 'heading.navbar.tab.myProjects', route: '/projects/', exact: true },
  ]
  // A reseller's own area: the user's data (`user.reseller_settings`).
  if (hasResellerAreaAccess(home)) {
    tabs.push({ key: 'reseller-area', labelKey: 'heading.navbar.tab.resellerArea', route: '/reseller-area/' })
  }
  if (capability(home, 'connect_ai') !== false) {
    tabs.push({ key: 'connect-ai', labelKey: 'heading.navbar.tab.connectAi', route: '/connect-ai' })
  }
  // The AI Console (package `panelalpha/ai-console`), right after Connect AI, wherever `/home` says it is on.
  if (home?.app?.ai_console) {
    tabs.push({ key: 'ai-console', labelKey: 'heading.navbar.tab.aiConsole', route: '/ai-console' })
  }
  return tabs
}

/**
 * Below a project page (`/projects/...`, or an old `/instances/...` link) no tab is active and the slider is hidden, in every
 * edition (old single-server `NavbarTopNavigation.vue:87-95`). The list screens themselves (`instances`, `projects`) keep the tab.
 */
export function isInstanceDetails (path: string, routeName: string | symbol | null | undefined): boolean {
  const onResource = path.includes('/instances') || path.includes('/projects')
  return onResource && routeName !== 'instances' && routeName !== 'projects'
}

/**
 * The tab V2 `router-link` marks active for `path`: an `exact` tab matches its own path (with or without the trailing slash), any
 * other tab its path and everything below it (`/connect-ai` is active on `/connect-ai/authorize`). Without a model V4 `v-tabs` force-selects
 * the first tab on mount, so the slider would sit under My Instances on a hosting page. `null` when no tab matches.
 */
export function activeTabKey (path: string, tabs: NavTab[]): NavTabKey | null {
  const normalized = path.length > 1 ? path.replace(/\/+$/, '') : path
  for (const tab of tabs) {
    const base = tab.route.length > 1 ? tab.route.replace(/\/+$/, '') : tab.route
    if (normalized === base || (!tab.exact && normalized.startsWith(`${base}/`))) {
      return tab.key
    }
  }
  return null
}

/**  `smAndDown ? 100 : mobile ? 64 : 88`. */
export function navbarHeight (display: { smAndDown: boolean, mobile: boolean }): 100 | 64 | 88 {
  if (display.smAndDown) {
    return 100
  }
  return display.mobile ? 64 : 88
}

/** Add new is a desktop button, the FAB takes over on mobile. */
export function showAddNewButton (mobile: boolean): boolean {
  return !mobile
}

export function showFloatingButton (displayNavbar: boolean, mobile: boolean, hiddenByRoute = false): boolean {
  return displayNavbar && mobile && !hiddenByRoute
}

/** The tabs sit next to the logo on desktop and in a second row at `smAndDown`. */
export function tabsPlacement (smAndDown: boolean): 'inline' | 'second-row' {
  return smAndDown ? 'second-row' : 'inline'
}

/**
 * `src` of the navbar `img` from the theme store logos (`darkLogo` in dark, `logo` in light), the
 * bundled default when none is set. Raw SVG markup becomes a data URL, where legacy rendered it through `v-html`.
 */
export function resolveNavbarLogo (logos: BrandLogoValues, dark: boolean): string {
  return resolveBrandLogoSrc(logos, dark)
}
