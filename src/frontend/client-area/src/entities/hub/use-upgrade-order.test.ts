import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { defineComponent, h } from 'vue'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { mountKit } from '@/test/mount-kit'
import * as hubApi from './hub.api'
import { useUpgradeOrder } from './use-upgrade-order'

vi.mock('./hub.api', () => ({
  startUpgrade: vi.fn(),
}))

const Harness = defineComponent({
  setup () {
    const { opening, openOrder } = useUpgradeOrder()
    return () => h('button', { 'data-opening': String(opening.value), 'onClick': openOrder })
  },
})

async function mountHarness () {
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = await mountKit(Harness, { global: { plugins: [pinia] } })
  const click = async () => {
    await wrapper.get('button').trigger('click')
    await flushPromises()
  }
  const opening = () => wrapper.get('button').attributes('data-opening') === 'true'
  return { wrapper, click, opening, alerts: useAlertsStore(pinia) }
}

describe('useUpgradeOrder', () => {
  let assign: ReturnType<typeof vi.fn>

  beforeEach(() => {
    vi.resetAllMocks()
    assign = vi.fn()
    vi.stubGlobal('location', { origin: 'https://panel.example.com', assign })
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('sends the browser to the order link as PanelAlpha gave it, and asks only once', async () => {
    vi.mocked(hubApi.startUpgrade).mockResolvedValue({ url: 'https://hub.example.com/upgrade?ref=panel#tok_abc123' })
    const { wrapper, click, opening, alerts } = await mountHarness()

    await click()
    await click()

    expect(hubApi.startUpgrade).toHaveBeenCalledTimes(1)
    expect(assign).toHaveBeenCalledExactlyOnceWith('https://hub.example.com/upgrade?ref=panel#tok_abc123')
    expect(opening()).toBe(true)
    expect(alerts.activeAlerts).toEqual([])
    wrapper.unmount()
  })

  it('toasts the panel error and can try again', async () => {
    vi.mocked(hubApi.startUpgrade).mockRejectedValueOnce({ response: { status: 502, data: { message: 'PanelAlpha could not be reached. Try again.' } } })
    const { wrapper, click, opening, alerts } = await mountHarness()

    await click()
    expect(alerts.activeAlerts).toMatchObject([{ success: false, errorMessage: 'PanelAlpha could not be reached. Try again.' }])
    expect(assign).not.toHaveBeenCalled()
    expect(opening()).toBe(false)

    vi.mocked(hubApi.startUpgrade).mockResolvedValueOnce({ url: 'https://hub.example.com/upgrade/again' })
    await click()
    expect(assign).toHaveBeenCalledWith('https://hub.example.com/upgrade/again')
    wrapper.unmount()
  })

  it('does not follow a link that is not http(s)', async () => {
    vi.mocked(hubApi.startUpgrade).mockResolvedValue({ url: 'javascript:alert(1)' })
    const { wrapper, click, alerts } = await mountHarness()

    await click()

    expect(assign).not.toHaveBeenCalled()
    expect(alerts.activeAlerts).toMatchObject([{ success: false, errorMessage: 'upgrade.unexpectedLink' }])
    wrapper.unmount()
  })

  it('is ready again when the browser brings the page back', async () => {
    vi.mocked(hubApi.startUpgrade).mockResolvedValue({ url: 'https://hub.example.com/upgrade' })
    const { wrapper, click, opening } = await mountHarness()
    await click()
    expect(opening()).toBe(true)

    const event = new Event('pageshow')
    Object.defineProperty(event, 'persisted', { value: true })
    window.dispatchEvent(event)
    await flushPromises()

    expect(opening()).toBe(false)
    wrapper.unmount()
  })
})
