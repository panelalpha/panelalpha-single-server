import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { emit } from '@/shared/events/app-events'
import { useSessionStore } from '@/shared/session/session.store'
import { createProjectRoutes, startCreateProject } from './create-project-entry'

vi.mock('@/shared/events/app-events', () => ({
  emit: vi.fn(),
}))

const List = { render: () => null }

function memoryRouter () {
  return createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/projects', name: 'projects', component: List },
      { path: '/instances', name: 'instances', component: List },
      { path: '/projects/:id', name: 'project', component: List },
      ...createProjectRoutes,
    ],
  })
}

describe('create project entry', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    vi.mocked(emit).mockClear()
  })

  it.each([['/projects/new', '/projects'], ['/instances/new', '/instances']])('opens %s as the create flow over %s, with that address', async (address, list) => {
    const refresh = vi.spyOn(useSessionStore(), 'refreshServices').mockResolvedValue()
    const router = memoryRouter()

    await router.push(address)
    await vi.waitFor(() => expect(emit).toHaveBeenCalledWith('start-installation-process'))

    expect(router.currentRoute.value.fullPath).toBe(list)
    expect(refresh).toHaveBeenCalledOnce()
  })

  it('outranks the project frame: "new" is no project id', () => {
    expect(memoryRouter().resolve('/projects/new').name).toBe('projects-new')
    expect(memoryRouter().resolve('/projects/12').name).toBe('project')
  })

  it('needs a signed-in user, so a guest signs in first and comes back to it', () => {
    expect(createProjectRoutes.every(route => route.meta?.requiresAuth === true)).toBe(true)
  })

  it('starts nothing when the services cannot be read, as the navbar\'s Add New', async () => {
    vi.spyOn(useSessionStore(), 'refreshServices').mockRejectedValue(new Error('offline'))
    await startCreateProject()
    expect(emit).not.toHaveBeenCalled()
  })
})
