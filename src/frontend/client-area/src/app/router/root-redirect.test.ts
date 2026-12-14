import { describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { instancesRoutes } from '@/views/projects/instances.routes'
import InstancesView from '@/views/projects/InstancesView.vue'
import { resolveRootRedirect } from './root-redirect'

describe('resolveRootRedirect', () => {
  // `/projects` in every edition, Multi included.
  it('leads / to /projects', () => {
    expect(resolveRootRedirect({ name: 'home' })).toEqual({ path: '/projects', replace: true })
  })

  it('leaves every other route alone', () => {
    expect(resolveRootRedirect({ name: 'projects' })).toBeUndefined()
    expect(resolveRootRedirect({ name: 'instances' })).toBeUndefined()
  })
})

describe('instances routes', () => {
  const router = createRouter({ history: createMemoryHistory(), routes: instancesRoutes })

  it('renders the same list on /projects and /instances, with no redirect between them', async () => {
    const projects = router.resolve('/projects')
    const instances = router.resolve('/instances')
    expect(projects.name).toBe('projects')
    expect(instances.name).toBe('instances')
    // One lazy loader for both records (a single chunk), resolving to the list view.
    const loader = projects.matched[0]!.components!.default as () => Promise<{ default: unknown }>
    expect(instances.matched[0]!.components!.default).toBe(loader)
    expect((await loader()).default).toBe(InstancesView)
    expect(projects.matched[0]!.redirect).toBeUndefined()
    // `hideFloatingButton`: the mobile Add Project button covers the first card's buttons at 375 px.
    expect(projects.meta).toEqual({ requiresAuth: true, displayNavbar: true, hideFloatingButton: true, title: 'projects' })
  })
})
