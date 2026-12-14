import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { PRIVILEGES as P } from '@/entities/privileges/privileges'
import { type RawInstance, toInstanceResource } from '@/entities/project/instance-resource'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import AdvancedView from './AdvancedView.vue'

// The redirect of a hidden hosting section.

function rawInstance (privileges: string[], overrides: Partial<RawInstance> = {}): RawInstance {
  return {
    id: 7,
    type: 'custom',
    name: 'Project 7',
    url: 'https://203.0.113.20',
    domain: 'project.example.com',
    service_status: 'active',
    status: 'active',
    created_at: '2026-01-01T00:00:00.000Z',
    service_created_at: '2026-01-01T00:00:00.000Z',
    async_status: { installation: 'finished' },
    labels: [],
    privileges,
    plan_settings: {},
    shared_access: [],
    staging_apps: [],
    details: {},
    server_settings: {},
    ...overrides,
  }
}

const Page = { template: '<div />' }

async function mountAt (path: string, options: { singleServer: boolean, privileges: string[], instance?: Partial<RawInstance>, offeredSections?: string[], community?: boolean }) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.hydrateHome({
    // `hosting_sections`: what the panel offers inside a project; every edition's backend sends them all.
    app: { integrations: {}, ...editionApp(options.community ? 'single-server-community' : (options.singleServer ? 'single-server-pro' : 'multi-server-business'), options.offeredSections ? { hosting_sections: options.offeredSections } : {}) },
    user: { name: 'Jane', services: [], has_hosting_access: true, hosting: { pages: options.singleServer ? ['usage', 'containers'] : ['containers'], service_switcher: false } },
  })
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/projects/:id/advanced/details', component: Page },
      { path: '/projects/:id/advanced/domains', component: Page, meta: { advancedHostingSection: 'domains' } },
      { path: '/projects/:id/advanced/ftp', component: Page, meta: { advancedHostingSection: 'ftp' } },
      { path: '/projects/:id/advanced/file-manager', component: Page, meta: { advancedHostingSection: 'file-manager' } },
      { path: '/projects/:id/advanced/cron', component: Page, meta: { advancedHostingSection: 'cron' } },
      { path: '/projects/:id/advanced/sftp', component: Page, meta: { advancedHostingSection: 'sftp' } },
      { path: '/projects/:id/advanced/databases', component: Page, meta: { advancedHostingSection: 'databases' } },
      { path: '/projects/:id/advanced/security', component: Page },
      { path: '/projects/:id/advanced/cloudflare', component: Page },
      { path: '/projects/:id/advanced/edge-cache', component: Page },
      { path: '/projects/:id/advanced/cdn', component: Page },
      { path: '/projects/:id/advanced/users', component: Page },
      { path: '/projects/:id/advanced/pro-dns', component: Page },
      { path: '/projects/:id/advanced/pro-email', component: Page },
      { path: '/projects/:id/advanced/copy-instance', component: Page },
      { path: '/instances/:id/advanced/users', component: Page },
      { path: '/instances/:id/advanced/details', component: Page },
    ],
  })
  await router.push(path)
  const replace = vi.spyOn(router, 'replace')
  await mountKit(AdvancedView, {
    props: { instance: toInstanceResource(rawInstance(options.privileges, options.instance)) },
    global: { plugins: [pinia, router], stubs: { AdvancedPagesSidebar: true } },
  })
  await flushPromises()
  return { router, replace }
}

describe('AdvancedView hidden hosting section', () => {
  // The project keeps its hosting sections in every edition: Multi has them inside the project too.
  it('stays on a hosting section on multi-server with the privilege', async () => {
    const { router, replace } = await mountAt('/projects/7/advanced/ftp', { singleServer: false, privileges: [P.MANAGE_FTP] })
    expect(replace).not.toHaveBeenCalled()
    expect(router.currentRoute.value.path).toBe('/projects/7/advanced/ftp')
  })

  // The panel names the sections it offers (`capabilities.hosting_sections`): one it leaves out goes to Details, the others stay.
  it.each([[true], [false]])('replaces a hosting section the panel does not offer, and keeps one it does (single-server: %s)', async singleServer => {
    const ftp = await mountAt('/projects/7/advanced/ftp', { singleServer, privileges: [P.MANAGE_FTP], offeredSections: ['cron'] })
    expect(ftp.replace).toHaveBeenCalledWith('/projects/7/advanced/details')
    const cron = await mountAt('/projects/7/advanced/cron', { singleServer, privileges: [P.MANAGE_CRON], offeredSections: ['cron'] })
    expect(cron.replace).not.toHaveBeenCalled()
  })

  it('replaces a hosting section on multi-server without the privilege', async () => {
    const { replace } = await mountAt('/projects/7/advanced/ftp', { singleServer: false, privileges: [] })
    expect(replace).toHaveBeenCalledWith('/projects/7/advanced/details')
  })

  it('stays on the section on single-server with the privilege', async () => {
    const { router, replace } = await mountAt('/projects/7/advanced/ftp', { singleServer: true, privileges: [P.MANAGE_FTP] })
    expect(replace).not.toHaveBeenCalled()
    expect(router.currentRoute.value.path).toBe('/projects/7/advanced/ftp')
  })

  it('replaces the section on single-server without the privilege', async () => {
    const { replace } = await mountAt('/projects/7/advanced/ftp', { singleServer: true, privileges: [] })
    expect(replace).toHaveBeenCalledWith('/projects/7/advanced/details')
  })

  it('replaces file-manager on single-server without the privilege and keeps it with the privilege', async () => {
    const hidden = await mountAt('/projects/7/advanced/file-manager', { singleServer: true, privileges: [] })
    expect(hidden.replace).toHaveBeenCalledWith('/projects/7/advanced/details')
    const shown = await mountAt('/projects/7/advanced/file-manager', { singleServer: true, privileges: [P.MANAGE_FILE_MANAGER] })
    expect(shown.replace).not.toHaveBeenCalled()
  })

  it('replaces the domains section without the privilege and keeps it with the privilege in every edition', async () => {
    const hidden = await mountAt('/projects/7/advanced/domains', { singleServer: true, privileges: [] })
    expect(hidden.replace).toHaveBeenCalledWith('/projects/7/advanced/details')
    const multi = await mountAt('/projects/7/advanced/domains', { singleServer: false, privileges: [P.MANAGE_DOMAINS] })
    expect(multi.replace).not.toHaveBeenCalled()
    const shown = await mountAt('/projects/7/advanced/domains', { singleServer: true, privileges: [P.MANAGE_DOMAINS] })
    expect(shown.replace).not.toHaveBeenCalled()
  })

  it('replaces the cron section on single-server without the privilege', async () => {
    const { replace } = await mountAt('/projects/7/advanced/cron', { singleServer: true, privileges: [] })
    expect(replace).toHaveBeenCalledWith('/projects/7/advanced/details')
  })

  it('stays on the cron section on single-server with the privilege', async () => {
    const { router, replace } = await mountAt('/projects/7/advanced/cron', { singleServer: true, privileges: [P.MANAGE_CRON] })
    expect(replace).not.toHaveBeenCalled()
    expect(router.currentRoute.value.path).toBe('/projects/7/advanced/cron')
  })

  it('stays on the cron section on multi-server with the privilege (ui-cron entry from a link)', async () => {
    const { router, replace } = await mountAt('/projects/7/advanced/cron', { singleServer: false, privileges: [P.MANAGE_CRON] })
    expect(replace).not.toHaveBeenCalled()
    expect(router.currentRoute.value.path).toBe('/projects/7/advanced/cron')
  })

  it('replaces sftp on single-server without the privilege and stays with it', async () => {
    const without = await mountAt('/projects/7/advanced/sftp', { singleServer: true, privileges: [] })
    expect(without.replace).toHaveBeenCalledWith('/projects/7/advanced/details')
    const withPriv = await mountAt('/projects/7/advanced/sftp', { singleServer: true, privileges: [P.MANAGE_SFTP] })
    expect(withPriv.replace).not.toHaveBeenCalled()
    expect(withPriv.router.currentRoute.value.path).toBe('/projects/7/advanced/sftp')
  })

  it('replaces databases on single-server without MySQL and phpMyAdmin SSO privileges and stays with either one', async () => {
    const without = await mountAt('/projects/7/advanced/databases', { singleServer: true, privileges: [] })
    expect(without.replace).toHaveBeenCalledWith('/projects/7/advanced/details')
    for (const privilege of [P.MANAGE_MYSQL, P.PHPMYADMIN_SSO]) {
      const shown = await mountAt('/projects/7/advanced/databases', { singleServer: true, privileges: [privilege] })
      expect(shown.replace).not.toHaveBeenCalled()
      expect(shown.router.currentRoute.value.path).toBe('/projects/7/advanced/databases')
    }
  })

  it('stays on databases on multi-server with the MySQL privilege', async () => {
    const { replace } = await mountAt('/projects/7/advanced/databases', { singleServer: false, privileges: [P.MANAGE_MYSQL] })
    expect(replace).not.toHaveBeenCalled()
  })

  // The app Users page is not offered to WordPress (its own users page is `wordpress-users`).
  it.each([
    ['/projects/7/advanced/users', '/projects/7/advanced/details', 'wordpress'],
    ['/instances/7/advanced/users', '/instances/7/advanced/details', 'wordpress'],
  ])('replaces the hidden page %s with Details', async (path, target, type) => {
    const { router } = await mountAt(path, { singleServer: true, privileges: [P.MANAGE_GENERAL_USERS, P.COPY_INSTANCE], instance: { type } })
    expect(router.currentRoute.value.fullPath).toBe(target)
  })

  // Copy Project follows the plan flag and the privilege in every edition (old `AdvancedPagesSidebar.vue:21-26`).
  it.each([true, false])('keeps Copy Project with the plan flag and the privilege (single server: %s)', async singleServer => {
    const { router, replace } = await mountAt('/projects/7/advanced/copy-instance', {
      singleServer,
      privileges: [P.COPY_INSTANCE],
      instance: { plan_settings: { copy_instance_allowed: true } },
    })
    expect(replace).not.toHaveBeenCalled()
    expect(router.currentRoute.value.path).toBe('/projects/7/advanced/copy-instance')
  })

  it.each([
    ['without the plan flag', [P.COPY_INSTANCE], { plan_settings: { copy_instance_allowed: false } }],
    ['without the privilege', [], { plan_settings: { copy_instance_allowed: true } }],
  ])('replaces Copy Project with Details %s', async (_label, privileges, instance) => {
    const { replace } = await mountAt('/projects/7/advanced/copy-instance', { singleServer: false, privileges, instance })
    expect(replace).toHaveBeenCalledWith('/projects/7/advanced/details')
  })

  // The locked pages follow `upgrade` (Community only), not a privilege.
  it.each(['pro-dns', 'pro-email'])('stays on the locked %s page in Community, with no privilege', async segment => {
    const { router, replace } = await mountAt(`/projects/7/advanced/${segment}`, { singleServer: true, privileges: [], community: true })
    expect(replace).not.toHaveBeenCalled()
    expect(router.currentRoute.value.path).toBe(`/projects/7/advanced/${segment}`)
  })

  it.each([
    ['pro-dns', true],
    ['pro-email', true],
    ['pro-dns', false],
    ['pro-email', false],
  ])('replaces the locked %s page with Details on a paid panel (single-server: %s)', async (segment, singleServer) => {
    const { router, replace } = await mountAt(`/projects/7/advanced/${segment}`, { singleServer, privileges: [] })
    expect(replace).toHaveBeenCalledWith('/projects/7/advanced/details')
    expect(router.currentRoute.value.path).toBe('/projects/7/advanced/details')
  })

  it('does not redirect a route without the section meta', async () => {
    const { replace } = await mountAt('/projects/7/advanced/security', { singleServer: false, privileges: [P.MANAGE_SECURITY, P.MANAGE_SSL] })
    expect(replace).not.toHaveBeenCalled()
  })
})

// Cloudflare and CDN follow the instance's privileges and flags, Edge Cache needs a WP Cloud server. In Free none of
// them is offered, so a direct URL must not mount the page (its GET would answer 404 with an error toast).
describe('AdvancedView instance-gated pages', () => {
  it('replaces Cloudflare with Details when the sidebar does not offer it', async () => {
    const { router, replace } = await mountAt('/projects/7/advanced/cloudflare', { singleServer: true, privileges: [] })
    expect(replace).toHaveBeenCalledWith('/projects/7/advanced/details')
    expect(router.currentRoute.value.path).toBe('/projects/7/advanced/details')
  })

  it('keeps Cloudflare when the privilege, the Cloudflare DNS service and a zone offer it', async () => {
    const { router, replace } = await mountAt('/projects/7/advanced/cloudflare', {
      singleServer: true,
      privileges: [P.MANAGE_CLOUDFLARE],
      instance: { service_has_dns_cloudflare: true, domain_has_dns_zone: true },
    })
    expect(replace).not.toHaveBeenCalled()
    expect(router.currentRoute.value.path).toBe('/projects/7/advanced/cloudflare')
  })

  it('replaces Edge Cache without a WP Cloud server and keeps it with the privilege on one', async () => {
    const hidden = await mountAt('/projects/7/advanced/edge-cache', { singleServer: true, privileges: [P.MANAGE_EDGE_CACHE] })
    expect(hidden.replace).toHaveBeenCalledWith('/projects/7/advanced/details')
    const shown = await mountAt('/projects/7/advanced/edge-cache', {
      singleServer: true,
      privileges: [P.MANAGE_EDGE_CACHE],
      instance: { hosting_server_type: 'wp-cloud' },
    })
    expect(shown.replace).not.toHaveBeenCalled()
    expect(shown.router.currentRoute.value.path).toBe('/projects/7/advanced/edge-cache')
  })

  it('replaces CDN without the privilege and keeps it with the privilege and cdn_enabled', async () => {
    const hidden = await mountAt('/projects/7/advanced/cdn', { singleServer: true, privileges: [], instance: { cdn_enabled: true } })
    expect(hidden.replace).toHaveBeenCalledWith('/projects/7/advanced/details')
    const shown = await mountAt('/projects/7/advanced/cdn', {
      singleServer: true,
      privileges: [P.MANAGE_CDN],
      instance: { cdn_enabled: true },
    })
    expect(shown.replace).not.toHaveBeenCalled()
    expect(shown.router.currentRoute.value.path).toBe('/projects/7/advanced/cdn')
  })
})

// The hidden page's child is not mounted while the redirect to Details is pending, so it calls no API (the GET of `users` on a
// WordPress project answered 422 and showed an error toast). Legacy mounts it for a moment and ignores the error.
describe('AdvancedView entry from a link to a hidden section', () => {
  function probe (name: string) {
    return defineComponent({
      name: `${name}Probe`,
      mounted () {
        events.push(`mount:${name}Probe`)
      },
      render: () => h('div'),
    })
  }

  let events: string[] = []

  async function mountProbed (path: string, options: { singleServer: boolean, privileges: string[], instance?: Partial<RawInstance>, attrs?: Record<string, unknown> }) {
    events = []
    const pinia = createPinia()
    setActivePinia(pinia)
    const session = useSessionStore()
    session.hydrateHome({
      app: { integrations: {}, ...editionApp(options.singleServer ? 'single-server-pro' : 'multi-server-business'), single_server: { active: options.singleServer } },
      user: { name: 'Jane', services: [] },
    })
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/projects/:id/advanced/details', component: probe('Details') },
        { path: '/projects/:id/advanced/ftp', component: probe('Ftp'), meta: { advancedHostingSection: 'ftp' } },
        { path: '/projects/:id/advanced/users', component: probe('Users') },
        { path: '/projects/:id/advanced/cloudflare', component: probe('Cloudflare') },
        { path: '/projects/:id/advanced/security', component: probe('Security') },
        { path: '/projects/:id/advanced/wordpress-config', component: probe('WordpressConfig') },
        { path: '/projects/:id/advanced/themes', component: probe('Themes') },
        { path: '/projects/:id/advanced/env-file', component: probe('EnvFile') },
      ],
    })
    await router.push(path)
    const originalReplace = router.replace.bind(router)
    vi.spyOn(router, 'replace').mockImplementation(async to => {
      events.push('replace')
      return originalReplace(to)
    })
    const wrapper = await mountKit(AdvancedView, {
      props: { instance: toInstanceResource(rawInstance(options.privileges, options.instance)) },
      attrs: options.attrs,
      global: { plugins: [pinia, router], stubs: { AdvancedPagesSidebar: true } },
    })
    await flushPromises()
    return { router, wrapper }
  }

  it('does not mount the hidden section child, only Details after the redirect', async () => {
    const { router } = await mountProbed('/projects/7/advanced/ftp', { singleServer: false, privileges: [] })
    expect(router.currentRoute.value.path).toBe('/projects/7/advanced/details')
    expect(events).toContain('replace')
    expect(events).not.toContain('mount:FtpProbe')
    expect(events).toContain('mount:DetailsProbe')
  })

  it('does not mount the Users page of a project the sidebar does not offer it to (no GET, no error toast)', async () => {
    const offeredNot: Array<{ privileges: string[], instance?: Partial<RawInstance> }> = [
      // An app without the general users privilege.
      { privileges: [] },
      // WordPress, which has its own users page.
      { privileges: [P.MANAGE_GENERAL_USERS], instance: { type: 'wordpress' } },
    ]
    for (const options of offeredNot) {
      const { router } = await mountProbed('/projects/7/advanced/users', { singleServer: true, ...options })
      expect(router.currentRoute.value.path).toBe('/projects/7/advanced/details')
      expect(events).not.toContain('mount:UsersProbe')
      expect(events).toContain('mount:DetailsProbe')
    }
  })

  // The page itself says when the app's user script cannot manage its users (`UsersView.vue`).
  it.each([true, false])('mounts the app Users page of an app (supports_admin_sso %s)', async supports => {
    const { router } = await mountProbed('/projects/7/advanced/users', {
      singleServer: true,
      privileges: [P.MANAGE_GENERAL_USERS],
      instance: { type: 'custom', supports_admin_sso: supports },
    })
    expect(router.currentRoute.value.path).toBe('/projects/7/advanced/users')
    expect(events).toContain('mount:UsersProbe')
    expect(events).not.toContain('replace')
  })

  it('does not mount the Cloudflare page the sidebar does not offer (no GET, no error toast)', async () => {
    const { router } = await mountProbed('/projects/7/advanced/cloudflare', { singleServer: true, privileges: [] })
    expect(router.currentRoute.value.path).toBe('/projects/7/advanced/details')
    expect(events).not.toContain('mount:CloudflareProbe')
    expect(events).toContain('mount:DetailsProbe')
  })

  it('does not mount a WordPress-only page on a project that is not WordPress (a container project)', async () => {
    for (const [path, page] of [['/projects/7/advanced/wordpress-config', 'WordpressConfig'], ['/projects/7/advanced/themes', 'Themes']] as const) {
      const { router } = await mountProbed(path, { singleServer: true, privileges: [P.MANAGE_GIT, P.VIEW_LOGS] })
      expect(router.currentRoute.value.path).toBe('/projects/7/advanced/details')
      expect(events).not.toContain(`mount:${page}Probe`)
      expect(events).toContain('mount:DetailsProbe')
    }
  })

  it('does not mount env-file on a WordPress project even with the privilege', async () => {
    const { router } = await mountProbed('/projects/7/advanced/env-file', {
      singleServer: true,
      privileges: [P.MANAGE_ENV_FILE],
      instance: { type: 'wordpress' },
    })
    expect(router.currentRoute.value.path).toBe('/projects/7/advanced/details')
    expect(events).not.toContain('mount:EnvFileProbe')
    expect(events).toContain('mount:DetailsProbe')
  })

  it('mounts the WordPress pages a WordPress project offers', async () => {
    const { router } = await mountProbed('/projects/7/advanced/wordpress-config', {
      singleServer: true,
      privileges: [P.MANAGE_CONFIG],
      instance: { type: 'wordpress' },
    })
    expect(router.currentRoute.value.path).toBe('/projects/7/advanced/wordpress-config')
    expect(events).toContain('mount:WordpressConfigProbe')
    expect(events).not.toContain('replace')
  })

  it('mounts a visible page at once, without a redirect', async () => {
    const { router } = await mountProbed('/projects/7/advanced/security', { singleServer: false, privileges: [P.MANAGE_SECURITY, P.MANAGE_SSL] })
    expect(router.currentRoute.value.path).toBe('/projects/7/advanced/security')
    expect(events).not.toContain('replace')
    expect(events).toContain('mount:SecurityProbe')
  })

  it('keeps fallthrough attributes such as fetching off the root element', async () => {
    const { wrapper } = await mountProbed('/projects/7/advanced/details', { singleServer: false, privileges: [], attrs: { 'fetching': true, 'data-probe': 'x' } })
    const root = wrapper.element as HTMLElement
    expect(wrapper.vm.$attrs.fetching).toBe(true)
    expect(root.hasAttribute('fetching')).toBe(false)
    expect(Object.hasOwn(root.dataset, 'probe')).toBe(false)
  })
})
