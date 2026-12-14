import type { RouteRecordRaw } from 'vue-router'
import { firstHostingPage, hostingPageEntry, NO_EMAIL_SERVER_PATH, noEmailServerEntry } from '@/views/hosting/hosting-service'
import { MY_SERVER_PATH } from '@/entities/hosting-account/hosting-sidebar-items'
import { hostingPages } from '@/shared/session/home-access'
import { useSessionStore } from '@/shared/session/session.store'

// The My Server frame is the parent and every page a child with an absolute path. Each page opens only when the backend offers it
// (`user.hosting.pages`, without Usage where the plan usage is on My Plans); `/hosting/` leads to the first page the menu lists. Usage
// is `/my-server` (the old `/hosting/usage` leads there). Files, domains, FTP, SFTP, databases and cron are
// sections of a project's Advanced tab in every edition, not pages of this frame: any other `/hosting/...` address (the old My Hosting
// pages – Summary, Domains, FTP, SFTP, Databases, Cron, File Manager – with or without a `?service=`) leads to My Projects.

/** Where an address under `/hosting/` that is no page of the frame leads: the projects hold those sections now. */
export const REMOVED_HOSTING_PAGE_TARGET = '/projects'

/** The route gate of a hosting page: the page, or the first offered one, or `/`. */
function offeredPage (segment: string): () => true | string {
  return () => hostingPageEntry(hostingPages(useSessionStore().home), segment)
}

export const hostingRoutes: RouteRecordRaw[] = [
  {
    path: '/hosting/',
    name: 'hosting',
    component: () => import('@/views/hosting/HostingView.vue'),
    meta: { requiresAuth: true, displayNavbar: true },
    children: [
      {
        // A gate, not a record `redirect`: that resolves before `/home` is known, and the first page depends on it.
        path: '/hosting/',
        name: 'hosting-first-page',
        component: { render: () => null },
        beforeEnter: () => firstHostingPage(hostingPages(useSessionStore().home)),
      },
      {
        path: MY_SERVER_PATH,
        name: 'hosting-usage',
        component: () => import('@/views/hosting/usage/UsageView.vue'),
        meta: { title: 'usage' },
        beforeEnter: offeredPage('usage'),
      },
      {
        path: '/hosting/email-addresses',
        name: 'hosting-email-addresses',
        component: () => import('@/views/hosting/email-addresses/EmailAddressesView.vue'),
        meta: { title: 'email-addresses' },
        beforeEnter: offeredPage('email-addresses'),
      },
      {
        path: '/hosting/email-forwarders',
        name: 'hosting-email-forwarders',
        component: () => import('@/views/hosting/email-forwarders/EmailForwardersView.vue'),
        meta: { title: 'email-forwarders' },
        beforeEnter: offeredPage('email-forwarders'),
      },
      {
        path: '/hosting/dns',
        name: 'hosting-dns',
        component: () => import('@/views/hosting/dns/DnsView.vue'),
        meta: { title: 'dns' },
        beforeEnter: offeredPage('dns'),
      },
      {
        // Where the e-mail pages lead when there is no e-mail server: it says so (no menu item, no API call).
        path: NO_EMAIL_SERVER_PATH,
        name: 'hosting-no-email-server',
        component: () => import('@/views/hosting/email-addresses/NoEmailServerView.vue'),
        meta: { title: 'email-addresses' },
        beforeEnter: () => noEmailServerEntry(hostingPages(useSessionStore().home)),
      },
      {
        // The all-projects Containers page: no menu item, it opens by its address.
        path: '/hosting/containers',
        name: 'hosting-containers',
        component: () => import('@/views/hosting/containers/ContainersView.vue'),
        meta: { title: 'containers' },
        beforeEnter: offeredPage('containers'),
      },
    ],
  },
  {
    // A string target keeps the query and the hash; the gate of `/my-server` decides whether the page is offered.
    path: '/hosting/usage',
    name: 'hosting-usage-old',
    redirect: MY_SERVER_PATH,
  },
  {
    // Static paths rank above this one, so only an address the frame no longer has gets here. The old `?service=` and any hash mean
    // nothing on My Projects, so they are dropped (a plain string target would keep them).
    path: '/hosting/:removed(.+)',
    name: 'hosting-removed',
    redirect: () => ({ path: REMOVED_HOSTING_PAGE_TARGET, query: {}, hash: '' }),
  },
]
