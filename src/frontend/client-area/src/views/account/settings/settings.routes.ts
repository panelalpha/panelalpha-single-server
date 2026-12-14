import type { RouteRecordRaw } from 'vue-router'
import { ACCOUNT_API_DOCS_ROUTE, accountApiLocation } from '@/views/account/api-access/api-access.routes'

// The panel's own Settings: `meta.capability` leads to `/` where `/home` offers no Settings tab (`settings`).
// `/hub-connected` belongs to the wizard. No mobile Add Project button: the panel's settings have no use for it, as My Account.
// The API keys were a Settings tab: its old address (`?tab=api`, `?tokens=` a token list) and its REST reference lead to My Account's
// API tab and the reference linked from it.
export const settingsRoutes: RouteRecordRaw[] = [
  {
    path: '/settings',
    name: 'settings',
    meta: { requiresAuth: true, displayNavbar: true, hideFloatingButton: true, capability: 'settings', title: 'settings' },
    component: () => import('@/views/account/settings/SettingsView.vue'),
    // The backup key was a tab of its own: it is a row of Backups now. The API keys are My Account's API tab.
    beforeEnter: to => {
      if (to.query.tab === 'api') {
        return accountApiLocation(to.query.tokens)
      }
      return to.query.tab === 'backup-key' ? { path: to.path, query: { ...to.query, tab: 'backups' }, hash: to.hash, replace: true } : true
    },
  },
  {
    path: '/settings/api/docs',
    redirect: { name: ACCOUNT_API_DOCS_ROUTE },
  },
]
