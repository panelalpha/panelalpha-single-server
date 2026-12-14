import type { RouteRecordRaw } from 'vue-router'

export const servicesRoutes: RouteRecordRaw[] = [
  {
    path: '/services',
    name: 'services',
    component: () => import('@/views/account/services/ServicesView.vue'),
    // My Plans: where the panel offers it (`services_page`), else `/` (`setup-guard.ts`).
    meta: { requiresAuth: true, displayNavbar: true, title: 'services', capability: 'services_page' },
  },
]
