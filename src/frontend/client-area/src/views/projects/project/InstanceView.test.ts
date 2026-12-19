import type { RawInstance } from '@/entities/project/instance-resource'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { deleteInstance } from '@/views/projects/instances.api'
import { useLabelsStore } from '@/entities/label/labels.store'
import { useAccessDetailsPopupStore } from '@/entities/project/access-details-popup.store'
import * as instanceActionsApi from '@/entities/project/instance-actions.api'
import { toInstanceResource } from '@/entities/project/instance-resource'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { emit, on, resetAppEvents } from '@/shared/events/app-events'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import { getInstance } from './instance.api'
import { useInstanceStore } from './instance.store'
import InstanceView from './InstanceView.vue'

// The frame's two WordPress wires: the live core version the card and the Update button read (a change made outside the panel
// leaves the panel's cached answer stale), and the Installation card's Update WordPress button, which reaches the frame through
// the child route.

const push = vi.fn()

vi.mock('vue-router', () => ({
  useRoute: () => ({ params: { id: '7' }, name: 'project-general' }),
  useRouter: () => ({ push }),
}))

vi.mock('./instance.api', () => ({ getInstance: vi.fn(), updateSiteName: vi.fn() }))

vi.mock('@/entities/project/instance-actions.api', () => ({
  copyInstance: vi.fn(),
  getAppSsoUsers: vi.fn(),
  getPushToLiveDiff: vi.fn(),
  getPushToStagingDiff: vi.fn(),
  getServiceInstanceOptions: vi.fn(),
  getWordpressSsoUsers: vi.fn(),
  getWordpressUpdates: vi.fn(),
  pushToLive: vi.fn(),
  pushToStaging: vi.fn(),
  updateWordpress: vi.fn(),
}))

vi.mock('@/views/projects/instances.api', () => ({ clearInstanceCache: vi.fn(), deleteInstance: vi.fn() }))

// The dialog runs its own requests (`CreateStagingModal.test.ts`); here only what the frame opens it with and what it does with the answer.
const openStagingModal = vi.fn()
const CreateStagingModalStub = defineComponent({
  name: 'CreateStagingModal',
  emits: ['created', 'retried', 'close'],
  setup: (_, { expose }) => {
    expose({ open: openStagingModal })
    return () => h('div', { class: 'create-staging-modal-stub' })
  },
})

vi.mock('@/entities/project/instance-woocommerce.api', () => ({ installWoocommerce: vi.fn(), updateWoocommerce: vi.fn() }))

// The child route is stubbed; the test drives the events the real views emit.
const RouterViewStub = defineComponent({
  name: 'RouterView',
  emits: ['action-button-update', 'action-button-retry', 'action-update-woocommerce', 'action-button-install-woocommerce', 'reload-instance'],
  setup: () => () => h('div', { class: 'router-view-stub' }),
})

function raw (overrides: Partial<RawInstance> = {}): RawInstance {
  return {
    id: 7,
    type: 'wordpress',
    app_type: 'wordpress',
    name: 'Acme',
    url: 'https://acme.example.com',
    domain: 'acme.example.com',
    service_status: 'active',
    staging: false,
    staging_apps: [],
    labels: [],
    created_at: '2026-08-26T12:00:00.000Z',
    version: '7.1.4',
    update_details: { available_updates: [] },
    backup_details: [],
    plugin_details: [],
    has_automatic_backup: true,
    status: 'active',
    async_status: { installation: 'finished' },
    privileges: ['general.view_installation_details', 'wordpress.update'],
    shared_access: [],
    server_settings: { uses_own_backup_system: false },
    details: { dns_alerts_enabled: true },
    plan_settings: {},
    ...overrides,
  } as RawInstance
}

function failingLoad (status: number, message: string): () => Promise<boolean> {
  return async () => {
    throw Object.assign(new Error(message), { isAxiosError: true, response: { status, data: { message } } })
  }
}

async function mountFrame (overrides: Partial<RawInstance> = {}, load: () => Promise<boolean> = async () => true) {
  const pinia = createPinia()
  setActivePinia(pinia)

  const session = useSessionStore()
  session.home = { app: { ...editionApp('single-server-pro'), single_server: { active: true } }, user: { services: [] } } as never

  const labels = useLabelsStore()
  labels.loadLabels = vi.fn(async () => {})

  const resource = toInstanceResource(raw(overrides), session.home)
  const store = useInstanceStore()
  store.instance = resource
  store.pageMounted = true
  store.load = vi.fn(load)
  store.fetchModes = vi.fn()

  const wrapper = await mountKit(InstanceView, {
    shallow: true,
    global: { plugins: [pinia], stubs: { RouterView: RouterViewStub, CreateStagingModal: CreateStagingModalStub } },
  })
  await flushPromises()
  return { wrapper, resource }
}

describe('InstanceView WordPress wires', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    resetAppEvents()
    vi.mocked(getInstance).mockReset()
    vi.mocked(instanceActionsApi.getWordpressUpdates).mockResolvedValue({ wp_version: '6.9', available_updates: ['7.1.4'] })
  })

  it('reads the live core version on load, so the Installation card and the Update button are not the stale cached ones', async () => {
    const { resource } = await mountFrame()

    expect(instanceActionsApi.getWordpressUpdates).toHaveBeenCalledExactlyOnceWith(7)
    expect(resource.status.wordpress).toBe('6.9')
    expect(resource.status.wordpress_available).toBe('7.1.4')
  })

  it('keeps the version the project answer carried when the live read fails', async () => {
    vi.mocked(instanceActionsApi.getWordpressUpdates).mockRejectedValue(new Error('Engine down'))
    const { resource } = await mountFrame()

    expect(resource.status.wordpress).toBe('7.1.4')
    expect(resource.status.wordpress_available).toBe('7.1.4')
  })

  it('says the project does not exist and goes to the list when the project GET answers 404 (base#411)', async () => {
    await mountFrame({}, failingLoad(404, 'No query results'))

    // Contract: the list alone is pushed (the old 404 page was replaced at once), with one alert that is not the raw API text.
    expect(push.mock.calls).toEqual([['/projects']])
    expect(useAlertsStore().activeAlerts).toEqual([expect.objectContaining({ success: false, errorMessage: 'This project does not exist or you no longer have access to it.' })])
  })

  it('shows the answer message and goes to the list when the project GET fails otherwise (base#411)', async () => {
    await mountFrame({}, failingLoad(502, 'Engine unavailable'))

    expect(push.mock.calls).toEqual([['/projects']])
    expect(useAlertsStore().activeAlerts).toEqual([expect.objectContaining({ success: false, errorMessage: 'Engine unavailable' })])
  })

  it('does not read WordPress versions for a project that is not a WordPress one', async () => {
    await mountFrame({ type: 'custom', app_type: 'custom', version: null })

    expect(instanceActionsApi.getWordpressUpdates).not.toHaveBeenCalled()
  })

  it('opens the update dialog from the Installation card button', async () => {
    const { wrapper, resource } = await mountFrame()

    wrapper.findComponent(RouterViewStub).vm.$emit('action-button-update', resource)
    await flushPromises()

    // The dialog's own prefetch: the versions load first, then the version select and the backup box open.
    expect(instanceActionsApi.getWordpressUpdates).toHaveBeenCalledTimes(2)
    const host = wrapper.findComponent({ name: 'ActionModalHost' })
    expect(host.props('open')).toBe(true)
    expect(host.props('modal')).toMatchObject({ type: 'update' })
  })

  it('raises the retry of a failed installation from the Installation card', async () => {
    const { wrapper, resource } = await mountFrame({
      version: null,
      async_status: { installation: 'failed' },
      install_details: { install_method: 'simple' },
      import_details: null,
    })
    const seen = vi.fn()
    const stop = on('instance-retry-install', seen)

    wrapper.findComponent(RouterViewStub).vm.$emit('action-button-retry', resource)
    await flushPromises()
    stop()

    expect(seen).toHaveBeenCalledExactlyOnceWith({ id: 7, import_details: null, install_details: { install_method: 'simple' } })
  })

  it('reloads the project and the live versions when a WordPress update finishes', async () => {
    const { resource } = await mountFrame()
    const store = useInstanceStore()
    const fresh = toInstanceResource(raw({ version: '7.1.4', update_details: { available_updates: [] } }), null)
    vi.mocked(getInstance).mockResolvedValue(fresh)

    emit('instance-update-finished', { id: 7, version: null })
    await flushPromises()
    await flushPromises()

    expect(getInstance).toHaveBeenCalledWith(7, expect.anything())
    expect(store.instance).not.toBe(resource)
    // The page load and the finished update each read the live versions.
    expect(instanceActionsApi.getWordpressUpdates).toHaveBeenCalledTimes(2)
    expect(resource.status.wordpress).toBe('6.9')
    expect(store.instance?.status.wordpress).toBe('6.9')
  })

  // A page opened while its install ran kept "Not Installed" and no management until a manual reload.
  it('reloads the project and the live versions when the install of the page ends', async () => {
    const { resource } = await mountFrame()
    const store = useInstanceStore()
    vi.mocked(getInstance).mockResolvedValue(toInstanceResource(raw(), null))

    emit('instance-installation-finished', { id: 7 })
    await flushPromises()
    await flushPromises()

    expect(getInstance).toHaveBeenCalledWith(7, expect.anything())
    expect(store.instance).not.toBe(resource)
    expect(instanceActionsApi.getWordpressUpdates).toHaveBeenCalledTimes(2)
  })

  it('shows the WooCommerce install as running as soon as the card\'s dialog posts it', async () => {
    const { wrapper, resource } = await mountFrame()
    const { installWoocommerce } = await import('@/entities/project/instance-woocommerce.api')
    vi.mocked(installWoocommerce).mockResolvedValue(undefined)

    wrapper.findComponent(RouterViewStub).vm.$emit('action-button-install-woocommerce', resource)
    await flushPromises()
    wrapper.findComponent({ name: 'ActionModalHost' }).vm.$emit('button', 'submit')
    await flushPromises()

    expect(installWoocommerce).toHaveBeenCalledExactlyOnceWith(7)
    expect(resource.status.woocommerce_installing).toBe(true)
    expect(useInstanceStore().instance?.status.woocommerce_installing).toBe(true)
  })

  it('reloads the project and the live versions when the WooCommerce install of the page finishes', async () => {
    const { resource } = await mountFrame()
    const store = useInstanceStore()
    resource.setWoocommerceInstalling(true)
    const fresh = toInstanceResource(raw({ plugin_details: [{ name: 'woocommerce', version: '11.3.0' }] }), null)
    vi.mocked(getInstance).mockResolvedValue(fresh)

    emit('plugin-item-changed', { name: 'woocommerce', version: '11.3.0', application_id: 7 })
    await flushPromises()
    await flushPromises()

    expect(getInstance).toHaveBeenCalledWith(7, expect.anything())
    expect(store.instance?.status.woocommerce).toBe('11.3.0')
    expect(store.instance?.status.woocommerce_installing).toBe(false)
    expect(instanceActionsApi.getWordpressUpdates).toHaveBeenCalledTimes(2)
  })

  it('names a failed WooCommerce install on the page instead of leaving it to the bell', async () => {
    await mountFrame()
    const alerts = useAlertsStore()

    emit('plugin-install-failed', { name: 'woocommerce', application_id: 7 })
    await flushPromises()

    expect(alerts.activeAlerts).toHaveLength(1)
    expect(alerts.activeAlerts[0]).toMatchObject({ success: false, errorMessage: 'notification.instance.plugin.install.failed' })
  })

  it('names no failure of a WooCommerce install on another project', async () => {
    await mountFrame()
    const alerts = useAlertsStore()

    emit('plugin-install-failed', { name: 'woocommerce', application_id: 41 })
    await flushPromises()

    expect(alerts.activeAlerts).toHaveLength(0)
  })

  it('keeps the Installation card across a change domain answer and reads the project again', async () => {
    const { wrapper } = await mountFrame()
    const store = useInstanceStore()
    const detail = toInstanceResource(raw({ domain: 'new.example.com', version: '7.1.4' }), null)
    vi.mocked(getInstance).mockResolvedValue(detail)

    // `PUT change-domain/domain` answers the list item: no version, no update details, no plugins.
    wrapper.findComponent({ name: 'InstanceTopBar' }).vm.$emit('instance-published', raw({
      domain: 'new.example.com',
      url: 'https://new.example.com',
      version: null,
      update_details: null,
      plugin_details: [],
    }))
    await flushPromises()
    await flushPromises()

    expect(getInstance).toHaveBeenCalledWith(7, expect.anything())
    // The page load and the detail read each read the live versions; the card never read as not installed.
    expect(instanceActionsApi.getWordpressUpdates).toHaveBeenCalledTimes(2)
    expect(store.instance?.domain).toBe('new.example.com')
    expect(store.instance?.status.wordpress).toBe('6.9')
  })
})

describe('InstanceView push to staging', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    resetAppEvents()
    vi.mocked(getInstance).mockReset()
    vi.mocked(instanceActionsApi.getWordpressUpdates).mockResolvedValue({ wp_version: '6.9', available_updates: [] })
  })

  it('pushes the live project to its staging copy from the top bar', async () => {
    const { wrapper, resource } = await mountFrame()
    vi.mocked(instanceActionsApi.getPushToStagingDiff).mockResolvedValue({ tables_structure_diff: ['wp_a'], tables_data_diff: [] })
    vi.mocked(instanceActionsApi.pushToStaging).mockResolvedValue(undefined)

    wrapper.findComponent({ name: 'InstanceTopBar' }).vm.$emit('action-button-push-to-staging', resource)
    await flushPromises()

    expect(instanceActionsApi.getPushToStagingDiff).toHaveBeenCalledExactlyOnceWith(7)
    const host = wrapper.findComponent({ name: 'ActionModalHost' })
    expect(host.props('open')).toBe(true)
    expect(host.props('modal')).toMatchObject({ type: 'push-staging', props: { title: 'heading.instance.pushToStaging.title' } })

    host.vm.$emit('button', 'submit')
    await flushPromises()

    expect(instanceActionsApi.pushToStaging).toHaveBeenCalledExactlyOnceWith(7, {
      overwrite_files: true,
      push_db: false,
      structural_change_tables: null,
      datachange_tables: null,
    })
    expect(useAlertsStore().activeAlerts).toContainEqual(expect.objectContaining({ success: true, successMessage: 'notification.instance.modal.pushToStaging.success' }))
    expect(useInstanceStore().instance?.async_status.push_to_staging).toBe('in_progress')
  })

  it('shows the access details popup before Open Project of the top bar, then the preview the click asked for', async () => {
    const appLogin = { available: true, login_url: null, fields: [{ kind: 'password' }], revealable: true, dismissed: false }
    const { wrapper, resource } = await mountFrame({ app_credentials: appLogin })
    const preview = () => wrapper.findComponent({ name: 'PreviewSiteModal' }).props('modelValue')

    wrapper.findComponent({ name: 'InstanceTopBar' }).vm.$emit('action-button-open-project', resource)
    await flushPromises()
    const popup = useAccessDetailsPopupStore()
    expect(popup.open).toBe(true)
    expect(preview()).toBe(false)

    popup.proceed()
    await flushPromises()
    expect(preview()).toBe(true)
  })
})

describe('InstanceView failed staging copy', () => {
  const failedStaging = (overrides: Partial<RawInstance> = {}) => raw({
    id: 8,
    staging: true,
    name: 'Acme staging',
    domain: 'staging.acme.example.com',
    async_status: { installation: 'failed' },
    ...overrides,
  } as Partial<RawInstance>)

  beforeEach(() => {
    vi.clearAllMocks()
    resetAppEvents()
    vi.mocked(getInstance).mockReset()
    vi.mocked(instanceActionsApi.getWordpressUpdates).mockResolvedValue({ wp_version: '6.9', available_updates: [] })
  })

  it('opens the create staging dialog for the live project with the failed copy on Try again', async () => {
    const { wrapper, resource } = await mountFrame({ staging_apps: [failedStaging()] })
    const staging = resource.subInstances[0]!

    wrapper.findComponent({ name: 'InstanceTopBar' }).vm.$emit('action-button-retry-staging', staging)
    await flushPromises()

    expect(openStagingModal).toHaveBeenCalledExactlyOnceWith(resource, staging)
  })

  it('puts the retried copy in place of the failed one in the bar', async () => {
    const { wrapper } = await mountFrame({ staging_apps: [failedStaging()] })

    wrapper.findComponent(CreateStagingModalStub).vm.$emit('retried', failedStaging({ id: 9, async_status: { installation: 'in_progress' } }), 8)
    await flushPromises()

    const copies = useInstanceStore().instance!.subInstances
    expect(copies.map(copy => copy.id)).toEqual([9])
    expect(copies[0]!.hasInstallInProgress()).toBe(true)
  })

  it('asks before Cancel deletes the copy with its files and databases, then takes it off the bar', async () => {
    const { wrapper, resource } = await mountFrame({ staging_apps: [failedStaging()] })
    vi.mocked(deleteInstance).mockResolvedValue(undefined)
    const changed = vi.fn()
    const stop = on('instance-changed', changed)

    wrapper.findComponent({ name: 'InstanceTopBar' }).vm.$emit('action-button-cancel-staging', resource.subInstances[0])
    await flushPromises()

    const host = wrapper.findComponent({ name: 'ActionModalHost' })
    expect(host.props('open')).toBe(true)
    expect(host.props('modal')).toMatchObject({
      type: 'cancel-staging',
      props: { title: 'heading.instance.delete.staging.title', confirmRequired: true },
    })
    expect(host.props('modal').fields.map((field: { name?: string }) => field.name)).toEqual(['remove_data', 'remove_database', 'confirm'])
    expect(deleteInstance).not.toHaveBeenCalled()

    host.vm.$emit('button', 'submit')
    await flushPromises()
    stop()

    expect(deleteInstance).toHaveBeenCalledExactlyOnceWith(8, { remove_data: true, remove_database: true, confirm: true })
    expect(useAlertsStore().activeAlerts).toContainEqual(expect.objectContaining({ success: true, successMessage: 'notification.instance.modal.staging.cancel.success' }))
    expect(host.props('open')).toBe(false)
    expect(useInstanceStore().instance!.subInstances).toEqual([])
    // The page is the live project already, so the frame stays.
    expect(changed).toHaveBeenCalledExactlyOnceWith({ id: 7 })
    expect(push).not.toHaveBeenCalled()
  })

  it('moves to the live project when the cancelled copy is the page itself', async () => {
    const { wrapper, resource } = await mountFrame(failedStaging({ id: 7, parent_app: raw({ id: 3 }) } as Partial<RawInstance>))
    vi.mocked(deleteInstance).mockResolvedValue(undefined)

    wrapper.findComponent({ name: 'InstanceTopBar' }).vm.$emit('action-button-cancel-staging', resource)
    await flushPromises()
    wrapper.findComponent({ name: 'ActionModalHost' }).vm.$emit('button', 'submit')
    await flushPromises()

    expect(deleteInstance).toHaveBeenCalledExactlyOnceWith(7, expect.objectContaining({ remove_data: true, remove_database: true }))
    expect(push).toHaveBeenCalledWith({ name: 'project-general', params: { id: '3' } })
  })

  // The page of the failed copy itself: the Installation card's Try again sends the copy again for its live project, as the bar's
  // Try again does; it never retries an install on its own.
  it('retries a failed copy from its own Installation card through the staging dialog of its live project', async () => {
    const { wrapper, resource } = await mountFrame(failedStaging({ id: 7, parent_app: raw({ id: 3 }) } as Partial<RawInstance>))
    const seen = vi.fn()
    const stop = on('instance-retry-install', seen)

    wrapper.findComponent(RouterViewStub).vm.$emit('action-button-retry', resource)
    await flushPromises()
    stop()

    expect(seen).not.toHaveBeenCalled()
    expect(openStagingModal).toHaveBeenCalledOnce()
    expect(openStagingModal.mock.calls[0]![0]).toMatchObject({ id: 3 })
    expect(openStagingModal.mock.calls[0]![1]).toMatchObject({ id: 7 })
  })

  it('retries a failed copy from the failed box of its own page, which shows also when the page has no Installation card', async () => {
    const { wrapper } = await mountFrame(failedStaging({ id: 7, type: 'custom', status: 'failed', display_status: 'failed', parent_app: raw({ id: 3 }) } as Partial<RawInstance>))

    wrapper.findComponent({ name: 'RunningWithErrorsWarning' }).vm.$emit('retry-staging')
    await flushPromises()

    expect(openStagingModal).toHaveBeenCalledOnce()
    expect(openStagingModal.mock.calls[0]![0]).toMatchObject({ id: 3 })
    expect(openStagingModal.mock.calls[0]![1]).toMatchObject({ id: 7 })
  })

  // The failed copy is not active, but its page stays, so its Installation card's Try again can be reached.
  it('stays on the page of a failed copy instead of leaving for the list', async () => {
    await mountFrame(failedStaging({ id: 7, status: 'failed', display_status: 'failed', parent_app: raw({ id: 3 }) } as Partial<RawInstance>))

    expect(push).not.toHaveBeenCalled()
  })

  it('keeps the copy and the dialog and shows the error when the delete fails', async () => {
    const { wrapper, resource } = await mountFrame({ staging_apps: [failedStaging()] })
    vi.mocked(deleteInstance).mockRejectedValue({ response: { status: 500, data: { message: 'Engine unavailable' } } })

    wrapper.findComponent({ name: 'InstanceTopBar' }).vm.$emit('action-button-cancel-staging', resource.subInstances[0])
    await flushPromises()
    const host = wrapper.findComponent({ name: 'ActionModalHost' })
    host.vm.$emit('button', 'submit')
    await flushPromises()

    expect(useAlertsStore().activeAlerts).toContainEqual(expect.objectContaining({ success: false, errorMessage: 'Engine unavailable' }))
    expect(host.props('open')).toBe(true)
    expect(useInstanceStore().instance!.subInstances.map(copy => copy.id)).toEqual([8])
  })
})

describe('InstanceTopBar push to staging button', () => {
  it('emits the push to staging event when the button is clicked', async () => {
    const pinia = createPinia()
    setActivePinia(pinia)
    const session = useSessionStore()
    session.home = { app: { ...editionApp('single-server-pro'), single_server: { active: true } }, user: { services: [] } } as never

    const resource = toInstanceResource(raw({
      privileges: ['general.view_installation_details', 'general.push_to_staging'],
      staging_apps: [raw({ id: 8, staging: true, subinstance_label: 'staging' } as Partial<RawInstance>)],
    }), session.home)
    const { default: InstanceTopBar } = await import('./topbar/InstanceTopBar.vue')

    // Not shallow: a shallow mount stubs the layout containers and drops the buttons in their slots. Only the top bar's own children
    // are stubbed, so the real button renders and the click reaches its handler.
    const wrapper = await mountKit(InstanceTopBar, {
      props: { instance: resource, fetching: false },
      global: {
        plugins: [pinia],
        stubs: { TopBarSubinstanceBar: true, TopBarTitle: true, InstanceTopBarTabs: true, SharesLabelBig: true },
      },
    })

    await wrapper.find('[data-testid="top-bar-push-to-staging"]').trigger('click')

    expect(wrapper.emitted('action-button-push-to-staging')).toEqual([[resource]])
  })
})

// The top bar's Copy follows the plan flag and the privilege in every edition (old `InstanceTopBar.vue:745-746` of
// the multi-server app, `:775-789` of app-lite); it was dead code before, `single_server.active` being true in every edition.
describe('InstanceTopBar Copy button', () => {
  const width = window.innerWidth

  beforeEach(() => {
    // `canShowCopy` keeps the old `!lgAndDown`: the button is a desktop one.
    window.innerWidth = 1920
  })

  afterEach(() => {
    window.innerWidth = width
  })

  async function mountTopBar (edition: string, overrides: Partial<RawInstance>, user: Record<string, unknown> = {}, capabilities: Parameters<typeof editionApp>[1] = {}) {
    const pinia = createPinia()
    setActivePinia(pinia)
    const session = useSessionStore()
    session.home = { app: { ...editionApp(edition, capabilities), single_server: { active: !edition.startsWith('multi') } }, user: { services: [], ...user } } as never
    const resource = toInstanceResource(raw(overrides), session.home)
    const { default: InstanceTopBar } = await import('./topbar/InstanceTopBar.vue')
    const wrapper = await mountKit(InstanceTopBar, {
      props: { instance: resource, fetching: false },
      global: {
        plugins: [pinia],
        stubs: { TopBarSubinstanceBar: true, TopBarTitle: true, InstanceTopBarTabs: true, SharesLabelBig: true },
      },
    })
    return { wrapper, resource }
  }

  it.each(['single-server-community', 'single-server-pro', 'single-server-business', 'multi-server-business'])(
    'shows Copy in %s with the plan flag and the privilege, and emits the copy event',
    async edition => {
      const { wrapper, resource } = await mountTopBar(edition, {
        privileges: ['general.copy_instance'],
        plan_settings: { copy_instance_allowed: true },
      })

      await wrapper.get('[data-testid="top-bar-copy"]').trigger('click')
      expect(wrapper.emitted('action-button-copy')).toEqual([[resource]])
      wrapper.unmount()
    },
  )

  it.each([
    ['without the plan flag (Community sends false)', ['general.copy_instance'], { copy_instance_allowed: false }],
    ['without the privilege', [], { copy_instance_allowed: true }],
  ])('hides Copy %s', async (_label, privileges, planSettings) => {
    for (const edition of ['single-server-community', 'multi-server-business']) {
      const { wrapper } = await mountTopBar(edition, { privileges, plan_settings: planSettings })
      expect(wrapper.find('[data-testid="top-bar-copy"]').exists()).toBe(false)
      wrapper.unmount()
    }
  })

  // The Community top bar in every edition: Open Project where the server offers it (`open_project`), and never the old multi-server
  // app's Hosting link (the hosting sections are in the project's Advanced tab).
  it.each(['single-server-community', 'single-server-pro', 'single-server-business', 'multi-server-business'])(
    'shows Open Project and no Hosting link in %s (the small-screen row of the top bar)',
    async edition => {
      window.innerWidth = 500
      const { wrapper } = await mountTopBar(edition, {}, { has_hosting_access: true, hosting: { pages: ['containers', 'dns'], service_switcher: false } })
      expect(wrapper.find('[data-testid="top-bar-open-project"]').exists()).toBe(true)
      expect(wrapper.text()).not.toContain('general.hosting')
      wrapper.unmount()
    },
  )

  it('hides Open Project where the server does not offer it', async () => {
    window.innerWidth = 500
    const { wrapper } = await mountTopBar('multi-server-business', {}, {}, { open_project: false })
    expect(wrapper.find('[data-testid="top-bar-open-project"]').exists()).toBe(false)
    wrapper.unmount()
  })
})
