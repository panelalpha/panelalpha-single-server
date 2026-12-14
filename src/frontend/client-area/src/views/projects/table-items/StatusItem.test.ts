import type { RawInstance } from '@/entities/project/instance-resource'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { toInstanceResource } from '@/entities/project/instance-resource'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import StatusItem from './StatusItem.vue'

function raw (overrides: Partial<RawInstance> = {}): RawInstance {
  return {
    id: 7,
    type: 'custom',
    name: 'Acme',
    url: 'https://acme.example.com',
    domain: 'acme.example.com',
    service_status: 'active',
    status: 'active',
    created_at: '2026-01-01T00:00:00.000Z',
    service_created_at: '2026-01-01T00:00:00.000Z',
    version: '6.5.0',
    has_automatic_backup: true,
    backup_details: [{ id: 1, type: 'automatic' }],
    async_status: { installation: 'finished' },
    labels: [],
    privileges: [],
    shared_access: [],
    staging_apps: [],
    details: {},
    server_settings: {},
    ...overrides,
  }
}

async function mountStatus (overrides: Partial<RawInstance> = {}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  useSessionStore().hydrateHome({ app: {}, user: {} })
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:rest(.*)*', component: { template: '<div />' } }] })
  return mountKit(StatusItem, { props: { item: toInstanceResource(raw(overrides)), main: true }, global: { plugins: [pinia, router] } })
}

describe('StatusItem', () => {
  it('shows the ok icon for a fine custom project', async () => {
    const wrapper = await mountStatus()
    expect(wrapper.find('[data-testid="status-indicator-ok"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('shows only the warning icon for a WordPress project whose status rule fails without an issue', async () => {
    // `status.value` compares the versions as strings, the core issue compares them as numbers: `6.5` vs `6.5.0` fails
    // the status rule and raises no issue, so the warning is the only icon.
    const wrapper = await mountStatus({ type: 'wordpress', version: '6.5', update_details: { available_updates: ['6.5.0'] } })
    expect(wrapper.find('[data-testid="status-indicator-warning"]').exists()).toBe(true)
    expect(wrapper.find('.status-indicator--warning').exists()).toBe(false)
    expect(wrapper.find('[data-testid="status-indicator-ok"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows the issues icon, not the warning, when the failed status rule is also an issue (no automatic backup)', async () => {
    const wrapper = await mountStatus({ type: 'wordpress', has_automatic_backup: false })
    expect(wrapper.find('.status-indicator--warning').exists()).toBe(true)
    expect(wrapper.find('[data-testid="status-indicator-warning"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="status-indicator-ok"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows the loader while an action is in progress', async () => {
    const wrapper = await mountStatus({ async_status: { installation: 'in_progress' } })
    expect(wrapper.find('[data-testid="status-indicator-ok"]').exists()).toBe(false)
    expect(wrapper.find('.item__value').exists()).toBe(true)
    wrapper.unmount()
  })
})
