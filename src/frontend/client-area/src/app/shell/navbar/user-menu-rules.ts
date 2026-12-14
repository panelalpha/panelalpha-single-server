import type { HomeResponse, HomeService } from '@/shared/session/session.api'
import { capability } from '@/shared/session/capabilities'
import { hasHostingAccess, myServerMenuPages, servicesPageVisible, settingsPageOffered } from '@/shared/session/home-access'
import { hasRunningTasks } from './admin-menu-rules'

export function hasTrialOrSuspendedService (services: readonly HomeService[] | undefined): boolean {
  return (services ?? []).some(service => service.status === 'suspended' || (service.status === 'active' && Boolean(service.is_trial)))
}

/** The account menu needs `billing_enabled` as well as a trial or suspended service. */
export function userBadgeWarning (home: HomeResponse | null | undefined): boolean {
  return Boolean(home?.app?.billing_enabled) && hasTrialOrSuspendedService(home?.user?.services)
}

/** Legacy hard-codes `false` (TODO upstream), so the `error` badge never shows. */
export function userBadgeError (): boolean {
  return false
}

/** The `badge` colour passed to `UserAvatar` (`''` hides it) (the same as the My Plans dot). */
export function userBadge (home: HomeResponse | null | undefined): '' | 'error' | 'warning' {
  if (userBadgeError()) {
    return 'error'
  }
  return userBadgeWarning(home) ? 'warning' : ''
}

/** The dark mode switch of the user menu (`dark_mode_switch`: on unless the theme the administrator saved forbids it). */
export function allowToChangeMode (home: HomeResponse | null | undefined): boolean {
  return capability(home, 'dark_mode_switch')
}

/** The Tasks page in the user menu (`tasks_page`). */
export function showTasksItem (home: HomeResponse | null | undefined): boolean {
  return capability(home, 'tasks_page')
}

/** Warning dot on the Tasks item while a task runs. */
export function tasksDot (home: HomeResponse | null | undefined): boolean {
  return hasRunningTasks(home)
}

/** "My Server" is a user menu item wherever the backend offers a page its menu lists (`user.hosting.pages`). */
export function showMyServerItem (home: HomeResponse | null | undefined): boolean {
  return hasHostingAccess(home) && myServerMenuPages(home).length > 0
}

/** The panel's Settings page in the user menu (`settings`). */
export function showSettingsItem (home: HomeResponse | null | undefined): boolean {
  return settingsPageOffered(home)
}

export const DISCORD_URL = 'https://discord.gg/9twHWR7xGX'

export type UserMenuItemKey = 'dark-mode' | 'account' | 'my-server' | 'tasks' | 'settings' | 'plans' | 'billing' | 'support' | 'logout'

/**
 * Ordered items of the user menu; `support` is the help item, absent where `helpMenuItem` gives none.
 */
export function userMenuItems (home: HomeResponse | null | undefined): UserMenuItemKey[] {
  const billing = Boolean(home?.app?.billing_enabled)
  return [
    ...(allowToChangeMode(home) ? ['dark-mode' as const] : []),
    'account',
    ...(showMyServerItem(home) ? ['my-server' as const] : []),
    ...(showTasksItem(home) ? ['tasks' as const] : []),
    ...(showSettingsItem(home) ? ['settings' as const] : []),
    ...(servicesPageVisible(home) ? ['plans' as const] : []),
    ...(billing ? ['billing' as const] : []),
    ...(helpMenuItem(home) ? ['support' as const] : []),
    'logout',
  ]
}

export type HelpMenuItem = { key: 'support' | 'discord', href: string }

/**
 * The help item of the user menu: "Support" with `support_link` when the panel sends one, else PanelAlpha's community (Discord)
 * where the server names it (`help: 'community'`, the Community panel), else none: a paid panel's client whose administrator set
 * no support link has no help item.
 */
export function helpMenuItem (home: HomeResponse | null | undefined): HelpMenuItem | null {
  const link = home?.app?.support_link
  if (typeof link === 'string' && link !== '') {
    return { key: 'support', href: link }
  }
  if (capability(home, 'help') === 'community') {
    return { key: 'discord', href: DISCORD_URL }
  }
  return null
}
