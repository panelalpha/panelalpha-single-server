import type { RawInstance } from '@/entities/project/instance-resource'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it } from 'vitest'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { toInstanceResource } from '@/entities/project/instance-resource'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import InstanceSubinstanceIndicator from './InstanceSubinstanceIndicator.vue'

// The hover card of a staging indicator on a project card: a failed copy says why next to Try again and Cancel.

// The hover card renders at once: the real `v-menu` mounts its content only after a hover and its open delay.
const MenuStub = defineComponent({
  name: 'VMenu',
  setup: (_, { slots }) => () => h('div', [slots.activator?.({ props: {} }), slots.default?.()]),
})

function raw (overrides: Partial<RawInstance> = {}): RawInstance {
  return {
    id: 8,
    type: 'wordpress',
    name: 'Acme staging',
    url: 'https://staging.acme.example.com',
    domain: 'staging.acme.example.com',
    service_status: 'active',
    status: 'active',
    staging: true,
    staging_apps: [],
    async_status: { installation: 'finished' },
    privileges: [],
    shared_access: [],
    labels: [],
    created_at: '2026-01-01T00:00:00.000Z',
    ...overrides,
  } as RawInstance
}

async function mountIndicator (overrides: Partial<RawInstance> = {}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  useSessionStore().hydrateHome({ app: {}, user: {} })
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:rest(.*)*', component: { template: '<div />' } }] })
  const instance = toInstanceResource(raw(overrides))
  return mountKit(InstanceSubinstanceIndicator, { props: { instance }, global: { plugins: [pinia, router], stubs: { VMenu: MenuStub } } })
}

describe('InstanceSubinstanceIndicator failed copy', () => {
  it('shows why the copy failed next to Try again and Cancel', async () => {
    const reason = 'The staging copy failed: Error: \'wp-config.php\' not found.'
    const wrapper = await mountIndicator({ status: 'failed', display_status: 'failed', status_warnings: [reason], async_status: { installation: 'failed' } } as Partial<RawInstance>)

    expect(wrapper.text()).toContain('message.status.action.error')
    expect(wrapper.get('[data-testid="subinstance-indicator-failure-reasons"]').text()).toBe(reason)
    const buttons = wrapper.findAll('.v-btn')
    expect(buttons.map(button => button.text())).toEqual(['button.try', 'button.installation.cancel'])
    await buttons[0]!.trigger('click')
    await buttons[1]!.trigger('click')
    expect(wrapper.emitted('restart-installation')).toHaveLength(1)
    expect(wrapper.emitted('cancel-installation')).toHaveLength(1)
    wrapper.unmount()
  })

  it('shows the plain error while the server has no reason', async () => {
    const wrapper = await mountIndicator({ async_status: { installation: 'failed' } } as Partial<RawInstance>)

    expect(wrapper.text()).toContain('message.status.action.error')
    expect(wrapper.find('.failure-reasons').exists()).toBe(false)
    wrapper.unmount()
  })
})
