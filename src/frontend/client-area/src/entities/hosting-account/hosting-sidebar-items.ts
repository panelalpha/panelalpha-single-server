import type { HostingMenuService } from './hosting-account.types'
import { hasPrivilege, HOSTING_PRIVILEGES as P } from './hosting-privileges'

// The menu of the My Server frame, the same on the desktop sidebar (grouped) and the tabs below 1200 px (flat): Usage (Community only,
// see `hostingPages`), then the service's server pages (DNS, Email Addresses, Email Forwarders). The other hosting sections live in each project's Advanced tab,
// and the all-projects Containers page opens by its address. The list keeps only the pages the backend offers
// (`user.hosting.pages`), so a panel shows more or less of the one frame. `titleKey` is a legacy i18n key.

/** The address of My Server's Usage page; the frame's other pages are `/hosting/<segment>`. */
export const MY_SERVER_PATH = '/my-server'

/** The address of an offered page of the frame (`user.hosting.pages` segment). */
export function hostingPagePath (segment: string): string {
  return segment === 'usage' ? MY_SERVER_PATH : `/hosting/${segment}`
}

export interface SidebarItem {
  key: string
  to: string
  titleKey: string
  group: 'manage' | 'email'
  /** Red dot after the title: the email records of the service are not configured. */
  showDot?: boolean
}

export interface SidebarContext {
  /** `showEmailRecordConfiguration && !isEmailRecordsConfigured`. */
  emailRecordsDot: boolean
  /** `hostingPages(home)`: the pages the backend offers; an item of any other page is left out. */
  pages: readonly string[]
}

/** The page is titled SSH when the plan allows SSH access (the panel says so only where the server has it). */
export function sftpPageType (service: Pick<HostingMenuService, 'plan_settings'>): 'ssh' | 'sftp' {
  return service.plan_settings.default_ssh_access_enabled || service.plan_settings.allow_user_enable_ssh_access ? 'ssh' : 'sftp'
}

/** Whether the route has its own tab: the same prefix rule as `isCurrent` in the sidebar. */
export function hasTabForPath (items: SidebarItem[], path: string): boolean {
  return items.some(item => path.startsWith(item.to))
}

/** DNS, then the e-mail pages. Same conditions in both layouts. */
export function serviceServerItems (service: HostingMenuService, { emailRecordsDot }: Pick<SidebarContext, 'emailRecordsDot'>): SidebarItem[] {
  const items: SidebarItem[] = []
  if (service.dns_server_enabled && hasPrivilege(service, P.MANAGE_DNS) && service.plan_settings.dns_management_enabled) {
    items.push({ key: 'dns', to: '/hosting/dns', titleKey: 'heading.hosting.dns.title', group: 'manage' })
  }
  if (service.email_server_enabled && hasPrivilege(service, P.MANAGE_EMAIL)) {
    items.push({ key: 'email-addresses', to: '/hosting/email-addresses', titleKey: 'heading.hosting.emailAddress.title', group: 'email', showDot: emailRecordsDot }, { key: 'email-forwarders', to: '/hosting/email-forwarders', titleKey: 'heading.hosting.emailForwarders.title', group: 'email' })
  }
  return items
}

export function sidebarItems (service: HostingMenuService, context: SidebarContext): SidebarItem[] {
  const items: SidebarItem[] = [
    { key: 'usage', to: MY_SERVER_PATH, titleKey: 'heading.hosting.usage.title', group: 'manage' },
    ...serviceServerItems(service, context),
  ]
  return items.filter(item => context.pages.includes(item.key))
}
