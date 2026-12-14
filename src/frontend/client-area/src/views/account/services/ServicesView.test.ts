import type * as ServicesApi from './services.api'
import type { Service } from './services.types'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import * as servicesApi from './services.api'
import ServicesView from './ServicesView.vue'

vi.mock('./services.api', async importOriginal => {
  const actual: typeof ServicesApi = await importOriginal()
  return { ...actual, listServices: vi.fn(), cancelService: vi.fn() }
})

function service (id: number, status = 'active'): Service {
  return {
    id,
    plan_name: `Plan ${id}`,
    status,
    plan_settings: { instance_limit: 5 },
    instances: [],
  }
}

/** A panel whose /home offers My Plans (`services_page`): the Community panel with billing, as the backend answers it. */
const BILLING_APP = { ...editionApp('single-server-community', { services_page: true }), billing_enabled: true }

async function mountView (app?: Record<string, unknown>) {
  const pinia = createPinia()
  setActivePinia(pinia)
  useSessionStore().hydrateHome({ app: { integrations: {}, ...(app ?? BILLING_APP) }, user: { name: 'Jane' } } as never)
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:rest(.*)*', component: { template: '<div />' } }] })
  await router.push('/services')
  const push = vi.spyOn(router, 'push')
  const wrapper = await mountKit(ServicesView, { global: { plugins: [pinia, router] } })
  await flushPromises()
  return { wrapper, push, pinia }
}

describe('ServicesView', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('loads the plans once and lists the Active ones by default', async () => {
    vi.mocked(servicesApi.listServices).mockResolvedValue([service(1), service(2, 'suspended'), service(3, 'cancelled')])
    const { wrapper } = await mountView()

    expect(servicesApi.listServices).toHaveBeenCalledTimes(1)
    expect(wrapper.get('[data-testid="services-title"]').text()).toBe('general.myPlans')
    expect(wrapper.findAll('tbody tr')).toHaveLength(2)
    wrapper.unmount()
  })

  it('shows the list where /home offers My Plans without billing (a client of a panel with an Admin Area, ID-56)', async () => {
    vi.mocked(servicesApi.listServices).mockResolvedValue([service(1)])
    const { wrapper, push } = await mountView({ ...editionApp('single-server-pro'), community_panel: false, billing_enabled: false })

    expect(servicesApi.listServices).toHaveBeenCalledTimes(1)
    expect(push).not.toHaveBeenCalled()
    expect(wrapper.find('[data-testid="services-table"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('offers the Usage action of a plan with a hosting account on a paid panel, and not on the Community panel', async () => {
    const withAccount = { ...service(1), server_accounts: [{ id: 11, domain: 'a.test' }] }
    vi.mocked(servicesApi.listServices).mockResolvedValue([withAccount])
    const paid = await mountView(editionApp('single-server-pro'))
    expect(paid.wrapper.find('[data-testid="services-usage"]').exists()).toBe(true)
    paid.wrapper.unmount()

    const community = await mountView()
    expect(community.wrapper.find('[data-testid="services-usage"]').exists()).toBe(false)
    community.wrapper.unmount()
  })

  it('redirects where /home does not offer My Plans (ID-56)', async () => {
    const { wrapper, push } = await mountView({ ...editionApp('single-server-community'), community_panel: true, billing_enabled: false })

    expect(servicesApi.listServices).not.toHaveBeenCalled()
    expect(push).toHaveBeenCalledWith({ path: '/projects' })
    expect(wrapper.find('[data-testid="services-table"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('redirects to /projects whatever else /home says, without services_page', async () => {
    const { wrapper, push } = await mountView({ ...editionApp('single-server-community'), community_panel: true, billing_enabled: false, single_server: { active: true } })

    expect(push).toHaveBeenCalledWith({ path: '/projects' })
    wrapper.unmount()
  })

  it('adds an error alert and leaves the empty-table message when the load fails', async () => {
    vi.mocked(servicesApi.listServices).mockRejectedValue(new Error('500'))
    const { wrapper, pinia } = await mountView()

    expect(useAlertsStore(pinia).activeAlerts).toHaveLength(1)
    expect(useAlertsStore(pinia).activeAlerts[0]).toMatchObject({ success: false })
    expect(wrapper.find('[data-testid="services-empty"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('changes the status filter locally, without a new request', async () => {
    vi.mocked(servicesApi.listServices).mockResolvedValue([service(1), service(2, 'cancelled')])
    const { wrapper } = await mountView()
    expect(wrapper.findAll('tbody tr')).toHaveLength(1)

    wrapper.findComponent({ name: 'SelectDropdown' }).vm.$emit('update:modelValue', { text: 'All', value: 'all' })
    await flushPromises()

    expect(wrapper.findAll('tbody tr')).toHaveLength(2)
    expect(servicesApi.listServices).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('reloads the list after a plan was cancelled', async () => {
    vi.mocked(servicesApi.listServices).mockResolvedValue([service(1)])
    const { wrapper } = await mountView()

    wrapper.findComponent({ name: 'ServicesTable' }).vm.$emit('service-cancelled', 1)
    await flushPromises()

    expect(servicesApi.listServices).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })

  it('refetches the list on a search term change', async () => {
    vi.mocked(servicesApi.listServices).mockResolvedValue([service(1)])
    const { wrapper } = await mountView()

    wrapper.findComponent({ name: 'DataIteratorFilterControls' }).vm.$emit('update:searchTerm', 'plan')
    await flushPromises()

    expect(servicesApi.listServices).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })
})
