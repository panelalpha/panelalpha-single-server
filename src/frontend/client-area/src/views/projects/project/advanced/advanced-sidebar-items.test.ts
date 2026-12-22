import { describe, expect, it } from 'vitest'
import { createInstancePrivilegeMethods } from '@/entities/privileges/instance-privilege-methods'
import { PRIVILEGES as P } from '@/entities/privileges/privileges'
import { advancedSidebarItems, type AdvancedSidebarSource } from './advanced-sidebar-items'

// The privilege methods are the real ones: they read `privileges` through `this`, as on the resource.
function source (privileges: string[], overrides: Partial<AdvancedSidebarSource> = {}): AdvancedSidebarSource {
  return {
    id: 7,
    type: 'wordpress',
    plan_settings: { copy_instance_allowed: true, wordpress_mcp_enabled: true },
    cdn_enabled: true,
    service_has_dns_cloudflare: true,
    domain_has_dns_zone: true,
    hasWpCloudServer: () => false,
    isContainer: false,
    ...createInstancePrivilegeMethods('wordpress'),
    ...overrides,
    privileges,
  } as AdvancedSidebarSource
}

/** What the panel offers inside a project (`capabilities.hosting_sections`): the default offers none, so the other items are read alone. */
const OFFERED = ['file-manager', 'domains', 'ftp', 'sftp', 'databases', 'cron', 'containers']
const NONE: string[] = []

function list (instance: AdvancedSidebarSource, base: '/instances' | '/projects' = '/instances', offeredHostingSections: readonly string[] = NONE) {
  return advancedSidebarItems(instance, base, offeredHostingSections)
}
const keys = (items: ReturnType<typeof list>) => items.map(item => item.key)

describe('advancedSidebarItems', () => {
  it('shows only Details without privileges', () => {
    expect(keys(list(source([])))).toEqual(['details'])
  })

  it('lists all 16 WordPress pages in legacy order with every privilege, without env-file', () => {
    const all = [
      P.MANAGE_SECURITY,
      P.MANAGE_SSL,
      P.COPY_INSTANCE,
      P.MANAGE_CLOUDFLARE,
      P.MANAGE_EDGE_CACHE,
      P.MANAGE_CDN,
      P.MANAGE_AUTO_UPDATE,
      P.MANAGE_DEBUG_MODE,
      P.MANAGE_MCP,
      P.MANAGE_GIT,
      P.MANAGE_CONFIG,
      P.MANAGE_WORDPRESS_USERS,
      P.MANAGE_GENERAL_USERS,
      P.MANAGE_THEMES,
      P.VIEW_LOGS,
    ]
    const instance = source(all, { hasWpCloudServer: () => true, cdn_enabled: true })
    expect(keys(list(instance))).toEqual([
      'details',
      'copy-instance',
      'cloudflare',
      'edge-cache',
      'cdn',
      'security',
      'auto-updates',
      'developer-settings',
      'wordpress-mcp',
      'git',
      'wordpress-config',
      'wordpress-users',
      'themes',
      'logs',
    ])
  })

  // The locked Community pages: `upgradeOffered` (`showUpgrade(home)`), right before logs, no privilege needed.
  it('adds the locked DNS Zone and Email Accounts pages before logs only when the upgrade is offered', () => {
    const wordpress = source([P.MANAGE_THEMES, P.VIEW_LOGS])
    expect(keys(advancedSidebarItems(wordpress, '/projects', NONE, false, false))).toEqual(['details', 'themes', 'logs'])

    const items = advancedSidebarItems(wordpress, '/projects', NONE, false, true)
    expect(keys(items)).toEqual(['details', 'themes', 'pro-dns', 'pro-email', 'logs'])
    expect(items[2]).toEqual({
      key: 'pro-dns',
      to: '/projects/7/advanced/pro-dns',
      titleKey: 'proFeature.dns.title',
      titleDefault: 'DNS Zone',
      badge: 'pro',
    })
    expect(items[3]).toEqual({
      key: 'pro-email',
      to: '/projects/7/advanced/pro-email',
      titleKey: 'proFeature.email.title',
      titleDefault: 'Email Accounts',
      badge: 'pro',
    })
    expect(keys(advancedSidebarItems(source([]), '/instances', NONE, false, true))).toEqual(['details', 'pro-dns', 'pro-email'])
  })

  // Copy Project in every edition with the plan flag and the privilege (old `AdvancedPagesSidebar.vue:21-22` of the
  // multi-server app, `:23-26` of app-lite); Community's payload has the flag off.
  it.each([[OFFERED], [NONE]])('shows copy-instance with the plan flag and the privilege, after Details (offered sections: %j)', offered => {
    const items = list(source([P.COPY_INSTANCE]), '/projects', offered)
    expect(keys(items)).toEqual(['details', 'copy-instance'])
    expect(items[1]).toEqual({ key: 'copy-instance', to: '/projects/7/advanced/copy-instance', titleKey: 'heading.instance.advanced.copyInstance.title' })
  })

  it('hides copy-instance without the plan flag or without the privilege', () => {
    expect(keys(list(source([P.COPY_INSTANCE], { plan_settings: { copy_instance_allowed: false } })))).not.toContain('copy-instance')
    expect(keys(list(source([P.COPY_INSTANCE], { plan_settings: null })))).not.toContain('copy-instance')
    expect(keys(list(source([])))).not.toContain('copy-instance')
  })

  it('shows cloudflare only with the privilege, a Cloudflare DNS service and a DNS zone', () => {
    const withAll = [P.MANAGE_CLOUDFLARE]
    expect(keys(list(source(withAll)))).toContain('cloudflare')
    expect(keys(list(source(withAll, { service_has_dns_cloudflare: false })))).not.toContain('cloudflare')
    expect(keys(list(source(withAll, { domain_has_dns_zone: false })))).not.toContain('cloudflare')
    expect(keys(list(source([], { service_has_dns_cloudflare: true, domain_has_dns_zone: true })))).not.toContain('cloudflare')
  })

  it('shows edge-cache only on a WP Cloud server with the privilege', () => {
    expect(keys(list(source([P.MANAGE_EDGE_CACHE], { hasWpCloudServer: () => true })))).toContain('edge-cache')
    expect(keys(list(source([P.MANAGE_EDGE_CACHE])))).not.toContain('edge-cache')
    expect(keys(list(source([], { hasWpCloudServer: () => true })))).not.toContain('edge-cache')
  })

  // Legacy app `AdvancedPagesSidebar.vue:49`: `hasManageReportingPrivilege() && integrations.report_provider_enabled`; v1 reads `google_analytics_enabled` instead.
  it('shows reporting with the privilege and Google Analytics set up, between edge-cache and cdn', () => {
    const all = source([P.MANAGE_REPORTING, P.MANAGE_EDGE_CACHE, P.MANAGE_CDN], { hasWpCloudServer: () => true })
    expect(keys(advancedSidebarItems(all, '/instances', NONE, true))).toEqual(['details', 'edge-cache', 'reporting', 'cdn'])
    expect(keys(advancedSidebarItems(source([P.MANAGE_REPORTING]), '/projects', OFFERED, true))).toContain('reporting')
    expect(keys(advancedSidebarItems(source([P.MANAGE_REPORTING]), '/projects', OFFERED, false))).not.toContain('reporting')
    expect(keys(list(source([P.MANAGE_REPORTING])))).not.toContain('reporting')
    expect(keys(advancedSidebarItems(source([]), '/projects', OFFERED, true))).not.toContain('reporting')
    expect(advancedSidebarItems(source([P.MANAGE_REPORTING]), '/projects', OFFERED, true).find(item => item.key === 'reporting')).toEqual({
      key: 'reporting',
      to: '/projects/7/advanced/reporting',
      titleKey: 'heading.instance.advanced.reporting.title',
    })
  })

  it('shows cdn with the privilege and cdn_enabled, and links it on the resource base (app-lite, D1)', () => {
    expect(keys(list(source([P.MANAGE_CDN])))).toContain('cdn')
    expect(keys(list(source([P.MANAGE_CDN], { cdn_enabled: false })))).not.toContain('cdn')
    expect(keys(list(source([], { cdn_enabled: true })))).not.toContain('cdn')

    const onInstances = list(source([P.MANAGE_CDN]), '/instances')
    expect(onInstances.find(item => item.key === 'cdn')?.to).toBe('/instances/7/advanced/cdn')
    const onProjects = list(source([P.MANAGE_CDN]), '/projects')
    expect(onProjects.find(item => item.key === 'cdn')?.to).toBe('/projects/7/advanced/cdn')
    expect(onProjects.find(item => item.key === 'details')?.to).toBe('/projects/7/advanced/details')
  })

  it('shows developer settings with a debug or maintenance privilege, and a classic PHP project with a PHP one', () => {
    expect(keys(list(source([P.MANAGE_DEBUG_MODE])))).toContain('developer-settings')
    expect(keys(list(source([P.MANAGE_MAINTENANCE_MODE])))).toContain('developer-settings')
    expect(keys(list(source([])))).not.toContain('developer-settings')
  })

  it('offers developer settings to a classic PHP project with a PHP privilege, not for phpMyAdmin alone', () => {
    const classic = { type: 'custom', isContainer: false }
    expect(keys(list(source([P.CHANGE_PHP_VERSION], classic)))).toContain('developer-settings')
    expect(keys(list(source([P.MANAGE_PHP_SETTINGS], classic)))).toContain('developer-settings')
    // phpMyAdmin lives in MySQL Databases, so it no longer opens this page.
    expect(keys(list(source([P.PHPMYADMIN_SSO], classic)))).not.toContain('developer-settings')
  })

  it('hides developer settings on a custom container project and keeps it on a WordPress container', () => {
    const container = { type: 'custom', isContainer: true }
    expect(keys(list(source([P.CHANGE_PHP_VERSION], container)))).not.toContain('developer-settings')
    expect(keys(list(source([P.MANAGE_PHP_SETTINGS], container)))).not.toContain('developer-settings')
    expect(keys(list(source([P.PHPMYADMIN_SSO], container)))).not.toContain('developer-settings')
    expect(keys(list(source([P.MANAGE_DEBUG_MODE], container)))).not.toContain('developer-settings')

    const wordpressContainer = { type: 'wordpress', isContainer: true }
    expect(keys(list(source([P.MANAGE_DEBUG_MODE], wordpressContainer)))).toContain('developer-settings')
    expect(keys(list(source([P.MANAGE_MAINTENANCE_MODE], wordpressContainer)))).toContain('developer-settings')
  })

  it('shows wordpress-mcp with the privilege, the plan flag and a WordPress type (a missing type counts as WordPress)', () => {
    expect(keys(list(source([P.MANAGE_MCP])))).toContain('wordpress-mcp')
    expect(keys(list(source([P.MANAGE_MCP], { plan_settings: { wordpress_mcp_enabled: false } })))).not.toContain('wordpress-mcp')
    expect(keys(list(source([P.MANAGE_MCP], { type: 'custom' })))).not.toContain('wordpress-mcp')
    expect(keys(list(source([P.MANAGE_MCP], { type: undefined })))).toContain('wordpress-mcp')
  })

  it('shows env-file with the privilege on a non-WordPress type', () => {
    const custom = source([P.MANAGE_ENV_FILE], { type: 'custom' })
    expect(keys(list(custom))).toContain('env-file')
    const wordpress = source([P.MANAGE_ENV_FILE])
    expect(keys(list(wordpress))).not.toContain('env-file')
  })

  it('uses the WordPress users privilege for wordpress-users', () => {
    const wpUsers = source([P.MANAGE_WORDPRESS_USERS])
    expect(keys(list(wpUsers))).toContain('wordpress-users')

    const generalUsers = source([P.MANAGE_GENERAL_USERS])
    expect(keys(list(generalUsers))).not.toContain('wordpress-users')
  })

  it('offers the app users to every app that is not WordPress, with the general users privilege', () => {
    const app = (privileges: string[]) => source(privileges, { type: 'custom', ...createInstancePrivilegeMethods('custom') })
    const items = list(app([P.MANAGE_GENERAL_USERS]), '/projects')
    expect(items.find(item => item.key === 'users')).toEqual({
      key: 'users',
      to: '/projects/7/advanced/users',
      titleKey: 'heading.instance.advanced.users.title',
    })
    // Whether the app's user script can manage its users does not hide the page (the page says so); the privilege does.
    expect(keys(list(app([])))).not.toContain('users')
  })

  it('never offers the app users to WordPress, which has its own users page', () => {
    const wordpress = source([P.MANAGE_WORDPRESS_USERS, P.MANAGE_GENERAL_USERS])
    expect(keys(list(wordpress))).not.toContain('users')
    expect(keys(list(wordpress))).toContain('wordpress-users')
  })

  it('shows logs with any of the three log privileges', () => {
    expect(keys(list(source([P.VIEW_LOGS])))).toContain('logs')
    expect(keys(list(source([P.VIEW_PHP_LOGS])))).toContain('logs')
    expect(keys(list(source([P.VIEW_WEBSERVER_LOGS])))).toContain('logs')
    expect(keys(list(source([])))).not.toContain('logs')
  })

  // Legacy app `AdvancedPagesSidebar.vue:69` / `privilegeMethods.js:178-181`: the plan's switch and one card.
  it('shows security with its own privilege and one of its cards, whatever the type', () => {
    expect(keys(list(source([P.MANAGE_SECURITY, P.MANAGE_SSL])))).toContain('security')
    expect(keys(list(source([P.MANAGE_SECURITY, P.MANAGE_SEARCH_ENGINE_INDEXING])))).toContain('security')
    expect(keys(list(source([P.MANAGE_SECURITY, P.MANAGE_SSL], { type: 'custom', ...createInstancePrivilegeMethods('custom') })))).toContain('security')
  })

  it('hides security when the plan switches its privilege off, or no card would show', () => {
    expect(keys(list(source([P.MANAGE_SSL, P.MANAGE_SEARCH_ENGINE_INDEXING])))).not.toContain('security')
    expect(keys(list(source([P.MANAGE_SECURITY])))).not.toContain('security')
    expect(keys(list(source([])))).not.toContain('security')
  })

  // The owner-only cards (site password, project settings) have no privilege check in the API: the owner always reaches them.
  it('shows security to the owner without the security privileges, and not to a non-owner', () => {
    expect(keys(list(source([], { owned: true } as Partial<AdvancedSidebarSource>)))).toContain('security')
    expect(keys(list(source([P.MANAGE_SSL], { owned: true } as Partial<AdvancedSidebarSource>)))).toContain('security')
    expect(keys(list(source([], { owned: false } as Partial<AdvancedSidebarSource>)))).not.toContain('security')
  })

  it('shows auto-updates only with its privilege', () => {
    expect(keys(list(source([P.MANAGE_AUTO_UPDATE])))).toContain('auto-updates')
    expect(keys(list(source([])))).not.toContain('auto-updates')
  })

  it('shows git only with its privilege', () => {
    expect(keys(list(source([P.MANAGE_GIT])))).toContain('git')
    expect(keys(list(source([])))).not.toContain('git')
  })

  it('shows themes only with its privilege', () => {
    expect(keys(list(source([P.MANAGE_THEMES])))).toContain('themes')
    expect(keys(list(source([])))).not.toContain('themes')
  })

  it('shows wordpress-config only with its privilege', () => {
    expect(keys(list(source([P.MANAGE_CONFIG])))).toContain('wordpress-config')
    expect(keys(list(source([])))).not.toContain('wordpress-config')
  })

  it('builds the links on the resource base and keeps the legacy title keys', () => {
    const items = list(source([P.MANAGE_THEMES, P.MANAGE_GIT]), '/projects')
    expect(items.find(item => item.key === 'git')).toEqual({
      key: 'git',
      to: '/projects/7/advanced/git',
      titleKey: 'heading.instance.advanced.git.title',
    })
    expect(items.find(item => item.key === 'themes')?.titleKey).toBe('heading.instance.advanced.theme.title')
    expect(items.find(item => item.key === 'edge-cache')).toBeUndefined()
  })
})

describe('advancedSidebarItems (hosting items the panel offers)', () => {
  it('puts ftp between themes and logs with the privilege (desktop and tabs)', () => {
    const items = list(source([P.MANAGE_FTP, P.MANAGE_THEMES, P.VIEW_LOGS]), '/projects', OFFERED)
    const listed = keys(items)
    expect(listed.indexOf('ftp')).toBe(listed.indexOf('themes') + 1)
    expect(listed.indexOf('logs')).toBe(listed.indexOf('ftp') + 1)
    expect(items.find(item => item.key === 'ftp')).toEqual({
      key: 'ftp',
      to: '/projects/7/advanced/ftp',
      titleKey: 'heading.hosting.ftp.title',
    })
  })

  it('puts databases right after ftp and before logs with the MySQL privilege (desktop and tabs)', () => {
    const instance = source([P.MANAGE_FTP, P.MANAGE_MYSQL, P.VIEW_LOGS])
    const items = list(instance, '/projects', OFFERED)
    const listed = keys(items)
    expect(listed.indexOf('databases')).toBe(listed.indexOf('ftp') + 1)
    expect(listed.indexOf('logs')).toBe(listed.indexOf('databases') + 1)
    expect(items.find(item => item.key === 'databases')).toEqual({
      key: 'databases',
      to: '/projects/7/advanced/databases',
      titleKey: 'heading.hosting.databases.title',
    })
  })

  it('shows databases with the phpMyAdmin SSO privilege alone', () => {
    expect(keys(list(source([P.PHPMYADMIN_SSO]), '/projects', OFFERED))).toContain('databases')
  })

  it('has no databases where the panel does not offer it or without a MySQL privilege', () => {
    expect(keys(list(source([P.MANAGE_MYSQL, P.PHPMYADMIN_SSO]), '/projects', NONE))).not.toContain('databases')
    expect(keys(list(source([]), '/projects', OFFERED))).not.toContain('databases')
  })

  it('has no ftp where the panel does not offer it or without the privilege', () => {
    expect(keys(list(source([P.MANAGE_FTP]), '/projects', NONE))).not.toContain('ftp')
    expect(keys(list(source([]), '/projects', OFFERED))).not.toContain('ftp')
  })

  it('puts file-manager first of the hosting sections, before ftp, between themes and logs (desktop and tabs)', () => {
    const items = list(source([P.MANAGE_FILE_MANAGER, P.MANAGE_FTP, P.MANAGE_THEMES, P.VIEW_LOGS]), '/projects', OFFERED)
    const listed = keys(items)
    expect(listed.indexOf('file-manager')).toBe(listed.indexOf('themes') + 1)
    expect(listed.indexOf('ftp')).toBe(listed.indexOf('file-manager') + 1)
    expect(items.find(item => item.key === 'file-manager')).toEqual({
      key: 'file-manager',
      to: '/projects/7/advanced/file-manager',
      titleKey: 'heading.hosting.fileManager.title',
    })
  })

  it('has no file-manager where the panel does not offer it or without the privilege', () => {
    expect(keys(list(source([P.MANAGE_FILE_MANAGER]), '/projects', NONE))).not.toContain('file-manager')
    expect(keys(list(source([]), '/projects', OFFERED))).not.toContain('file-manager')
  })

  it('puts cron after ftp and before logs with the privilege (desktop and tabs)', () => {
    const instance = source([P.MANAGE_FTP, P.MANAGE_CRON, P.VIEW_LOGS])
    const items = list(instance, '/projects', OFFERED)
    const listed = keys(items)
    expect(listed.indexOf('cron')).toBe(listed.indexOf('ftp') + 1)
    expect(listed.indexOf('logs')).toBe(listed.indexOf('cron') + 1)
    expect(items.find(item => item.key === 'cron')).toEqual({
      key: 'cron',
      to: '/projects/7/advanced/cron',
      titleKey: 'heading.hosting.cron.title',
    })
  })

  it('has no cron where the panel does not offer it or without the privilege', () => {
    expect(keys(list(source([P.MANAGE_CRON]), '/projects', NONE))).not.toContain('cron')
    expect(keys(list(source([]), '/projects', OFFERED))).not.toContain('cron')
  })

  it('puts ftp, then sftp between themes and logs with both privileges (desktop and tabs)', () => {
    const instance = source([P.MANAGE_FTP, P.MANAGE_SFTP, P.MANAGE_THEMES, P.VIEW_LOGS])
    const items = list(instance, '/projects', OFFERED)
    const listed = keys(items)
    expect(listed.indexOf('ftp')).toBe(listed.indexOf('themes') + 1)
    expect(listed.indexOf('sftp')).toBe(listed.indexOf('ftp') + 1)
    expect(listed.indexOf('logs')).toBe(listed.indexOf('sftp') + 1)
    expect(items.find(item => item.key === 'sftp')).toEqual({
      key: 'sftp',
      to: '/projects/7/advanced/sftp',
      titleKey: 'heading.hosting.sftp.title',
    })
  })

  it('names the sftp page SSH, as the page itself, when the plan allows SSH access', () => {
    const instance = source([P.MANAGE_SFTP], { plan_settings: { allow_user_enable_ssh_access: true } })
    expect(list(instance, '/projects', OFFERED).find(item => item.key === 'sftp')?.titleKey).toBe('heading.hosting.ssh.title')
  })

  it('has no sftp without manage_sftp', () => {
    const instance = source([P.MANAGE_FTP, P.MANAGE_THEMES])
    expect(keys(list(instance, '/projects', OFFERED))).not.toContain('sftp')
  })

  it('puts domains between themes and ftp with the privilege', () => {
    const instance = source([P.MANAGE_DOMAINS, P.MANAGE_FTP, P.MANAGE_THEMES, P.VIEW_LOGS])
    const items = list(instance, '/projects', OFFERED)
    const listed = keys(items)
    expect(listed.indexOf('domains')).toBe(listed.indexOf('themes') + 1)
    expect(listed.indexOf('ftp')).toBe(listed.indexOf('domains') + 1)
    expect(listed.indexOf('logs')).toBe(listed.indexOf('ftp') + 1)
    expect(items.find(item => item.key === 'domains')).toEqual({
      key: 'domains',
      to: '/projects/7/advanced/domains',
      titleKey: 'heading.hosting.domains.title',
    })
  })

  it('has no domains where the panel does not offer it or without the privilege', () => {
    expect(keys(list(source([P.MANAGE_DOMAINS]), '/projects', NONE))).not.toContain('domains')
    expect(keys(list(source([]), '/projects', OFFERED))).not.toContain('domains')
  })

  it('puts containers after ftp and before logs with the privilege and isContainer', () => {
    const instance = source([P.MANAGE_FTP, P.MANAGE_CONTAINERS, P.MANAGE_THEMES, P.VIEW_LOGS], { isContainer: true })
    const items = list(instance, '/projects', OFFERED)
    const listed = keys(items)
    expect(listed.slice(listed.indexOf('themes'))).toEqual(['themes', 'ftp', 'containers', 'logs'])
    expect(items.find(item => item.key === 'containers')).toEqual({
      key: 'containers',
      to: '/projects/7/advanced/containers',
      titleKey: 'heading.hosting.containers.title',
    })
  })

  it('has no containers without isContainer, without the privilege or where the panel does not offer it', () => {
    expect(keys(list(source([P.MANAGE_CONTAINERS]), '/projects', OFFERED))).not.toContain('containers')
    expect(keys(list(source([], { isContainer: true }), '/projects', OFFERED))).not.toContain('containers')
    expect(keys(list(source([P.MANAGE_CONTAINERS], { isContainer: true }), '/projects', NONE))).not.toContain('containers')
  })
})
