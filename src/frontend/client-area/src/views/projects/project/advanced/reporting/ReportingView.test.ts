import type { InstanceResource } from '@/entities/project/instance-resource'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useInstanceStore } from '@/views/projects/project/instance.store'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import ButtonSwitch from '@/shared/ui/buttons/ButtonSwitch.vue'
import { mountKit } from '@/test/mount-kit'
import * as reportingApi from './reporting.api'
import ReportingView from './ReportingView.vue'

vi.mock('./reporting.api', () => ({
  updateReportProviderTag: vi.fn(),
}))

function deferred<T> () {
  let resolve!: (value: T) => void
  let reject!: (reason: unknown) => void
  const promise = new Promise<T>((res, rej) => {
    resolve = res
    reject = rej
  })
  return { promise, resolve, reject }
}

const mounted: { unmount: () => void }[] = []

// The page reads the store's instance (the frame passes `instance.instance`), so the store holds the same object as the prop.
async function mountView (disabled = false) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const store = useInstanceStore()
  store.replace({ id: 9, report_provider_tag_disabled: disabled } as unknown as InstanceResource)
  const wrapper = await mountKit(ReportingView, { props: { instance: store.instance as InstanceResource }, global: { plugins: [pinia] } })
  mounted.push(wrapper)
  await flushPromises()
  return { wrapper, store }
}

describe('ReportingView', () => {
  afterEach(() => {
    for (const wrapper of mounted.splice(0)) {
      wrapper.unmount()
    }
  })

  beforeEach(() => {
    vi.clearAllMocks()
    vi.mocked(reportingApi.updateReportProviderTag).mockResolvedValue(undefined)
  })

  it('renders the legacy title, the card and its description', async () => {
    const { wrapper } = await mountView()

    expect(wrapper.find('h4.page-title__title').text()).toBe('heading.instance.advanced.reporting.title')
    expect(wrapper.findAll('h6').map(heading => heading.text())).toEqual(['heading.instance.advanced.reporting.tag.title'])
    expect(wrapper.text()).toContain('heading.instance.advanced.reporting.tag.subtitle')
    expect(wrapper.findComponent(ButtonSwitch).props('ariaLabel')).toBe('heading.instance.advanced.reporting.tag.title')
  })

  it('shows the switch on and no note while the tag is enabled', async () => {
    const { wrapper } = await mountView(false)

    expect(wrapper.findComponent(ButtonSwitch).props('modelValue')).toBe(true)
    expect(wrapper.find('[data-testid="reporting-tag-disabled-note"]').exists()).toBe(false)
  })

  it('shows the switch off and the disabled note while the tag is disabled', async () => {
    const { wrapper } = await mountView(true)

    expect(wrapper.findComponent(ButtonSwitch).props('modelValue')).toBe(false)
    expect(wrapper.find('[data-testid="reporting-tag-disabled-note"]').text()).toContain('heading.instance.advanced.reporting.tag.disabledNote')
  })

  it('disables the tag, keeps the new value after the server accepts it and alerts the legacy success text', async () => {
    const { wrapper, store } = await mountView(false)

    await wrapper.findComponent(ButtonSwitch).trigger('click')
    await flushPromises()

    expect(reportingApi.updateReportProviderTag).toHaveBeenCalledWith(9, true)
    expect(store.instance?.report_provider_tag_disabled).toBe(true)
    expect(wrapper.findComponent(ButtonSwitch).props('modelValue')).toBe(false)
    expect(useAlertsStore().activeAlerts.at(-1)).toMatchObject({ success: true, successMessage: 'notification.instance.settings.update' })
  })

  it('enables a disabled tag', async () => {
    const { wrapper, store } = await mountView(true)

    await wrapper.findComponent(ButtonSwitch).trigger('click')
    await flushPromises()

    expect(reportingApi.updateReportProviderTag).toHaveBeenCalledWith(9, false)
    expect(store.instance?.report_provider_tag_disabled).toBe(false)
  })

  it('keeps the value and alerts the error when the server refuses', async () => {
    vi.mocked(reportingApi.updateReportProviderTag).mockRejectedValue(new Error('Forbidden'))
    const { wrapper, store } = await mountView(false)

    await wrapper.findComponent(ButtonSwitch).trigger('click')
    await flushPromises()

    expect(store.instance?.report_provider_tag_disabled).toBe(false)
    expect(wrapper.findComponent(ButtonSwitch).props('modelValue')).toBe(true)
    expect(useAlertsStore().activeAlerts.at(-1)).toMatchObject({ success: false })
  })

  it('shows the switch loading and ignores a second click while the save is in flight', async () => {
    const request = deferred<undefined>()
    vi.mocked(reportingApi.updateReportProviderTag).mockReturnValue(request.promise)
    const { wrapper } = await mountView(false)

    await wrapper.findComponent(ButtonSwitch).trigger('click')
    await wrapper.findComponent(ButtonSwitch).trigger('click')

    expect(wrapper.findComponent(ButtonSwitch).props('loading')).toBe(true)
    expect(reportingApi.updateReportProviderTag).toHaveBeenCalledTimes(1)

    request.resolve(undefined)
    await flushPromises()
    expect(wrapper.findComponent(ButtonSwitch).props('loading')).toBe(false)
  })
})
