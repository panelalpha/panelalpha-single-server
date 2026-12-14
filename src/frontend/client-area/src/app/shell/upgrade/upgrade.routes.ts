import type { RouteRecordRaw } from 'vue-router'
import { requestUpgradeModal } from './upgrade-request'

// Community: "Upgrade" is a modal of the shell (navbar button, user menu), not a page. A direct `/upgrade` opens it over the projects
// instead of the not-found page. A guest signs in first (`?redirect=/upgrade`); a panel without `upgrade` in `/home` (paid editions)
// goes to / (`setup-guard.ts`).
export const upgradeRoutes: RouteRecordRaw[] = [
  {
    path: '/upgrade',
    name: 'upgrade',
    // Never rendered: `beforeEnter` leads to /.
    component: { render: () => null },
    meta: { requiresAuth: true, displayNavbar: true, capability: 'upgrade' },
    beforeEnter: () => {
      requestUpgradeModal()
      return { path: '/' }
    },
  },
]
