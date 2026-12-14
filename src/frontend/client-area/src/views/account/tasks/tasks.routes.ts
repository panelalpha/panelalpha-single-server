import type { RouteRecordRaw } from 'vue-router'

// The Tasks page: `meta.capability` leads to `/` where `/home` does not offer it (`tasks_page`).
export const tasksRoutes: RouteRecordRaw[] = [
  {
    path: '/tasks',
    name: 'Tasks',
    component: () => import('@/views/account/tasks/TasksView.vue'),
    meta: { requiresAuth: true, displayNavbar: true, capability: 'tasks_page', title: 'tasks' },
  },
]
