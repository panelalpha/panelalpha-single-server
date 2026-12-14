import type { HostingService } from './hosting.types'
import { hasAnyHostingPrivilege } from '@/entities/hosting-account/hosting-privileges'
import { hostingPagePath, MY_SERVER_PATH, type SidebarContext, sidebarItems } from '@/entities/hosting-account/hosting-sidebar-items'

// Pure part of the hosting frame.

/** The server account fields the screens read, derived from `details` and `main_domain_nameservers`. */
export function mapServerAccounts (service: HostingService): HostingService {
  return {
    ...service,
    server_accounts: service.server_accounts.map(account => {
      const mapped = { ...account }
      if (account.details?.homedir) {
        mapped.homedir = `${account.details.homedir}/`
      }
      if (account.details?.mysql_db_prefix) {
        mapped.mysql_db_prefix = account.details.mysql_db_prefix
      }
      if (account.main_domain_nameservers) {
        mapped.nameservers = account.main_domain_nameservers || []
      }
      if (account.details?.ip_address) {
        mapped.ip_address = account.details.ip_address || null
      }
      return mapped
    }),
  }
}

export interface SortedServices {
  /** Every mapped service, unfiltered (the lookup of a requested id searches this list). */
  all: HostingService[]
  /** Services the frame offers: active, with server accounts and a `hosting.*` privilege. */
  services: HostingService[]
  /** The last suspended or cancelled service. */
  suspended: HostingService | null
}

/**
 * `"<plan> - <domain>"` (built by `sortServices`) into the plan and the domain. A plan name may itself contain
 * `" - "` and a domain never does, so the split is at the last separator. A name without one is all plan.
 */
export function splitServiceName (name: string): [string, string | undefined] {
  const index = name.lastIndexOf(' - ')
  if (index === -1) {
    return [name, undefined]
  }
  return [name.slice(0, index), name.slice(index + 3)]
}

export function sortServices (raw: HostingService[]): SortedServices {
  const all = raw.map(service => ({ ...mapServerAccounts(service), name: `${service.plan_name} - ${service.domain}` }))
  const services: HostingService[] = []
  let suspended: HostingService | null = null

  for (const service of all) {
    if (service.status === 'suspended' || service.status === 'cancelled') {
      suspended = service
      continue
    }
    if (service.server_accounts.length === 0) {
      continue
    }
    if (service.status !== 'active') {
      continue
    }
    if (!hasAnyHostingPrivilege(service)) {
      continue
    }
    services.push(service)
  }

  return { all, services, suspended }
}

/**
 * No requested id or an unknown one selects the first service; a known id selects the service found
 * in the **unfiltered** list (so it can be a service the frame would not offer). Ids compare loosely (`==`): a query
 * string `"5"` finds service 5.
 */
export function selectService (sorted: SortedServices, requestedId: string | number | null | undefined): HostingService | null {
  const first = sorted.services[0]
  if (first === undefined) {
    return null
  }
  if (!requestedId) {
    return first
  }
  return sorted.all.find(service => String(service.id) === String(requestedId)) ?? first
}

export interface RequestedServiceSources {
  /** `$route.params.instance.service_id`. */
  fromParams?: string | number | null
  /** `sessionStorage.selectedPlanId` (JSON). */
  fromSession?: string | number | null
  /** `$route.query.id`. */
  fromQuery?: string | null
}

/**
 * Params, then session, then `?id=`. `consumeQuery` is true only when the query id decided the
 * choice: legacy removes `id` from the query just then (a session id wins and leaves the query alone).
 */
export function resolveRequestedService ({ fromParams, fromSession, fromQuery }: RequestedServiceSources): { id: string | number | null, consumeQuery: boolean } {
  const known = fromParams || fromSession
  if (known) {
    return { id: known, consumeQuery: false }
  }
  if (fromQuery) {
    return { id: fromQuery, consumeQuery: true }
  }
  return { id: null, consumeQuery: false }
}

/** The page segment of a My Server route (`/my-server` or `/hosting/<page>`), or `null` (a trailing slash is allowed, deeper paths are not). */
export function hostingPageSegment (path: string): string | null {
  if (path.replace(/\/$/, '') === MY_SERVER_PATH) {
    return 'usage'
  }
  const match = /^\/hosting\/([^/]+)\/?$/.exec(path)
  return match ? match[1]! : null
}

/** The all-projects Containers page opens by its address when it is offered; the menu has no item for it. */
const PAGES_WITHOUT_MENU_ITEM: ReadonlySet<string> = new Set(['containers'])

/**
 * Where an e-mail page leads when there is no e-mail server to manage (the plan has none, or the selected service): a page that says
 * so, instead of another page with no word why (e.g. Containers for `/hosting/email-addresses`).
 */
export const NO_EMAIL_SERVER_PATH = '/hosting/no-email-server'
const EMAIL_PAGES: ReadonlySet<string> = new Set(['email-addresses', 'email-forwarders'])

/**
 * The redirect for a page the selected service does not offer, or `null` when it does (the route gate, `hostingPageEntry`, has
 * already checked that the panel offers the page). The menu is the list of pages the service has: Usage and the server pages
 * (DNS, e-mail); a direct address of another one must not mount the page, and leads to the first one the menu lists, or to `/`.
 */
export function hiddenHostingPageRedirect (
  path: string,
  service: HostingService,
  context: Pick<SidebarContext, 'pages'>,
): string | null {
  const segment = hostingPageSegment(path)
  if (segment === null || PAGES_WITHOUT_MENU_ITEM.has(segment)) {
    return null
  }
  const items = sidebarItems(service, { ...context, emailRecordsDot: false })
  if (path === NO_EMAIL_SERVER_PATH) {
    // The page that says there is no e-mail server stands for a service without one; a service with one goes to its e-mail page, or
    // its first page. Only the frame knows the selected service: the route gate (`noEmailServerEntry`) knows the panel's pages.
    if (service.email_server_enabled !== true) {
      return null
    }
    return items.find(item => EMAIL_PAGES.has(item.key))?.to ?? items[0]?.to ?? '/'
  }
  if (items.some(item => item.to === hostingPagePath(segment))) {
    return null
  }
  // Without an e-mail server the e-mail pages say so; without the privilege they lead on like any other page.
  return EMAIL_PAGES.has(segment) && service.email_server_enabled !== true ? NO_EMAIL_SERVER_PATH : (items[0]?.to ?? '/')
}

/** The first hosting page to open ({@link hostingPagePath}): the first one the menu lists, else the first offered one, or `/` without any. */
export function firstHostingPage (pages: readonly string[]): string {
  const first = pages.find(page => !PAGES_WITHOUT_MENU_ITEM.has(page)) ?? pages[0]
  return first === undefined ? '/' : hostingPagePath(first)
}

/**
 * Entry to a hosting page: it opens when the backend offers it (`user.hosting.pages`), otherwise the user lands on the
 * first offered page, or `/` without any; an e-mail page on the page that says there is no e-mail server. Runs after the global
 * guard, so `/home` is known.
 */
export function hostingPageEntry (pages: readonly string[], segment: string): true | string {
  if (pages.includes(segment)) {
    return true
  }
  return EMAIL_PAGES.has(segment) && pages.length > 0 ? NO_EMAIL_SERVER_PATH : firstHostingPage(pages)
}

/**
 * Entry to the no-e-mail-server page: it stands while the panel offers hosting pages. The e-mail pages are offered when any service
 * has an e-mail server, so whether the selected one has is the frame's call (`hiddenHostingPageRedirect`); sending the page back to
 * the e-mail page here, which the frame sends to this page for a service without one, would leave both pages blank.
 */
export function noEmailServerEntry (pages: readonly string[]): true | string {
  return pages.length === 0 ? '/' : true
}
