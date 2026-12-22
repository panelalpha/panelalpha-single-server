import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import { VDialog } from 'vuetify/components'
import { useOnboardingStore } from '@/views/onboarding/onboarding.store'
import OnboardingModals from '@/views/onboarding/OnboardingModals.vue'
// kit-dialog-onboarding: the closing window of a Git or env vars step inside `OnboardingModals`, with the
// 27 step modals stubbed. It is not persistent, keeps the browser back button, is 480px wide, and Esc or a click outside closes the flow.
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'

vi.mock('vue-router', () => ({
  useRouter: () => ({ push: vi.fn(), replace: vi.fn(), resolve: vi.fn() }),
  useRoute: () => ({ path: '/', query: {}, params: {} }),
}))

const STEP_MODALS = [
  'OnboardingChooseBackupModal', 'OnboardingChooseCreationTypeModal', 'OnboardingChooseDomainModal', 'OnboardingChooseImportMethodModal',
  'OnboardingChooseInstallationTypeModal', 'OnboardingChooseOnboardingProcessModal', 'OnboardingChooseServiceModal',
  'OnboardingChooseSiteNameModal', 'OnboardingChooseTemplateModal', 'OnboardingChooseUserConfigurableOptionsModal',
  'OnboardingDeployFromGitModal', 'OnboardingDeployFromZipModal', 'OnboardingDomainInstantVerificationModal',
  'OnboardingDomainTransferModal', 'OnboardingEnvVarsModal', 'OnboardingImportAdvancedMethodModal',
  'OnboardingImportInstanceSetupCompleteModal', 'OnboardingImportSimpleMethodModal', 'OnboardingImportUrlModal',
  'OnboardingInstallationInProgressModal', 'OnboardingLimitModal', 'OnboardingNoInstallationTypeModal',
  'OnboardingShareAccessModal', 'OnboardingStandardFormModal', 'OnboardingSuperQuickInstallationProgressModal',
  'OnboardingSyncInstancesProgressModal', 'OnboardingZeroDataModal',
]

async function mountModals () {
  const pinia = createPinia()
  setActivePinia(pinia)
  const host = document.createElement('div')
  document.body.append(host)
  const wrapper = await mountKit(OnboardingModals, {
    props: { readyToRender: true },
    attachTo: host,
    global: { plugins: [pinia], stubs: Object.fromEntries(STEP_MODALS.map(name => [name, true])) },
  })
  await flushPromises()
  return wrapper
}

describe('OnboardingModals ssh closing window (kit-dialog-onboarding)', () => {
  it('opens over the scrim, closable, 480px, without the back button, and Esc or a click outside closes the flow', async () => {
    const wrapper = await mountModals()
    const onboarding = useOnboardingStore()
    onboarding.sshClosingOpen = true
    await flushPromises()

    const dialog = wrapper.findComponent(VDialog)
    expect(dialog.props('modelValue')).toBe(true)
    expect(dialog.props('persistent')).toBe(false)
    expect(dialog.props('closeOnBack')).toBe(false)
    expect(String(dialog.props('maxWidth'))).toBe('480')
    expect(document.body.querySelector('[data-testid="onboarding-ssh-closing-modal"] .ssh-closing-card')).not.toBeNull()

    dialog.vm.$emit('update:modelValue', false)
    await flushPromises()
    expect(onboarding.sshClosingOpen).toBe(false)
    wrapper.unmount()
  })
})

describe('OnboardingModals deploy progress source', () => {
  it('names the live deploy steps after the flow source: a files deploy has no repository to clone', async () => {
    const Progress = { name: 'OnboardingInstallationInProgressModal', props: ['source', 'customDeploy'], template: '<div />' }
    const pinia = createPinia()
    setActivePinia(pinia)
    const stubs = Object.fromEntries(STEP_MODALS.map(name => [name, true]))
    const wrapper = await mountKit(OnboardingModals, {
      props: { readyToRender: true },
      global: { plugins: [pinia], stubs: { ...stubs, OnboardingInstallationInProgressModal: Progress } },
    })
    const onboarding = useOnboardingStore()
    onboarding.step = 'install-progress'

    onboarding.selectedInstallationType = 'files'
    await flushPromises()
    expect(wrapper.findComponent(Progress).props('source')).toBe('files')

    onboarding.selectedInstallationType = 'git'
    await flushPromises()
    expect(wrapper.findComponent(Progress).props('source')).toBe('git')

    onboarding.selectedInstallationType = 'wordpress'
    await flushPromises()
    expect(wrapper.findComponent(Progress).props('source')).toBeNull()
    wrapper.unmount()
  })
})

describe('OnboardingModals PanelAlpha GO! source', () => {
  const ChooseType = { name: 'OnboardingChooseInstallationTypeModal', props: ['available', 'goLocked'], template: '<div />' }
  const GoCatalog = { name: 'OnboardingGoCatalogModal', props: ['hubConnect'], template: '<div />' }
  const services = [{ id: 10, status: 'active', instance_count: 0, instance_limit: 5, onboarding: { installation_type: { wordpress: true, git: true, go: true } } }]

  async function mountWith (app: Record<string, unknown>) {
    const pinia = createPinia()
    setActivePinia(pinia)
    useSessionStore().hydrateHome({ app, user: { services } } as never)
    const stubs = Object.fromEntries(STEP_MODALS.map(name => [name, true]))
    const wrapper = await mountKit(OnboardingModals, {
      props: { readyToRender: true },
      global: { plugins: [pinia], stubs: { ...stubs, OnboardingChooseInstallationTypeModal: ChooseType, OnboardingGoCatalogModal: GoCatalog } },
    })
    await flushPromises()
    return {
      available: wrapper.findComponent(ChooseType).props('available') as string[],
      goLocked: wrapper.findComponent(ChooseType).props('goLocked') as boolean,
      hubConnect: wrapper.findComponent(GoCatalog).props('hubConnect') as boolean,
      unmount: () => wrapper.unmount(),
    }
  }

  it('offers GO! on a paid panel by go_catalog, never locked behind a Hub connect', async () => {
    for (const app of [{ ...editionApp('single-server-pro'), community_panel: false, hub_paired: false, go_catalog: true }, { community_panel: false, go_catalog: true }]) {
      const paid = await mountWith(app)
      expect(paid.available).toEqual(['wordpress', 'git', 'go'])
      expect(paid.goLocked).toBe(false)
      expect(paid.hubConnect).toBe(false)
      paid.unmount()
    }

    for (const app of [{ ...editionApp('single-server-pro'), community_panel: false, hub_paired: false, go_catalog: false }, { community_panel: false, hub_paired: false }]) {
      const hidden = await mountWith(app)
      expect(hidden.available).toEqual(['wordpress', 'git'])
      expect(hidden.goLocked).toBe(false)
      hidden.unmount()
    }
  })

  it('offers GO! on the Community panel, locked with its Hub connect until it is paired', async () => {
    const unpaired = await mountWith({ ...editionApp('single-server-community'), community_panel: true, hub_paired: false, go_catalog: false })
    expect(unpaired.available).toEqual(['wordpress', 'git', 'go'])
    expect(unpaired.goLocked).toBe(true)
    expect(unpaired.hubConnect).toBe(true)
    unpaired.unmount()

    const paired = await mountWith({ ...editionApp('single-server-community'), community_panel: true, hub_paired: true, go_catalog: true })
    expect(paired.available).toEqual(['wordpress', 'git', 'go'])
    expect(paired.goLocked).toBe(false)
    expect(paired.hubConnect).toBe(true)
    paired.unmount()
  })
})

describe('OnboardingModals import url step', () => {
  it('checks the address for the selected service', async () => {
    const wrapper = await mountModals()
    const onboarding = useOnboardingStore()
    onboarding.selectedService = { id: 7 } as never
    onboarding.step = 'import-url'
    await flushPromises()

    expect(wrapper.findComponent({ name: 'OnboardingImportUrlModal' }).props('serviceId')).toBe(7)
    wrapper.unmount()
  })
})
