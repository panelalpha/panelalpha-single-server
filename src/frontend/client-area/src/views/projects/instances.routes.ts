import type { RouteRecordRaw } from 'vue-router'
import { createProjectRoutes } from '@/views/projects/create-project-entry'

// One loader for both records, so the list is a single chunk (the same pattern as `wizard.routes.ts`).
const InstancesView = () => import('@/views/projects/InstancesView.vue')

// Dual registration as in app-lite: both paths render the same
// list and neither redirects to the other. Under single server `/` leads to `/projects` (`root-redirect.ts`).
//
// No mobile Add Project button on either: at 375 px it would float over the first project
// card's WP Admin button, so a tap on that button would start the Add Project flow. The page adds a project from its title
// row instead (`instances-add-project`), which the button covered nowhere.
export const instancesRoutes: RouteRecordRaw[] = [
  {
    path: '/instances',
    name: 'instances',
    component: InstancesView,
    meta: { requiresAuth: true, displayNavbar: true, hideFloatingButton: true, title: 'instances' },
  },
  {
    path: '/projects',
    name: 'projects',
    component: InstancesView,
    meta: { requiresAuth: true, displayNavbar: true, hideFloatingButton: true, title: 'projects' },
  },
  // `/projects/new`: the create flow over the list, not project "new" (a static path outranks `/projects/:id`).
  ...createProjectRoutes,
]
