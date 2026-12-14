import type { RouteRecordRaw } from 'vue-router'
import { emit } from '@/shared/events/app-events'
import { useSessionStore } from '@/shared/session/session.store'

/**
 * Opens the create flow the way the navbar's Add New does (`AddNewInstanceButton.vue`): the services of the cached `/home` first, then
 * `start-installation-process`, which the onboarding listens to from `App.vue` setup. A failed `/home` starts nothing, as there.
 */
export async function startCreateProject (): Promise<void> {
  try {
    await useSessionStore().refreshServices()
  } catch {
    return
  }
  emit('start-installation-process')
}

/**
 * `/projects/new` (and `/instances/new`) opened directly: the create flow over My Projects, with the list's own address in the bar. Without
 * this it is read as project "new" and answered with the not-found page at `/`. A guest signs in first (`?redirect=/projects/new`).
 */
export const createProjectRoutes: RouteRecordRaw[] = (['projects', 'instances'] as const).map(segment => ({
  path: `/${segment}/new`,
  name: `${segment}-new`,
  // Never rendered: `beforeEnter` leads to the list.
  component: { render: () => null },
  meta: { requiresAuth: true, displayNavbar: true },
  beforeEnter: () => {
    void startCreateProject()
    return { path: `/${segment}`, replace: true }
  },
}))
