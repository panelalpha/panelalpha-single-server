import type { Translate } from '@/shared/i18n/translate'
import { PRIVILEGES } from './privileges'

// The privilege list of the share dialog: app-lite's keys, in its order, in every edition. The v1 backend grants one
// set in every edition, Multi included (`Privileges::ALL`, client-area `src/Access/Privileges.php`): it has app-lite's `redeploy`,
// `manage_users`, `manage_env_file`, `manage_proxy_routing` and `manage_containers`, and leaves out the old app's `manage_cdn`
// (no Engine API). `privileges.ts` still holds the union of the two old sets.
// Also left out: `MANAGE_EDGE_CACHE` (no v1 project has an Edge Cache page) and `CONTROL_PANEL_SSO` (the backend's
// `Privileges::ENGINE_UNSUPPORTED` never grants Control Panel SSO), so the dialog must not offer them.

const LITE_KEYS: Array<keyof typeof PRIVILEGES> = [
  'MANAGE_LABELS',
  'REFRESH_THUMBNAIL',
  'CHANGE_DOMAIN',
  'CREATE_STAGING',
  'PUSH_TO_LIVE',
  'PUSH_TO_STAGING',
  'VIEW_LOGS',
  'VIEW_PHP_LOGS',
  'VIEW_WEBSERVER_LOGS',
  'VIEW_REPORTS',
  'MANAGE_REPORTING',
  'DELETE_INSTANCE',
  'COPY_INSTANCE',
  'MANAGE_SHARED_ACCESS',
  'PREVIEW_INSTANCE',
  'COLLABORATION',
  'MANAGE_GIT',
  'MANAGE_LIMITS',
  'REDEPLOY',
  'MANAGE_GENERAL_USERS',
  'CREATE_SSO_LINK',
  'WORDPRESS_UPDATE',
  'MANAGE_AUTO_UPDATE',
  'MANAGE_BACKUPS',
  'MANAGE_AUTO_BACKUP',
  'UPDATE_SITE_NAME',
  'CLEAR_CACHE',
  'MANAGE_MAINTENANCE_MODE',
  'MANAGE_DEBUG_MODE',
  'MANAGE_THEMES',
  'MANAGE_PLUGINS',
  'MANAGE_CONFIG',
  'MANAGE_WORDPRESS_USERS',
  'MANAGE_SEARCH_ENGINE_INDEXING',
  'MANAGE_SECURITY',
  'WORDPRESS_VIEW_LOGS',
  'MANAGE_CLOUDFLARE',
  'MANAGE_MCP',
  'MANAGE_EMAIL',
  'MANAGE_DNS',
  'MANAGE_DOMAINS',
  'MANAGE_SSL',
  'MANAGE_FTP',
  'MANAGE_SFTP',
  'MANAGE_MYSQL',
  'MANAGE_CRON',
  'MANAGE_FILE_MANAGER',
  'MANAGE_ENV_FILE',
  'PHPMYADMIN_SSO',
  'CHANGE_PHP_VERSION',
  'MANAGE_PHP_SETTINGS',
  'MANAGE_PROXY_ROUTING',
  'MANAGE_CONTAINERS',
]

export interface PrivilegeItem {
  key: string
  group: 'general' | 'wordpress' | 'hosting'
  text: string
}

export interface PrivilegeGroup {
  key: PrivilegeItem['group']
  text: string
  description?: string
}

/** `listPrivileges(i18next)`: the group is read from the key prefix, the text from `privileges.list.<key>`. */
export function listPrivileges (t: Translate): PrivilegeItem[] {
  return LITE_KEYS.map(name => {
    const key: string = PRIVILEGES[name]
    let group: PrivilegeItem['group'] = 'general'
    if (key.startsWith('hosting.')) {
      group = 'hosting'
    } else if (key.startsWith('wordpress.')) {
      group = 'wordpress'
    }
    return { key, group, text: t(`privileges.list.${key}`) }
  })
}

/**
 * Drops the WordPress items when the project is not WordPress, except the keys the user already has saved (so a saved
 * privilege stays visible and can be removed). Keeps the order. A saved key that is not in the list adds nothing.
 */
export function visiblePrivileges (list: PrivilegeItem[], showWordpress: boolean, saved: readonly string[] = []): PrivilegeItem[] {
  if (showWordpress) {
    return list
  }
  return list.filter(item => item.group !== 'wordpress' || saved.includes(item.key))
}

/** `listPrivilegesGroup(i18next)`. */
export function listPrivilegesGroup (t: Translate): PrivilegeGroup[] {
  return [
    { key: 'general', text: t('privileges.group.general') },
    { key: 'wordpress', text: t('privileges.group.wordpress') },
    { key: 'hosting', text: t('privileges.group.hosting.title'), description: t('privileges.group.hosting.description') },
  ]
}
