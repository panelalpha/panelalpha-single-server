import type { RawInstance } from '@/entities/project/instance-resource'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it } from 'vitest'
import { defineComponent, h } from 'vue'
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

// The hover card renders at once: the real `v-menu` mounts its content only after a hover and its open delay.
const MenuStub = defineComponent({
  name: 'VMenu',
  setup: (_, { slots }) => () => h('div', [slots.activator?.({ props: {} }), slots.default?.()]),
})

const reason = 'The staging copy failed: Error: \'wp-config.php\' not found.'
const failedCopy = { status: 'failed', display_status: 'failed', status_warnings: [reason], async_status: { installation: 'failed' } } as Partial<RawInstance>

async function mountFailed (overrides: Partial<RawInstance> = {}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  useSessionStore().hydrateHome({ app: {}, user: {} })
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:rest(.*)*', component: { template: '<div />' } }] })
  return mountKit(StatusItem, {
    props: { item: toInstanceResource(raw({ ...failedCopy, ...overrides })), main: true },
    global: { plugins: [pinia, router], stubs: { VMenu: MenuStub } },
  })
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

  it('shows the failed state, not the ok check, for a failed staging copy, with the reason and the actions', async () => {
    const wrapper = await mountFailed({ staging: true })
    expect(wrapper.find('[data-testid="status-indicator-ok"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="status-item-failed"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('message.status.staging.failed')
    expect(wrapper.get('[data-testid="status-item-failure-reasons"]').text()).toBe(reason)
    const buttons = wrapper.findAll('.v-btn')
    expect(buttons.map(button => button.text())).toEqual(['button.try', 'button.installation.cancel'])
    await buttons[0]!.trigger('click')
    await buttons[1]!.trigger('click')
    expect(wrapper.emitted('restart-installation')?.[0]?.[0]).toMatchObject({ id: 7 })
    expect(wrapper.emitted('cancel-installation')?.[0]?.[0]).toMatchObject({ id: 7 })
    wrapper.unmount()
  })

  it('shows the failed state, not the ok check, for a failed project', async () => {
    const refused = 'The account may not be created because a DNS zone already exists.'
    const wrapper = await mountFailed({ status_warnings: [refused] })
    expect(wrapper.find('[data-testid="status-indicator-ok"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="status-item-failed"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('message.status.instanceInstall.failed')
    expect(wrapper.get('[data-testid="status-item-failure-reasons"]').text()).toBe(refused)
    wrapper.unmount()
  })

  it('shows the failed state without actions for a project that failed with no install to retry', async () => {
    const wrapper = await mountFailed({ async_status: { installation: 'finished' } })
    expect(wrapper.find('[data-testid="status-item-failed"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="status-indicator-ok"]').exists()).toBe(false)
    expect(wrapper.findAll('.v-btn')).toHaveLength(0)
    expect(wrapper.get('[data-testid="status-item-failure-reasons"]').text()).toBe(reason)
    wrapper.unmount()
  })
})
