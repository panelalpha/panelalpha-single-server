import type { AdvancedResourceBase } from './advanced-resource-base'
import type { ProPlan } from '@/shared/pro-features/pro-features'
import type { InstanceResource } from '@/entities/project/instance-resource'
import { sftpPageType } from '@/entities/hosting-account/hosting-sidebar-items'
import { isContainerProject } from '@/entities/project/container-project'
import { PRO_FEATURES } from '@/shared/pro-features/pro-features'
import { ADVANCED_HOSTING_SECTIONS, type AdvancedHostingSource } from './hosting-context/advanced-hosting-sections'

// The desktop list and the tabs below `lgAndDown`.
// Both lists use the same conditions, so one list serves the desktop sidebar and the tabs.
// `titleKey` is a legacy i18n key.

export interface AdvancedSidebarItem {
  key: string
  to: string
  titleKey: string
  /** The English text of `titleKey`, for the keys that have no panel text yet (`t(key, { defaultValue })`). */
  titleDefault?: string
  /** A PRO badge next to the title (the locked Community pages). */
  badge?: ProPlan
}

/** What the sidebar reads from the instance: the plan, the DNS/CDN fields and the privilege and server checks. */
export type AdvancedSidebarSource = Pick<
  InstanceResource,
  | 'id'
  | 'type'
  | 'plan_settings'
  | 'cdn_enabled'
  | 'service_has_dns_cloudflare'
  | 'domain_has_dns_zone'
  | 'hasWpCloudServer'
  | 'hasCopyInstancePrivilege'
  | 'hasManageCloudflarePrivilege'
  | 'hasManageEdgeCachePrivilege'
  | 'hasManageReportingPrivilege'
  | 'hasManageCdnPrivilege'
  | 'hasSecuritySectionPrivilege'
  | 'isOwner'
  | 'hasManageAutoUpdatePrivilege'
  | 'hasManageDebugModePrivilege'
  | 'hasManageMaintenanceModePrivilege'
  | 'hasManageMcpPrivilege'
  | 'hasManageGitPrivilege'
  | 'hasManageEnvFilePrivilege'
  | 'hasManageConfigPrivilege'
  | 'hasManageWordpressUsersPrivilege'
  | 'hasManageGeneralUsersPrivilege'
  | 'hasManageThemesPrivilege'
  | 'hasChangePhpVersionPrivilege'
  | 'hasManagePhpSettingsPrivilege'
  | 'hasViewLogsPrivilege'
  | 'hasViewPhpLogsPrivilege'
  | 'hasViewWebserverLogsPrivilege'
> & AdvancedHostingSource

const title = (segment: string): string => `heading.instance.advanced.${segment}.title`

/**
 * The Advanced pages the instance offers. `offeredHostingSections`: the hosting sections the panel offers inside a project
 * (`capabilities.hosting_sections`); the instance's privileges decide each.
 */
export function advancedSidebarItems (
  instance: AdvancedSidebarSource,
  resourceBase: AdvancedResourceBase,
  offeredHostingSections: readonly string[],
  // `home.app.integrations.google_analytics_enabled`: Google Analytics is set up (Statistics and the analytics cards keep `report_provider_enabled`).
  googleAnalyticsEnabled = false,
  // `showUpgrade(home)`: the Community panel offers the locked DNS Zone and Email Accounts pages.
  upgradeOffered = false,
): AdvancedSidebarItem[] {
  const base = `${resourceBase}/${instance.id}/advanced`
  const plan = instance.plan_settings
  const items: AdvancedSidebarItem[] = []

  const add = (key: string, titleKey: string, shown: boolean, to = `${base}/${key}`): void => {
    if (shown) {
      items.push({ key, to, titleKey })
    }
  }

  add('details', 'heading.instance.advanced.siteDetails.title', true)
  // Copy Project wherever the plan allows it and the user may (`plan_settings.copy_instance_allowed` of the project).
  add(
    'copy-instance',
    title('copyInstance'),
    !!plan?.copy_instance_allowed && instance.hasCopyInstancePrivilege(),
  )
  add(
    'cloudflare',
    title('cloudflare'),
    instance.hasManageCloudflarePrivilege() && !!instance.service_has_dns_cloudflare && !!instance.domain_has_dns_zone,
  )
  add('edge-cache', title('edge-cache'), instance.hasWpCloudServer() && instance.hasManageEdgeCachePrivilege())
  // Legacy app (`AdvancedPagesSidebar.vue:49`): the report provider's tag switch, with the privilege and Google Analytics set up (`google_analytics_enabled`).
  add('reporting', title('reporting'), googleAnalyticsEnabled && instance.hasManageReportingPrivilege())
  // Link as in app-lite: `${base}/cdn`, like the other items.
  // Differs from legacy app, which linked to `/instances`.
  add('cdn', title('cdn'), instance.hasManageCdnPrivilege() && !!instance.cdn_enabled)
  // Legacy app (`AdvancedPagesSidebar.vue:69`): hidden when the plan switches `wordpress.manage_security` off or no card would show.
  // The owner always sees it: the owner-only cards (site password, project settings) have no privilege check in the API.
  add('security', title('security'), instance.hasSecuritySectionPrivilege() || instance.isOwner())
  add('auto-updates', title('autoUpdates'), instance.hasManageAutoUpdatePrivilege())
  // The same condition on the desktop list and the tabs.
  // A classic project keeps the PHP cards of that page; a WordPress container shows the WordPress modes. A custom container project
  // has nothing there (its PHP comes from its own image), so the entry is hidden. phpMyAdmin lives in MySQL Databases.
  const phpHosting = !instance.isContainer && (instance.hasChangePhpVersionPrivilege() || instance.hasManagePhpSettingsPrivilege())
  add(
    'developer-settings',
    title('developer'),
    !isContainerProject(instance) && (phpHosting || instance.hasManageDebugModePrivilege() || instance.hasManageMaintenanceModePrivilege()),
  )
  add(
    'wordpress-mcp',
    title('wordpressMcp'),
    instance.hasManageMcpPrivilege() && !!plan?.wordpress_mcp_enabled && (instance.type || 'wordpress') === 'wordpress',
  )
  add('git', title('git'), instance.hasManageGitPrivilege())
  add('env-file', title('envFile'), instance.hasManageEnvFilePrivilege() && instance.type !== 'wordpress')
  add('wordpress-config', title('wordpressConfig'), instance.hasManageConfigPrivilege())
  // The same condition on the desktop list and the tabs.
  add('wordpress-users', title('users'), instance.hasManageWordpressUsersPrivilege())
  // The app's own users (the Engine's `app/users*`, through the app's user script): every app that is not WordPress, with the general
  // users privilege, as the old single-server panel offered them. The page says so when the app's user script cannot manage its users
  // (no `supports_admin_sso`, the Engine's `users:sso` capability), see `UsersView.vue`.
  add('users', title('users'), (instance.type || 'wordpress') !== 'wordpress' && instance.hasManageGeneralUsersPrivilege())
  add('themes', title('theme'), instance.hasManageThemesPrivilege())
  // Hosting sections, between themes and logs, same on both variants.
  const sftpTitleKey = `heading.hosting.${sftpPageType({ plan_settings: plan ?? {} })}.title`
  for (const section of ADVANCED_HOSTING_SECTIONS) {
    const titleKey = section.key === 'sftp' ? sftpTitleKey : section.titleKey
    add(section.key, titleKey, offeredHostingSections.includes(section.key) && section.visible(instance), `${base}/${section.path}`)
  }
  // Locked Pro pages (Community only): no privilege, project type or hosting section decides them.
  if (upgradeOffered) {
    for (const [key, feature] of [['pro-dns', PRO_FEATURES.dns], ['pro-email', PRO_FEATURES.email]] as const) {
      items.push({ key, to: `${base}/${key}`, titleKey: feature.titleKey, titleDefault: feature.defaults[feature.titleKey], badge: feature.plan })
    }
  }
  add(
    'logs',
    title('logs'),
    instance.hasViewLogsPrivilege() || instance.hasViewPhpLogsPrivilege() || instance.hasViewWebserverLogsPrivilege(),
  )

  return items
}
