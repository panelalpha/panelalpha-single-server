import type { RawInstance } from '@/entities/project/instance-resource'
import { type DOMWrapper, flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { PRIVILEGES } from '@/entities/privileges/privileges'
import { useAccessDetailsPopupStore } from '@/entities/project/access-details-popup.store'
import { toInstanceResource } from '@/entities/project/instance-resource'
import { fetchInstanceThumbnailStatus, refreshInstanceThumbnail } from '@/entities/project/instance-thumbnail.api'
import { THUMBNAIL_POLL_ATTEMPTS, THUMBNAIL_POLL_INTERVAL_MS } from '@/entities/project/use-thumbnail-refresh'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import SiteDetailsInfoCard from './SiteDetailsInfoCard.vue'

// "Refresh thumbnail" queues the screenshot and polls its status: the button loads until it ends.

vi.mock('@/entities/project/instance-thumbnail.api', () => ({
  refreshInstanceThumbnail: vi.fn(),
  fetchInstanceThumbnailStatus: vi.fn(),
}))

function raw (overrides: Partial<RawInstance> = {}): RawInstance {
  return {
    id: 3,
    type: 'wordpress',
    name: 'Acme',
    url: 'https://acme.example.com',
    domain: 'acme.example.com',
    status: 'active',
    privileges: [PRIVILEGES.REFRESH_THUMBNAIL],
    labels: [],
    shared_access: [],
    staging_apps: [],
    details: {},
    server_settings: {},
    created_at: '2026-01-01T00:00:00.000Z',
    ...overrides,
  }
}

async function mountCard (overrides: Partial<RawInstance> = {}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  useSessionStore().hydrateHome({ app: { page_speed_enabled: true } } as never)
  const instance = toInstanceResource(raw(overrides))
  const wrapper = await mountKit(SiteDetailsInfoCard, { props: { instance }, global: { plugins: [pinia] } })
  return { wrapper, instance, alerts: useAlertsStore() }
}

describe('SiteDetailsInfoCard refresh thumbnail', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.clearAllMocks()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('keeps the button loading while pending and shows the new picture when done', async () => {
    vi.mocked(refreshInstanceThumbnail).mockResolvedValueOnce({ status: 'pending', screenshot_time: 0 })
    vi.mocked(fetchInstanceThumbnailStatus).mockResolvedValueOnce({ status: 'done', screenshot_time: 1_700_000_123 })
    const { wrapper, instance, alerts } = await mountCard()

    await wrapper.get('.refresh-button').trigger('click')
    await flushPromises()
    expect(refreshInstanceThumbnail).toHaveBeenCalledWith(3)
    expect(wrapper.get('.refresh-button').classes()).toContain('v-btn--loading')

    await vi.advanceTimersByTimeAsync(THUMBNAIL_POLL_INTERVAL_MS)
    await flushPromises()

    expect(instance.screenshot_time).toBe(1_700_000_123)
    expect(instance.screenshot_url).toContain('/projects/3/screenshot.jpg?time=1700000123')
    expect(wrapper.get('.refresh-button').classes()).not.toContain('v-btn--loading')
    expect(alerts.activeAlerts).toEqual([])
    wrapper.unmount()
  })

  it('shows the error alert when the refresh failed', async () => {
    vi.mocked(refreshInstanceThumbnail).mockResolvedValueOnce({ status: 'pending', screenshot_time: 0 })
    vi.mocked(fetchInstanceThumbnailStatus).mockResolvedValueOnce({ status: 'failed', screenshot_time: 0, message: 'The screenshot is currently unavailable.' })
    const { wrapper, instance, alerts } = await mountCard()

    await wrapper.get('.refresh-button').trigger('click')
    await vi.advanceTimersByTimeAsync(THUMBNAIL_POLL_INTERVAL_MS)
    await flushPromises()

    expect(alerts.activeAlerts).toEqual([expect.objectContaining({ success: false, errorMessage: 'The screenshot is currently unavailable.' })])
    expect(instance.screenshot_url).toBe('')
    wrapper.unmount()
  })

  it('says the picture comes later when the polls run out', async () => {
    vi.mocked(refreshInstanceThumbnail).mockResolvedValueOnce({ status: 'pending', screenshot_time: 0 })
    vi.mocked(fetchInstanceThumbnailStatus).mockResolvedValue({ status: 'pending', screenshot_time: 0 })
    const { wrapper, alerts } = await mountCard()

    await wrapper.get('.refresh-button').trigger('click')
    await vi.advanceTimersByTimeAsync(THUMBNAIL_POLL_ATTEMPTS * THUMBNAIL_POLL_INTERVAL_MS)
    await flushPromises()

    expect(alerts.activeAlerts).toEqual([expect.objectContaining({ success: true, successMessage: expect.stringContaining('will appear here when it is ready') })])
    expect(wrapper.get('.refresh-button').classes()).not.toContain('v-btn--loading')
    wrapper.unmount()
  })

  it('shows the request error of the refresh', async () => {
    vi.mocked(refreshInstanceThumbnail).mockRejectedValueOnce({ response: { status: 403, data: { message: 'Forbidden.' } } })
    const { wrapper, alerts } = await mountCard()

    await wrapper.get('.refresh-button').trigger('click')
    await flushPromises()

    expect(alerts.activeAlerts).toEqual([expect.objectContaining({ success: false })])
    wrapper.unmount()
  })

  it('stops polling and shows nothing after the card is gone', async () => {
    vi.mocked(refreshInstanceThumbnail).mockResolvedValueOnce({ status: 'pending', screenshot_time: 0 })
    vi.mocked(fetchInstanceThumbnailStatus).mockResolvedValue({ status: 'pending', screenshot_time: 0 })
    const { wrapper, alerts } = await mountCard()

    await wrapper.get('.refresh-button').trigger('click')
    await flushPromises()
    wrapper.unmount()
    await vi.advanceTimersByTimeAsync(10 * THUMBNAIL_POLL_INTERVAL_MS)
    await flushPromises()

    expect(fetchInstanceThumbnailStatus).not.toHaveBeenCalled()
    expect(alerts.activeAlerts).toEqual([])
  })
})

describe('SiteDetailsInfoCard Open Project', () => {
  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('opens a panelalpha.online site in a new tab, after the access details popup when the app has a generated login', async () => {
    const open = vi.spyOn(window, 'open').mockReturnValue(null)
    const appLogin = { available: true, login_url: null, fields: [{ kind: 'password' }], revealable: true, dismissed: false }
    const { wrapper } = await mountCard({ url: 'https://acme.panelalpha.online', domain: 'acme.panelalpha.online', app_credentials: appLogin })
    const popup = useAccessDetailsPopupStore()

    await wrapper.get('.visit-button').trigger('click')
    expect(popup.open).toBe(true)
    expect(open).not.toHaveBeenCalled()

    popup.proceed()
    expect(open).toHaveBeenCalledExactlyOnceWith('https://acme.panelalpha.online', '_blank', 'noopener,noreferrer')
    wrapper.unmount()
  })

  it('opens the site at once without a generated login', async () => {
    const open = vi.spyOn(window, 'open').mockReturnValue(null)
    const { wrapper } = await mountCard({ url: 'https://acme.panelalpha.online', domain: 'acme.panelalpha.online' })

    await wrapper.get('.visit-button').trigger('click')

    expect(useAccessDetailsPopupStore().open).toBe(false)
    expect(open).toHaveBeenCalledExactlyOnceWith('https://acme.panelalpha.online', '_blank', 'noopener,noreferrer')
    wrapper.unmount()
  })
})

// "Why?" was an `<a href="#">` that only a hover opened: a click or a tap changed the address and showed nothing.
describe('SiteDetailsInfoCard Why? links', () => {
  async function clickWhy (link: DOMWrapper<Element>): Promise<MouseEvent> {
    const event = new MouseEvent('click', { bubbles: true, cancelable: true })
    link.element.dispatchEvent(event)
    await flushPromises()
    await nextTick()
    return event
  }

  it.each([
    ['the preview placeholder', '.preview-not-available__text a'],
    ['the overlay text', 'a.why-link'],
  ])('a click on the Why? of %s opens its explanation and does not follow #', async (_name, selector) => {
    const { wrapper } = await mountCard()
    const link = wrapper.get(selector)

    const event = await clickWhy(link)

    expect(event.defaultPrevented).toBe(true)
    const tooltip = document.querySelector(`[id="${CSS.escape(link.attributes('aria-describedby') ?? '')}"]`)
    expect(tooltip?.classList.contains('v-overlay--active')).toBe(true)
    wrapper.unmount()
  })
})
