import type { RawInstance } from '@/entities/project/instance-resource'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { toInstanceResource } from '@/entities/project/instance-resource'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import InstanceItem from './InstanceItem.vue'

vi.mock('@/entities/project/instance-deploy-logs.api', () => ({
  listDeployLogs: vi.fn(),
  getDeployLogsLive: vi.fn(),
  getDeployLog: vi.fn(),
  cancelDeploy: vi.fn(),
  downloadDeployLog: vi.fn(),
}))

function raw (overrides: Partial<RawInstance> = {}): RawInstance {
  return {
    id: 7,
    type: 'wordpress',
    name: 'Acme',
    url: 'https://acme.example.com',
    domain: 'acme.example.com',
    service_status: 'active',
    status: 'active',
    created_at: '2026-01-01T00:00:00.000Z',
    service_created_at: '2026-01-01T00:00:00.000Z',
    version: '6.5.0',
    has_automatic_backup: true,
    backup_details: [],
    async_status: { installation: 'finished' },
    labels: [],
    privileges: [],
    shared_access: [],
    staging_apps: [],
    details: {},
    server_settings: {},
    screenshot_time: 123,
    ...overrides,
  }
}

async function mountCard (overrides: Partial<RawInstance> = {}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  useSessionStore().hydrateHome({ app: { integrations: {}, ...editionApp('multi-server-business'), single_server: { active: false } }, user: {} })
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:rest(.*)*', component: { template: '<div />' } }] })
  return mountKit(InstanceItem, { props: { item: toInstanceResource(raw(overrides)) }, global: { plugins: [pinia, router] } })
}

const staging = raw({ id: 8, name: 'Acme staging', staging: 7 })

// The service's projects are suspended with it: the card must not offer them as live sites.
describe('InstanceItem of a stopped service', () => {
  it('shows the suspended chip instead of the live label for a suspended service', async () => {
    const wrapper = await mountCard({ service_status: 'suspended', status: 'suspended' })
    expect(wrapper.find('[data-testid="instance-card-suspend-chip"]').text()).toBe('message.status.suspended')
    expect(wrapper.find('.instance-indicator-container').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows the suspended chip instead of the live and staging labels for a cancelled service', async () => {
    const wrapper = await mountCard({ service_status: 'cancelled', status: 'suspended', staging_apps: [staging] })
    expect(wrapper.find('[data-testid="instance-card-suspend-chip"]').exists()).toBe(true)
    expect(wrapper.findAll('.instance-indicator-container')).toHaveLength(0)
    wrapper.unmount()
  })

  it('keeps the live label and no suspended chip for an active service', async () => {
    const wrapper = await mountCard()
    expect(wrapper.find('[data-testid="instance-card-suspend-chip"]').exists()).toBe(false)
    expect(wrapper.find('.instance-indicator-container').text()).toContain('live')
    wrapper.unmount()
  })
})
