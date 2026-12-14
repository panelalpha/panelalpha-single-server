import type { RouteLocationNormalized, RouteLocationRaw, RouteRecordRaw } from 'vue-router'

// The frame is the parent and each child has an absolute path. `general`, `backups`, `statistics` (`monitoring` redirects to it)
// and `plugins` are registered, and `advanced` is a sub-frame with its `details`,
// `security`, `cloudflare`, `edge-cache`, `reporting`, `cdn`, `copy-instance`, `env-file` and `developer-settings`, `auto-updates`
// and `wordpress-mcp` and `domains` (hidden by the redirect of the Advanced frame) and `ftp` (the section is hidden by the redirect of the Advanced frame) and `file-manager` (same) and `cron` (the same) and `databases` (same), `sftp` and `containers` (same redirect) children and a redirect
// to `details`, `pro-dns` and `pro-email` (locked Community teasers, hidden by the redirect of the Advanced frame), `logs`, `wordpress-config`, `wordpress-users` (no route guard) and `users` (app-lite only). Later slices
// add their children here, as the hosting slices do in `hosting.routes.ts`.

// A non-numeric id goes to the 404 page, under its own address (a bare `{ name: 'error' }` would rewrite the address bar to `/`). A paid
// panel's signed-in user goes on from there to My Projects (`unknown-address-guard.ts`).
// The frame's own redirect to `general` ran first: the address typed is `redirectedFrom`.
function requireNumericId (to: Pick<RouteLocationNormalized, 'params' | 'path' | 'query' | 'hash' | 'redirectedFrom'>): true | RouteLocationRaw {
  if (Number(to.params.id)) {
    return true
  }
  const typed = to.redirectedFrom ?? to
  return {
    name: 'error',
    params: { pathMatch: typed.path.split('/').filter(segment => segment !== '') },
    query: typed.query,
    hash: typed.hash,
    replace: true,
  }
}

function resourceFrame (segment: 'instances' | 'projects', name: 'instance' | 'project'): RouteRecordRaw {
  return {
    path: `/${segment}/:id`,
    name,
    props: true,
    component: () => import('@/views/projects/project/InstanceView.vue'),
    redirect: to => `/${segment}/${String(to.params.id)}/general`,
    // `hideFloatingButton` for every project page: at 375 px the mobile Add Project button covers the pages' own actions
    // (Add Domain, Add Account, Download database). Children inherit the frame's meta.
    meta: { requiresAuth: true, displayNavbar: true, instancePage: true, hideFloatingButton: true },
    beforeEnter: requireNumericId,
    children: [
      {
        path: `/${segment}/:id/general`,
        name: `${name}-general`,
        component: () => import('@/views/projects/project/general/GeneralView.vue'),
        meta: { title: 'general-information' },
      },
      {
        path: `/${segment}/:id/backups`,
        name: `${name}-backups`,
        component: () => import('@/views/projects/project/backups/BackupsView.vue'),
        meta: { title: 'backups' },
      },
      {
        path: `/${segment}/:id/statistics`,
        name: `${name}-statistics`,
        component: () => import('@/views/projects/project/monitoring/MonitoringView.vue'),
        meta: { title: 'statistics' },
      },
      {
        // The old address of the Statistics tab keeps working: same id, query and hash.
        path: `/${segment}/:id/monitoring`,
        name: `${name}-monitoring-legacy`,
        redirect: to => ({ path: `/${segment}/${String(to.params.id)}/statistics`, query: to.query, hash: to.hash }),
      },
      {
        path: `/${segment}/:id/plugins`,
        name: `${name}-plugins`,
        component: () => import('@/views/projects/project/plugins/PluginsView.vue'),
        meta: { title: 'plugins' },
      },
      {
        path: `/${segment}/:id/advanced`,
        name: `${name}-advanced`,
        component: () => import('@/views/projects/project/advanced/AdvancedView.vue'),
        redirect: to => `/${segment}/${String(to.params.id)}/advanced/details`,
        children: [
          {
            path: `/${segment}/:id/advanced/details`,
            name: `${name}-details`,
            component: () => import('@/views/projects/project/advanced/details/DetailsView.vue'),
            meta: { title: 'details' },
          },
          {
            path: `/${segment}/:id/advanced/security`,
            name: `${name}-security`,
            component: () => import('@/views/projects/project/advanced/security/SecurityView.vue'),
            meta: { title: 'security' },
          },
          {
            path: `/${segment}/:id/advanced/cloudflare`,
            name: `${name}-cloudflare`,
            component: () => import('@/views/projects/project/advanced/cloudflare/CloudflareView.vue'),
            meta: { title: 'cloudflare' },
          },
          {
            path: `/${segment}/:id/advanced/edge-cache`,
            name: `${name}-edge-cache`,
            component: () => import('@/views/projects/project/advanced/edge-cache/EdgeCacheView.vue'),
            meta: { title: 'edge-cache' },
          },
          {
            path: `/${segment}/:id/advanced/reporting`,
            name: `${name}-reporting`,
            component: () => import('@/views/projects/project/advanced/reporting/ReportingView.vue'),
            meta: { title: 'reporting' },
          },
          {
            path: `/${segment}/:id/advanced/cdn`,
            name: `${name}-cdn`,
            component: () => import('@/views/projects/project/advanced/cdn/CdnView.vue'),
            meta: { title: 'cdn' },
          },
          {
            path: `/${segment}/:id/advanced/pro-dns`,
            name: `${name}-pro-dns`,
            component: () => import('@/views/projects/project/advanced/pro-locked/ProLockedView.vue'),
            props: { feature: 'dns' },
            meta: { title: 'pro-dns' },
          },
          {
            path: `/${segment}/:id/advanced/pro-email`,
            name: `${name}-pro-email`,
            component: () => import('@/views/projects/project/advanced/pro-locked/ProLockedView.vue'),
            props: { feature: 'email' },
            meta: { title: 'pro-email' },
          },
          {
            path: `/${segment}/:id/advanced/logs`,
            name: `${name}-logs`,
            component: () => import('@/views/projects/project/advanced/logs/LogsView.vue'),
            meta: { title: 'logs' },
          },
          {
            path: `/${segment}/:id/advanced/wordpress-config`,
            name: `${name}-wordpress-config`,
            component: () => import('@/views/projects/project/advanced/wordpress-config/WordpressConfigView.vue'),
            meta: { title: 'wordpress-config' },
          },
          {
            path: `/${segment}/:id/advanced/wordpress-users`,
            name: `${name}-wordpress-users`,
            component: () => import('@/views/projects/project/advanced/wordpress-users/WordpressUsersView.vue'),
            meta: { title: 'users' },
          },
          {
            path: `/${segment}/:id/advanced/git`,
            name: `${name}-git`,
            component: () => import('@/views/projects/project/advanced/git/GitView.vue'),
            meta: { title: 'git' },
          },
          {
            path: `/${segment}/:id/advanced/copy-instance`,
            name: `${name}-copy-instance`,
            component: () => import('@/views/projects/project/advanced/copy-instance/CopyInstanceView.vue'),
            meta: { title: 'copy-instance' },
          },
          {
            path: `/${segment}/:id/advanced/users`,
            name: `${name}-users`,
            component: () => import('@/views/projects/project/advanced/users/UsersView.vue'),
            meta: { title: 'users' },
          },
          {
            path: `/${segment}/:id/advanced/themes`,
            name: `${name}-themes`,
            component: () => import('@/views/projects/project/advanced/themes/ThemesView.vue'),
            meta: { title: 'themes' },
          },
          {
            path: `/${segment}/:id/advanced/env-file`,
            name: `${name}-env-file`,
            component: () => import('@/views/projects/project/advanced/env-file/EnvFileView.vue'),
            meta: { title: 'env-file' },
          },
          {
            path: `/${segment}/:id/advanced/developer-settings`,
            name: `${name}-developer-settings`,
            component: () => import('@/views/projects/project/advanced/developer-settings/DeveloperSettingsView.vue'),
            meta: { title: 'developer-settings' },
          },
          {
            path: `/${segment}/:id/advanced/auto-updates`,
            name: `${name}-auto-updates`,
            component: () => import('@/views/projects/project/advanced/auto-updates/AutoUpdatesView.vue'),
            meta: { title: 'auto-updates' },
          },
          {
            path: `/${segment}/:id/advanced/wordpress-mcp`,
            name: `${name}-wordpress-mcp`,
            component: () => import('@/views/projects/project/advanced/wordpress-mcp/WordpressMcpView.vue'),
            meta: { title: 'wordpress-mcp' },
          },
          {
            path: `/${segment}/:id/advanced/domains`,
            name: `${name}-domains`,
            component: () => import('@/views/projects/project/advanced/domains/AdvancedDomainsView.vue'),
            meta: { title: 'advanced-domains', advancedHostingSection: 'domains' },
          },
          {
            path: `/${segment}/:id/advanced/ftp`,
            name: `${name}-ftp`,
            component: () => import('@/views/projects/project/advanced/ftp/AdvancedFtpView.vue'),
            meta: { title: 'advanced-ftp', advancedHostingSection: 'ftp' },
          },
          {
            path: `/${segment}/:id/advanced/file-manager`,
            name: `${name}-file-manager`,
            component: () => import('@/views/projects/project/advanced/file-manager/AdvancedFileManagerView.vue'),
            // No mobile Add Project button: at 375 px it would sit on the file manager's own navbar (Refresh / New file /
            // New folder), so a tap on "New folder" would open the Add Project flow instead.
            meta: { title: 'advanced-file-manager', advancedHostingSection: 'file-manager', hideFloatingButton: true },
          },
          {
            path: `/${segment}/:id/advanced/cron`,
            name: `${name}-cron`,
            component: () => import('@/views/projects/project/advanced/cron/AdvancedCronView.vue'),
            meta: { title: 'advanced-cron', advancedHostingSection: 'cron' },
          },
          {
            path: `/${segment}/:id/advanced/databases`,
            name: `${name}-databases`,
            component: () => import('@/views/projects/project/advanced/databases/AdvancedDatabasesView.vue'),
            meta: { title: 'advanced-databases', advancedHostingSection: 'databases' },
          },
          {
            path: `/${segment}/:id/advanced/sftp`,
            name: `${name}-sftp`,
            component: () => import('@/views/projects/project/advanced/sftp/AdvancedSftpView.vue'),
            meta: { title: 'advanced-sftp', advancedHostingSection: 'sftp' },
          },
          {
            path: `/${segment}/:id/advanced/containers`,
            name: `${name}-containers`,
            component: () => import('@/views/projects/project/advanced/containers/AdvancedContainersView.vue'),
            meta: { title: 'advanced-containers', advancedHostingSection: 'containers' },
          },
        ],
      },
    ],
  }
}

export const instanceRoutes: RouteRecordRaw[] = [
  resourceFrame('instances', 'instance'),
  resourceFrame('projects', 'project'),
]
