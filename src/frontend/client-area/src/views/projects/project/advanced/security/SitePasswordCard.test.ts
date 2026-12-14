import type { InstanceResource } from '@/entities/project/instance-resource'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useInstanceStore } from '@/views/projects/project/instance.store'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import ButtonSwitch from '@/shared/ui/buttons/ButtonSwitch.vue'
import BasicModal from '@/shared/ui/modal/BasicModal.vue'
import BasicModalField from '@/shared/ui/modal/BasicModalField.vue'
import { mountKit } from '@/test/mount-kit'
import * as securityApi from './security.api'
import SitePasswordCard from './SitePasswordCard.vue'

vi.mock('./security.api', () => ({
  setSitePassword: vi.fn(),
  unsetSitePassword: vi.fn(),
}))

function makeInstance (protectedSite: boolean): InstanceResource {
  return { id: 9, details: { password_protection: protectedSite } } as unknown as InstanceResource
}

async function mountCard (protectedSite: boolean) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const store = useInstanceStore()
  store.instance = makeInstance(protectedSite)
  const wrapper = await mountKit(SitePasswordCard, { props: { instance: store.instance }, global: { plugins: [pinia] } })
  await flushPromises()
  return { wrapper, store, alerts: useAlertsStore() }
}

type Mounted = Awaited<ReturnType<typeof mountCard>>['wrapper']

async function clickSwitch (wrapper: Mounted) {
  await wrapper.findComponent(ButtonSwitch).trigger('click')
  await flushPromises()
}

/** The first card button is the submit one, Cancel is the second. */
async function submit (wrapper: Mounted) {
  await wrapper.findComponent(BasicModal).findAll('.v-card-actions .v-btn')[0]!.trigger('click')
  await flushPromises()
}

describe('SitePasswordCard', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(securityApi.setSitePassword).mockResolvedValue(undefined)
    vi.mocked(securityApi.unsetSitePassword).mockResolvedValue(undefined)
  })

  it('shows the switch as the password_protection flag of the instance', async () => {
    const off = await mountCard(false)
    expect(off.wrapper.findComponent(ButtonSwitch).props('modelValue')).toBe(false)
    off.wrapper.unmount()

    const on = await mountCard(true)
    expect(on.wrapper.findComponent(ButtonSwitch).props('modelValue')).toBe(true)
    on.wrapper.unmount()
  })

  it('turns the protection on with a password only, then updates the switch, the instance and the alerts', async () => {
    const { wrapper, store, alerts } = await mountCard(false)

    await clickSwitch(wrapper)
    expect(wrapper.findComponent(BasicModal).props('title')).toBe('heading.instance.advanced.security.sitePassword.modal.set.title')
    expect(wrapper.findAllComponents(BasicModalField)).toHaveLength(1)
    expect(securityApi.setSitePassword).not.toHaveBeenCalled()

    wrapper.findComponent(BasicModalField).vm.$emit('update:modelValue', 's3cret')
    await flushPromises()
    await submit(wrapper)

    expect(securityApi.setSitePassword).toHaveBeenCalledWith(9, 's3cret')
    expect(wrapper.findComponent(ButtonSwitch).props('modelValue')).toBe(true)
    expect(store.instance?.details.password_protection).toBe(true)
    expect(alerts.activeAlerts.at(-1)).toMatchObject({ success: true, successMessage: 'notification.instance.sitePassword.set.success' })
    wrapper.unmount()
  })

  it('does not send an empty password', async () => {
    const { wrapper } = await mountCard(false)

    await clickSwitch(wrapper)
    await submit(wrapper)

    expect(securityApi.setSitePassword).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('asks to confirm before it turns the protection off, then deletes the password', async () => {
    const { wrapper, store, alerts } = await mountCard(true)

    await clickSwitch(wrapper)
    expect(wrapper.findComponent(BasicModal).props('title')).toBe('heading.instance.advanced.security.sitePassword.modal.unset.title')
    expect(wrapper.findAllComponents(BasicModalField)).toHaveLength(0)
    expect(securityApi.unsetSitePassword).not.toHaveBeenCalled()

    await submit(wrapper)

    expect(securityApi.unsetSitePassword).toHaveBeenCalledWith(9)
    expect(wrapper.findComponent(ButtonSwitch).props('modelValue')).toBe(false)
    expect(store.instance?.details.password_protection).toBe(false)
    expect(alerts.activeAlerts.at(-1)).toMatchObject({ success: true, successMessage: 'notification.instance.sitePassword.unset.success' })
    wrapper.unmount()
  })

  it('keeps the switch and shows the refusal when the Engine says no', async () => {
    vi.mocked(securityApi.unsetSitePassword).mockRejectedValue({ response: { data: { message: 'Only the owner can do this.' } } })
    const { wrapper, alerts } = await mountCard(true)

    await clickSwitch(wrapper)
    await submit(wrapper)

    expect(wrapper.findComponent(ButtonSwitch).props('modelValue')).toBe(true)
    expect(alerts.activeAlerts.at(-1)).toMatchObject({ success: false, errorMessage: 'Only the owner can do this.' })
    wrapper.unmount()
  })
})
