import type { RawInstance } from '@/entities/project/instance-resource'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { toInstanceResource } from '@/entities/project/instance-resource'
import { mountKit } from '@/test/mount-kit'
import TopBarSubinstanceBar from './TopBarSubinstanceBar.vue'

// The hover card of a failed or running staging tab: Try again and Cancel of a failed copy reach the frame as events.

vi.mock('vue-router', () => ({
  useRoute: () => ({ params: { id: '7' } }),
}))

// The hover card renders at once: the real `v-menu` mounts its content only after a hover and its open delay.
const MenuStub = defineComponent({
  name: 'VMenu',
  setup: (_, { slots }) => () => h('div', [slots.activator?.({ props: {} }), slots.default?.()]),
})

function raw (overrides: Partial<RawInstance> = {}): RawInstance {
  return {
    id: 7,
    type: 'wordpress',
    name: 'Acme',
    url: 'https://acme.example.com',
    domain: 'acme.example.com',
    service_status: 'active',
    status: 'active',
    staging: false,
    staging_apps: [],
    async_status: { installation: 'finished' },
    privileges: [],
    shared_access: [],
    labels: [],
    created_at: '2026-01-01T00:00:00.000Z',
    ...overrides,
  } as RawInstance
}

async function mountBar (installation: 'failed' | 'in_progress', staging: Partial<RawInstance> = {}) {
  setActivePinia(createPinia())
  const live = toInstanceResource(raw({
    staging_apps: [raw({ id: 8, staging: true, domain: 'staging.acme.example.com', async_status: { installation }, ...staging } as Partial<RawInstance>)],
  }))
  const wrapper = await mountKit(TopBarSubinstanceBar, {
    props: { instance: live, fetching: false },
    global: { stubs: { VMenu: MenuStub } },
  })
  return { wrapper, staging: live.subInstances[0]! }
}

describe('TopBarSubinstanceBar failed staging', () => {
  it('emits the retry of the failed copy on Try again', async () => {
    const { wrapper, staging } = await mountBar('failed')

    await wrapper.find('[data-testid="subinstance-retry"]').trigger('click')

    expect(wrapper.emitted('action-button-retry-staging')).toEqual([[staging]])
    expect(wrapper.emitted('action-button-cancel-staging')).toBeUndefined()
  })

  it('emits the cancel of the failed copy on Cancel', async () => {
    const { wrapper, staging } = await mountBar('failed')

    await wrapper.find('[data-testid="subinstance-cancel"]').trigger('click')

    expect(wrapper.emitted('action-button-cancel-staging')).toEqual([[staging]])
    expect(wrapper.emitted('action-button-retry-staging')).toBeUndefined()
  })

  it('shows why the copy failed next to Try again and Cancel', async () => {
    const reason = 'The staging copy failed: Error: \'wp-config.php\' not found.'
    const { wrapper } = await mountBar('failed', { status: 'failed', display_status: 'failed', status_warnings: [reason] } as Partial<RawInstance>)

    expect(wrapper.text()).toContain('notification.instance.topBar.subInstance.error.plain')
    expect(wrapper.get('[data-testid="subinstance-failure-reasons"]').text()).toBe(reason)
    expect(wrapper.find('[data-testid="subinstance-retry"]').exists()).toBe(true)
  })

  it('shows no reason list for a failed copy the server gave no reason for', async () => {
    const { wrapper } = await mountBar('failed')

    expect(wrapper.find('.failure-reasons').exists()).toBe(false)
  })

  it('offers neither while the copy is still in progress', async () => {
    const { wrapper } = await mountBar('in_progress')

    expect(wrapper.find('[data-testid="subinstance-retry"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="subinstance-cancel"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('button.cancelClone')
  })
})

describe('TopBarSubinstanceBar running with errors', () => {
  async function mountLive (overrides: Partial<RawInstance>) {
    setActivePinia(createPinia())
    const wrapper = await mountKit(TopBarSubinstanceBar, {
      props: { instance: toInstanceResource(raw(overrides)), fetching: false },
      global: { stubs: { VMenu: MenuStub } },
    })
    return wrapper.get('.subinstance-bar__item')
  }

  it('gives the live tab of an app that runs with errors the warning dot', async () => {
    const tab = await mountLive({ display_status: 'running_with_errors', status_warnings: ['The app container restarted 5 times.'] } as Partial<RawInstance>)
    expect(tab.classes()).toContain('subinstance-bar__item--warning')
  })

  it('keeps the environment dot of a healthy project', async () => {
    const tab = await mountLive({ display_status: 'active', status_warnings: [] } as Partial<RawInstance>)
    expect(tab.classes()).not.toContain('subinstance-bar__item--warning')
  })
})
