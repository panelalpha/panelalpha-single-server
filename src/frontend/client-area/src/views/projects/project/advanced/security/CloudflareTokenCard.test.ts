import type { InstanceResource } from '@/entities/project/instance-resource'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import * as projectSettingsApi from '@/entities/project/project-settings.api'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import BasicModal from '@/shared/ui/modal/BasicModal.vue'
import BasicModalField from '@/shared/ui/modal/BasicModalField.vue'
import StatusLabel from '@/shared/ui/status-label/StatusLabel.vue'
import { mountKit } from '@/test/mount-kit'
import CloudflareTokenCard from './CloudflareTokenCard.vue'

vi.mock('@/entities/project/project-settings.api', async importOriginal => ({
  ...await importOriginal<typeof projectSettingsApi>(),
  listProjectSettings: vi.fn(),
  setProjectSetting: vi.fn(),
  deleteProjectSetting: vi.fn(),
}))

const instance = { id: 9 } as unknown as InstanceResource

function settings (set: boolean) {
  return [{ key: 'cloudflare-api-token', value: set ? '***' : null, set, secret: true }]
}

function refusal (status: number, errors: Record<string, string[]>) {
  return { isAxiosError: true, response: { status, data: { message: 'Refused', errors } } }
}

async function mountCard (set: boolean) {
  vi.mocked(projectSettingsApi.listProjectSettings).mockResolvedValue(settings(set))
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = await mountKit(CloudflareTokenCard, { props: { instance }, global: { plugins: [pinia] } })
  await flushPromises()
  return { wrapper, alerts: useAlertsStore() }
}

type Mounted = Awaited<ReturnType<typeof mountCard>>['wrapper']

async function click (wrapper: Mounted, testId: string) {
  await wrapper.get(`[data-testid="${testId}"]`).trigger('click')
  await flushPromises()
}

/** The first card button is the confirm one, Cancel is the second. */
async function confirm (wrapper: Mounted) {
  await wrapper.findComponent(BasicModal).findAll('.v-card-actions .v-btn')[0]!.trigger('click')
  await flushPromises()
}

describe('CloudflareTokenCard', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(projectSettingsApi.setProjectSetting).mockResolvedValue(undefined)
    vi.mocked(projectSettingsApi.deleteProjectSetting).mockResolvedValue(undefined)
  })

  it('shows Not set without a token and offers no Remove', async () => {
    const { wrapper } = await mountCard(false)

    expect(projectSettingsApi.listProjectSettings).toHaveBeenCalledWith(9)
    expect(wrapper.findComponent(StatusLabel).text()).toBe('heading.instance.advanced.security.cloudflareToken.status.notSet')
    expect(wrapper.find('[data-testid="cloudflare-token-remove"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows Set and offers Remove with a token', async () => {
    const { wrapper } = await mountCard(true)

    expect(wrapper.findComponent(StatusLabel).text()).toBe('heading.instance.advanced.security.cloudflareToken.status.set')
    expect(wrapper.find('[data-testid="cloudflare-token-remove"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('hides the status and Remove when the settings cannot be read, and tells why', async () => {
    vi.mocked(projectSettingsApi.listProjectSettings).mockRejectedValue({ response: { data: { message: 'Engine is busy.' } } })
    const pinia = createPinia()
    setActivePinia(pinia)
    const wrapper = await mountKit(CloudflareTokenCard, { props: { instance }, global: { plugins: [pinia] } })
    await flushPromises()

    expect(wrapper.findComponent(StatusLabel).exists()).toBe(false)
    expect(wrapper.find('[data-testid="cloudflare-token-remove"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="cloudflare-token-set"]').exists()).toBe(true)
    expect(useAlertsStore().activeAlerts.at(-1)).toMatchObject({ success: false, errorMessage: 'Engine is busy.' })
    wrapper.unmount()
  })

  it('saves a token, then shows Set and the success alert', async () => {
    const { wrapper, alerts } = await mountCard(false)

    await click(wrapper, 'cloudflare-token-set')
    expect(wrapper.findAllComponents(BasicModalField)).toHaveLength(1)
    wrapper.findComponent(BasicModalField).vm.$emit('update:modelValue', 'cf-secret')
    await flushPromises()
    await confirm(wrapper)

    expect(projectSettingsApi.setProjectSetting).toHaveBeenCalledWith(9, 'cloudflare-api-token', 'cf-secret')
    expect(wrapper.findComponent(StatusLabel).text()).toBe('heading.instance.advanced.security.cloudflareToken.status.set')
    expect(alerts.activeAlerts.at(-1)).toMatchObject({ success: true, successMessage: 'notification.instance.cloudflareToken.set.success' })
    wrapper.unmount()
  })

  it('sends no empty token', async () => {
    const { wrapper } = await mountCard(false)

    await click(wrapper, 'cloudflare-token-set')
    await confirm(wrapper)

    expect(projectSettingsApi.setProjectSetting).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('puts the refusal of a wrong token under the field and keeps the dialog', async () => {
    vi.mocked(projectSettingsApi.setProjectSetting).mockRejectedValue(refusal(422, { value: ['Cloudflare did not accept this token.'] }))
    const { wrapper, alerts } = await mountCard(false)

    await click(wrapper, 'cloudflare-token-set')
    wrapper.findComponent(BasicModalField).vm.$emit('update:modelValue', 'wrong')
    await flushPromises()
    await confirm(wrapper)

    expect(wrapper.findComponent(BasicModalField).props('field')).toMatchObject({ errorMessages: ['Cloudflare did not accept this token.'] })
    expect(wrapper.findComponent(StatusLabel).text()).toBe('heading.instance.advanced.security.cloudflareToken.status.notSet')
    expect(alerts.activeAlerts).toHaveLength(0)
    wrapper.unmount()
  })

  it('asks to confirm, then removes the token', async () => {
    const { wrapper, alerts } = await mountCard(true)

    await click(wrapper, 'cloudflare-token-remove')
    expect(wrapper.findComponent(BasicModal).props('title')).toBe('heading.instance.advanced.security.cloudflareToken.modal.remove.title')
    expect(projectSettingsApi.deleteProjectSetting).not.toHaveBeenCalled()
    await confirm(wrapper)

    expect(projectSettingsApi.deleteProjectSetting).toHaveBeenCalledWith(9, 'cloudflare-api-token', { force: false })
    expect(wrapper.findComponent(StatusLabel).text()).toBe('heading.instance.advanced.security.cloudflareToken.status.notSet')
    expect(alerts.activeAlerts.at(-1)).toMatchObject({ success: true, successMessage: 'notification.instance.cloudflareToken.remove.success' })
    wrapper.unmount()
  })

  it('asks a second time when Cloudflare addresses use the token, then removes with force', async () => {
    vi.mocked(projectSettingsApi.deleteProjectSetting).mockRejectedValueOnce(refusal(422, { key: ['Project still has Cloudflare tunnel hostname(s).'] }))
    const { wrapper, alerts } = await mountCard(true)

    await click(wrapper, 'cloudflare-token-remove')
    await confirm(wrapper)

    expect(wrapper.findComponent(BasicModal).props('title')).toBe('heading.instance.advanced.security.cloudflareToken.modal.force.title')
    expect(alerts.activeAlerts).toHaveLength(0)
    expect(projectSettingsApi.deleteProjectSetting).toHaveBeenCalledTimes(1)

    await confirm(wrapper)

    expect(projectSettingsApi.deleteProjectSetting).toHaveBeenLastCalledWith(9, 'cloudflare-api-token', { force: true })
    expect(wrapper.findComponent(StatusLabel).text()).toBe('heading.instance.advanced.security.cloudflareToken.status.notSet')
    wrapper.unmount()
  })

  it('shows any other refusal of a remove as an alert and keeps the token', async () => {
    vi.mocked(projectSettingsApi.deleteProjectSetting).mockRejectedValue({ response: { status: 403, data: { message: 'Only the owner can do this.' } } })
    const { wrapper, alerts } = await mountCard(true)

    await click(wrapper, 'cloudflare-token-remove')
    await confirm(wrapper)

    expect(alerts.activeAlerts.at(-1)).toMatchObject({ success: false, errorMessage: 'Only the owner can do this.' })
    expect(wrapper.findComponent(StatusLabel).text()).toBe('heading.instance.advanced.security.cloudflareToken.status.set')
    wrapper.unmount()
  })
})
