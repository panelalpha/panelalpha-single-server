import type * as InstancesApi from './instances.api'
import type * as LabelsApi from '@/entities/label/labels.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import * as labelsApi from '@/entities/label/labels.api'
import * as actionsApi from '@/entities/project/instance-actions.api'
import { type RawInstance, toInstanceResource } from '@/entities/project/instance-resource'
import CancelInstallationDialog from '@/entities/project/ui/CancelInstallationDialog.vue'
import { on, resetAppEvents } from '@/shared/events/app-events'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import InstanceItemMenu from './InstanceItemMenu.vue'
import * as instancesApi from './instances.api'
import InstanceSubinstanceIndicator from './InstanceSubinstanceIndicator.vue'
import InstancesView from './InstancesView.vue'

// The project card of a live site whose staging copy failed: the staging indicator's Try again and Cancel act on the copy.
// The live project is never the target (its Cancel deletes the live site with its files and databases).

vi.mock('@/entities/project/instance-actions.api', async importOriginal => ({
  ...await importOriginal<object>(),
  createStaging: vi.fn(),
  retryStaging: vi.fn(),
  retryInstall: vi.fn(),
  quickRetryImport: vi.fn(),
  getStagingDiskUsage: vi.fn(),
}))

vi.mock('./instances.api', async importOriginal => {
  const actual: typeof InstancesApi = await importOriginal()
  return {
    ...actual,
    listInstances: vi.fn(),
    deleteInstance: vi.fn(),
  }
})
vi.mock('@/entities/label/labels.api', async importOriginal => {
  const actual: typeof LabelsApi = await importOriginal()
  return {
    ...actual,
    getLabels: vi.fn(),
  }
})

// The indicator's hover card renders at once: the real `v-menu` mounts its content only after a hover and its open delay.
const MenuStub = defineComponent({
  name: 'VMenu',
  setup: (_, { slots }) => () => h('div', [slots.activator?.({ props: {} }), slots.default?.()]),
})

const reason = 'The staging copy failed: Error: \'wp-config.php\' not found.'

function raw (id: number, overrides: Partial<RawInstance> = {}): RawInstance {
  return {
    id,
    type: 'wordpress',
    name: `Site ${id}`,
    url: `https://site-${id}.example.com`,
    domain: `site-${id}.example.com`,
    service_status: 'active',
    status: 'active',
    created_at: '2026-01-01T00:00:00.000Z',
    service_created_at: '2026-01-01T00:00:00.000Z',
    version: '6.5.0',
    has_automatic_backup: true,
    backup_details: [{ id: 1, type: 'automatic' }],
    async_status: { installation: 'finished' },
    import_details: null,
    install_details: null,
    labels: [],
    privileges: ['general.create_staging', 'general.delete_instance'],
    shared_access: [],
    staging_apps: [],
    details: {},
    server_settings: {},
    ...overrides,
  }
}

const failed = { status: 'failed', display_status: 'failed', status_warnings: [reason], async_status: { installation: 'failed' } } as Partial<RawInstance>

async function mountGrid (items: RawInstance[], listStyle: '0' | '1' = '0') {
  vi.mocked(instancesApi.listInstances).mockResolvedValue({ data: items.map(item => toInstanceResource(item)), meta: { total: items.length } })
  localStorage.setItem('instancesListStyle', listStyle)
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.hydrateHome({ app: { integrations: {}, ...editionApp('multi-server-business'), single_server: { active: false } }, user: { name: 'Jane', services: [] } })
  vi.spyOn(session, 'ensureHome').mockResolvedValue(session.home!)
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:rest(.*)*', component: { template: '<div />' } }] })
  const host = document.createElement('div')
  document.body.append(host)
  // The table's kebab keeps the real menu (its items render in the overlay once it opens).
  const stubs = listStyle === '0' ? { VMenu: MenuStub } : {}
  const wrapper = await mountKit(InstancesView, { global: { plugins: [pinia, router], stubs }, attachTo: host })
  await flushPromises()
  return wrapper
}

/** The indicator of one environment on the card (the live one first, then the staging copies). */
function indicator (wrapper: Awaited<ReturnType<typeof mountGrid>>, id: number) {
  const found = wrapper.findAllComponents(InstanceSubinstanceIndicator).find(item => item.props('instance').id === id)
  expect(found, `indicator of ${id}`).toBeTruthy()
  return found!
}

async function confirmCancelDialog (): Promise<void> {
  document.body.querySelector<HTMLElement>('[data-testid="cancel-install-confirm"] input')!.click()
  await flushPromises()
  document.body.querySelector<HTMLElement>('[data-testid="cancel-install-submit"]')!.click()
  await flushPromises()
}

describe('InstancesView card, failed staging copy', () => {
  const retried: unknown[] = []

  beforeEach(() => {
    vi.clearAllMocks()
    vi.spyOn(console, 'error').mockImplementation(() => undefined)
    vi.mocked(labelsApi.getLabels).mockResolvedValue([])
    vi.mocked(actionsApi.getStagingDiskUsage).mockResolvedValue({ disk_usage: 0, disk_limit: 0 } as never)
    vi.mocked(actionsApi.retryStaging).mockResolvedValue({ id: 9 })
    vi.mocked(instancesApi.deleteInstance).mockResolvedValue(undefined as never)
    localStorage.clear()
    sessionStorage.clear()
    resetAppEvents()
    retried.length = 0
    on('instance-retry-install', payload => retried.push(payload))
    for (const node of document.body.querySelectorAll('.v-overlay-container')) {
      node.remove()
    }
  })

  it('Try again opens the staging dialog for the live project with the copy\'s id and retries only the copy', async () => {
    const wrapper = await mountGrid([raw(1, { staging_apps: [raw(8, { staging: true, domain: 'stg2.site-1.example.com', ...failed })] })])

    await indicator(wrapper, 8).get('[data-testid="subinstance-indicator-retry"]').trigger('click')
    await flushPromises()

    expect(document.body.querySelector('[data-testid="staging-modal"]')).toBeTruthy()
    document.body.querySelector<HTMLElement>('[data-testid="staging-submit"]')!.click()
    await flushPromises()

    // `PUT /projects/1/retry-staging/8`: the copy is sent again for its live project.
    expect(vi.mocked(actionsApi.retryStaging).mock.calls.map(call => [call[0], call[1]])).toEqual([[1, 8]])
    // The copy's own domain, not `staging.<live domain>`.
    expect(vi.mocked(actionsApi.retryStaging).mock.calls[0]![2]).toEqual({ domain: 'stg2.site-1.example.com' })
    // The live project's install is not retried, and nothing is deleted.
    expect(retried).toEqual([])
    expect(actionsApi.retryInstall).not.toHaveBeenCalled()
    expect(instancesApi.deleteInstance).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('Cancel asks for the copy and deletes only the copy, never the live project', async () => {
    const wrapper = await mountGrid([raw(1, { staging_apps: [raw(8, { staging: true, ...failed })] })])

    await indicator(wrapper, 8).get('[data-testid="subinstance-indicator-cancel"]').trigger('click')
    await flushPromises()

    const dialog = wrapper.findComponent(CancelInstallationDialog)
    expect(dialog.props('modelValue')).toBe(true)
    expect(dialog.props('instance')?.id).toBe(8)

    await confirmCancelDialog()

    expect(vi.mocked(instancesApi.deleteInstance).mock.calls.map(call => call[0])).toEqual([8])
    expect(retried).toEqual([])
    wrapper.unmount()
  })

  it('a failed live project keeps its own Try again and Cancel on its indicator', async () => {
    const wrapper = await mountGrid([raw(1, failed)])

    await indicator(wrapper, 1).get('[data-testid="subinstance-indicator-retry"]').trigger('click')
    await flushPromises()
    expect(retried).toMatchObject([{ id: 1 }])
    expect(actionsApi.retryStaging).not.toHaveBeenCalled()

    await indicator(wrapper, 1).get('[data-testid="subinstance-indicator-cancel"]').trigger('click')
    await flushPromises()
    expect(wrapper.findComponent(CancelInstallationDialog).props('instance')?.id).toBe(1)
    wrapper.unmount()
  })
})

describe('InstancesView table, failed staging copy sub-row menu', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.spyOn(console, 'error').mockImplementation(() => undefined)
    vi.mocked(labelsApi.getLabels).mockResolvedValue([])
    vi.mocked(actionsApi.getStagingDiskUsage).mockResolvedValue({ disk_usage: 0, disk_limit: 0 } as never)
    vi.mocked(actionsApi.retryStaging).mockResolvedValue({ id: 9 })
    vi.mocked(instancesApi.deleteInstance).mockResolvedValue(undefined as never)
    localStorage.clear()
    sessionStorage.clear()
    resetAppEvents()
    for (const node of document.body.querySelectorAll('.v-overlay-container')) {
      node.remove()
    }
  })

  async function openSubRowMenu (wrapper: Awaited<ReturnType<typeof mountGrid>>): Promise<void> {
    const menu = wrapper.findAllComponents(InstanceItemMenu).find(item => !item.props('main'))!
    await menu.get('button').trigger('click')
    await flushPromises()
  }

  it('Try again in the sub-row menu retries the copy for its live project; Cancel installation deletes only the copy', async () => {
    const retried: unknown[] = []
    on('instance-retry-install', payload => retried.push(payload))
    const wrapper = await mountGrid([raw(1, { staging_apps: [raw(8, { staging: true, ...failed })] })], '1')

    await openSubRowMenu(wrapper)
    document.body.querySelector<HTMLElement>('[data-testid="instance-menu-retry"]')!.click()
    await flushPromises()
    document.body.querySelector<HTMLElement>('[data-testid="staging-submit"]')!.click()
    await flushPromises()
    expect(vi.mocked(actionsApi.retryStaging).mock.calls.map(call => [call[0], call[1]])).toEqual([[1, 8]])
    expect(retried).toEqual([])

    await openSubRowMenu(wrapper)
    document.body.querySelector<HTMLElement>('[data-testid="instance-menu-cancel-install"]')!.click()
    await flushPromises()
    expect(wrapper.findComponent(CancelInstallationDialog).props('instance')?.id).toBe(8)
    await confirmCancelDialog()
    expect(vi.mocked(instancesApi.deleteInstance).mock.calls.map(call => call[0])).toEqual([8])
    wrapper.unmount()
  })
})
