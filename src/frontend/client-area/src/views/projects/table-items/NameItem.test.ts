import type { RawInstance } from '@/entities/project/instance-resource'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it } from 'vitest'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { useAccessDetailsPopupStore } from '@/entities/project/access-details-popup.store'
import { toInstanceResource } from '@/entities/project/instance-resource'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import NameItem from './NameItem.vue'

// The suspended chip of the list row, before it moves to `SuspendChip`.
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

async function mountName (overrides: Partial<RawInstance> = {}, staging?: Partial<RawInstance>) {
  const pinia = createPinia()
  setActivePinia(pinia)
  useSessionStore().hydrateHome({ app: {}, user: {} })
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:rest(.*)*', component: { template: '<div />' } }] })
  const item = toInstanceResource(raw(overrides))
  // The sub-row gets `{ ...item, subinstance }`, as the table passes it.
  const props = staging
    ? { item: { ...item, subinstance: toInstanceResource(raw({ id: 8, url: 'https://staging.acme.example.com', ...staging })) }, main: false }
    : { item, main: true }
  return mountKit(NameItem, { props, global: { plugins: [pinia, router] } })
}

const appLogin = { available: true, login_url: null, fields: [{ kind: 'password' }], revealable: true, dismissed: false }

/** Clicks the link; true when the component held the click (the popup shows instead). */
function clickHeld (link: Element): boolean {
  const click = new MouseEvent('click', { cancelable: true })
  link.addEventListener('click', event => {
    // jsdom does not navigate; stop it from trying once the component's handler ran.
    event.preventDefault()
  }, { once: true })
  let held = false
  link.addEventListener('click', () => {
    held = useAccessDetailsPopupStore().open
  }, { once: true })
  link.dispatchEvent(click)
  return held
}

describe('NameItem suspended chip', () => {
  it.each(['suspended', 'cancelled'])('shows the suspended chip for a %s service', async serviceStatus => {
    const wrapper = await mountName({ service_status: serviceStatus })
    const chip = wrapper.get('[data-testid="instance-table-suspend-chip"]')
    expect(chip.classes()).toContain('suspend-chip')
    expect(chip.text()).toContain('message.status.suspended')
    wrapper.unmount()
  })

  it('shows no suspended chip for an active service', async () => {
    const wrapper = await mountName()
    expect(wrapper.find('[data-testid="instance-table-suspend-chip"]').exists()).toBe(false)
    wrapper.unmount()
  })
})

describe('NameItem running with errors', () => {
  it('labels a project whose app runs with errors and keeps the warnings for the tooltip', async () => {
    const wrapper = await mountName({ display_status: 'running_with_errors', status_warnings: ['The application started but did not answer on any port it publishes.'] })
    const chip = wrapper.get('[data-testid="instance-table-running-with-errors"]')
    expect(chip.classes()).toContain('running-with-errors-chip')
    expect(chip.text()).toBe('message.status.runningWithErrors')
    expect(wrapper.findComponent({ name: 'RunningWithErrorsChip' }).props('warnings')).toEqual(['The application started but did not answer on any port it publishes.'])
    wrapper.unmount()
  })

  it('keeps the chip from shrinking and lets the title row wrap in a narrow column', async () => {
    const wrapper = await mountName({ display_status: 'running_with_errors', status_warnings: [] })
    const chip = wrapper.get('[data-testid="instance-table-running-with-errors"]')
    expect(chip.classes()).toContain('item__chip')
    expect(wrapper.get('.item__title-row').classes()).toContain('flex-wrap')
    wrapper.unmount()
  })

  it('shows no label for a healthy project, and the suspended chip wins for a suspended service', async () => {
    const healthy = await mountName({ display_status: 'active', status_warnings: [] })
    expect(healthy.find('[data-testid="instance-table-running-with-errors"]').exists()).toBe(false)
    healthy.unmount()

    const suspended = await mountName({ service_status: 'suspended', display_status: 'running_with_errors', status_warnings: ['x'] })
    expect(suspended.find('[data-testid="instance-table-suspend-chip"]').exists()).toBe(true)
    expect(suspended.find('[data-testid="instance-table-running-with-errors"]').exists()).toBe(false)
    suspended.unmount()
  })
})

describe('NameItem address', () => {
  it('shows the access details popup before the address of a project with a generated login', async () => {
    const wrapper = await mountName({ app_credentials: appLogin })

    expect(clickHeld(wrapper.get('[data-testid="instance-table-url"]').element)).toBe(true)
    expect(useAccessDetailsPopupStore().target?.instanceId).toBe(7)
    wrapper.unmount()
  })

  it('follows the address of a project without one', async () => {
    const wrapper = await mountName()

    expect(clickHeld(wrapper.get('[data-testid="instance-table-url"]').element)).toBe(false)
    wrapper.unmount()
  })

  it('shows the popup for a staging address only when the staging has its own login', async () => {
    const withOwn = await mountName({ app_credentials: appLogin }, { app_credentials: appLogin })
    expect(clickHeld(withOwn.get('a.item__url').element)).toBe(true)
    expect(useAccessDetailsPopupStore().target?.instanceId).toBe(8)
    withOwn.unmount()

    const parentOnly = await mountName({ app_credentials: appLogin }, {})
    expect(clickHeld(parentOnly.get('a.item__url').element)).toBe(false)
    parentOnly.unmount()
  })
})

describe('NameItem failed project reason', () => {
  // The hover menus render at once: the real `v-menu` mounts its content only after a hover and its open delay.
  const MenuStub = defineComponent({
    name: 'VMenu',
    setup: (_, { slots }) => () => h('div', [slots.activator?.({ props: {} }), slots.default?.()]),
  })
  const reason = 'The installation failed: (XID 1) A DNS zone already exists for the domain.'

  async function mountFailed (overrides: Partial<RawInstance>) {
    const pinia = createPinia()
    setActivePinia(pinia)
    useSessionStore().hydrateHome({ app: {}, user: {} })
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:rest(.*)*', component: { template: '<div />' } }] })
    const item = toInstanceResource(raw({ async_status: { installation: 'failed' }, import_details: null, ...overrides } as Partial<RawInstance>))
    return mountKit(NameItem, { props: { item, main: true }, global: { plugins: [pinia, router], stubs: { VMenu: MenuStub } } })
  }

  it('shows why the project failed in the failed tooltip and in the avatar menu', async () => {
    const wrapper = await mountFailed({ status: 'failed', display_status: 'failed', status_warnings: [reason] } as Partial<RawInstance>)
    expect(wrapper.get('.item__tooltip-content').text()).toContain('message.status.instanceInstall.failed')
    expect(wrapper.get('[data-testid="instance-table-failure-reasons"]').text()).toBe(reason)
    expect(wrapper.get('[data-testid="instance-avatar-failure-reasons"]').text()).toBe(reason)
    wrapper.unmount()
  })

  it('shows no reason list while the server has none', async () => {
    const wrapper = await mountFailed({})
    expect(wrapper.get('.item__tooltip-content').text()).toContain('message.status.instanceInstall.failed')
    expect(wrapper.find('.failure-reasons').exists()).toBe(false)
    wrapper.unmount()
  })
})

describe('NameItem failed staging sub-row', () => {
  const MenuStub = defineComponent({
    name: 'VMenu',
    setup: (_, { slots }) => () => h('div', [slots.activator?.({ props: {} }), slots.default?.()]),
  })
  const reason = 'The staging copy failed: Error: \'wp-config.php\' not found.'

  async function mountSubRow (staging: Partial<RawInstance>) {
    const pinia = createPinia()
    setActivePinia(pinia)
    useSessionStore().hydrateHome({ app: {}, user: {} })
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:rest(.*)*', component: { template: '<div />' } }] })
    const item = toInstanceResource(raw())
    const subinstance = toInstanceResource(raw({ id: 8, name: 'Acme staging', url: 'https://staging.acme.example.com', staging: true, ...staging } as Partial<RawInstance>))
    return mountKit(NameItem, { props: { item: { ...item, subinstance }, main: false }, global: { plugins: [pinia, router], stubs: { VMenu: MenuStub } } })
  }

  it('marks a failed staging copy with the error icon and says why, and does not link to its page', async () => {
    const wrapper = await mountSubRow({ status: 'failed', display_status: 'failed', status_warnings: [reason], async_status: { installation: 'failed' } } as Partial<RawInstance>)
    expect(wrapper.find('[data-testid="instance-table-sub-failed"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('message.status.staging.failed')
    expect(wrapper.get('[data-testid="instance-table-sub-failure-reasons"]').text()).toBe(reason)
    expect(wrapper.find('a[href$="/8/general"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows no error icon for a healthy staging copy and links to its page', async () => {
    const wrapper = await mountSubRow({})
    expect(wrapper.find('[data-testid="instance-table-sub-failed"]').exists()).toBe(false)
    expect(wrapper.find('a[href$="/8/general"]').exists()).toBe(true)
    wrapper.unmount()
  })
})
