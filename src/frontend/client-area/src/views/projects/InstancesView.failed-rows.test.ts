import type * as InstancesApi from './instances.api'
import type * as LabelsApi from '@/entities/label/labels.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import * as labelsApi from '@/entities/label/labels.api'
import * as actionsApi from '@/entities/project/instance-actions.api'
import { type RawInstance, toInstanceResource } from '@/entities/project/instance-resource'
import CancelInstallationDialog from '@/entities/project/ui/CancelInstallationDialog.vue'
import { on, resetAppEvents } from '@/shared/events/app-events'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import * as instancesApi from './instances.api'
import InstancesView from './InstancesView.vue'
import StatusItem from './table-items/StatusItem.vue'

// The table's Status column of a failed project or staging copy: its Try again and Cancel reach the right project.

vi.mock('@/entities/project/instance-actions.api', async importOriginal => ({
  ...await importOriginal<object>(),
  createStaging: vi.fn(),
  retryStaging: vi.fn(),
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

async function mountTable (items: RawInstance[]) {
  vi.mocked(instancesApi.listInstances).mockResolvedValue({ data: items.map(item => toInstanceResource(item)), meta: { total: items.length } })
  localStorage.setItem('instancesListStyle', '1')
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.hydrateHome({ app: { integrations: {}, ...editionApp('multi-server-business'), single_server: { active: false } }, user: { name: 'Jane', services: [] } })
  vi.spyOn(session, 'ensureHome').mockResolvedValue(session.home!)
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:rest(.*)*', component: { template: '<div />' } }] })
  const host = document.createElement('div')
  document.body.append(host)
  const wrapper = await mountKit(InstancesView, { global: { plugins: [pinia, router] }, attachTo: host })
  await flushPromises()
  return wrapper
}

describe('InstancesView table, failed rows', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.spyOn(console, 'error').mockImplementation(() => undefined)
    vi.mocked(labelsApi.getLabels).mockResolvedValue([])
    vi.mocked(actionsApi.getStagingDiskUsage).mockResolvedValue({ disk_usage: 0, disk_limit: 0 } as never)
    vi.mocked(actionsApi.retryStaging).mockResolvedValue({ id: 9 })
    localStorage.clear()
    sessionStorage.clear()
    resetAppEvents()
    for (const node of document.body.querySelectorAll('.v-overlay-container')) {
      node.remove()
    }
  })

  it('retries a failed staging copy through the staging dialog for its live project, with the copy\'s id', async () => {
    const wrapper = await mountTable([raw(1, { staging_apps: [raw(8, { staging: true, ...failed })] })])
    const rows = wrapper.findAllComponents(StatusItem)
    expect(rows.map(row => row.props('item').id)).toEqual([1, 8])

    rows[1]!.vm.$emit('restart-installation', rows[1]!.props('item'))
    await flushPromises()

    const dialog = document.body.querySelector<HTMLElement>('[data-testid="staging-modal"]')
    expect(dialog).toBeTruthy()
    document.body.querySelector<HTMLElement>('[data-testid="staging-submit"]')!.click()
    await flushPromises()
    expect(vi.mocked(actionsApi.retryStaging).mock.calls.map(call => [call[0], call[1]])).toEqual([[1, 8]])
    // The list reloads so the new copy's sub-row shows.
    expect(vi.mocked(instancesApi.listInstances)).toHaveBeenCalledTimes(2)
    wrapper.unmount()
  })

  it('cancels a failed staging copy, not its live project', async () => {
    const wrapper = await mountTable([raw(1, { staging_apps: [raw(8, { staging: true, ...failed })] })])
    const rows = wrapper.findAllComponents(StatusItem)

    rows[1]!.vm.$emit('cancel-installation', rows[1]!.props('item'))
    await flushPromises()

    const dialog = wrapper.findComponent(CancelInstallationDialog)
    expect(dialog.props('modelValue')).toBe(true)
    expect(dialog.props('instance')?.id).toBe(8)
    wrapper.unmount()
  })

  it('retries and cancels a failed project from its own row', async () => {
    const retried: unknown[] = []
    on('instance-retry-install', payload => retried.push(payload))
    const wrapper = await mountTable([raw(1, failed)])
    const row = wrapper.findAllComponents(StatusItem)[0]!

    row.vm.$emit('restart-installation', row.props('item'))
    await flushPromises()
    expect(retried).toMatchObject([{ id: 1 }])

    row.vm.$emit('cancel-installation', row.props('item'))
    await flushPromises()
    expect(wrapper.findComponent(CancelInstallationDialog).props('instance')?.id).toBe(1)
    wrapper.unmount()
  })
})
