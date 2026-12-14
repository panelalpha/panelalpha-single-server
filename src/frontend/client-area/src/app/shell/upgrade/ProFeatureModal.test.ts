import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { startUpgrade } from '@/entities/hub/hub.api'
import { emit, resetAppEvents } from '@/shared/events/app-events'
import { mountKit } from '@/test/mount-kit'
import ProFeatureModal from './ProFeatureModal.vue'
import { requestUpgradeModal, takeUpgradeRequest } from './upgrade-request'

vi.mock('@/entities/hub/hub.api', () => ({
  startUpgrade: vi.fn(),
}))

const byId = (id: string) => document.body.querySelector<HTMLElement>(`[data-testid="${CSS.escape(id)}"]`)

// The overlay stays in the DOM while it fades out, so "closed" is no active overlay.
const isOpen = () => document.body.querySelector('.v-overlay--active') !== null

async function openModal () {
  const wrapper = await mountKit(ProFeatureModal, { attachTo: document.body })
  emit('pro-feature-open', 'admin-area')
  await nextTick()
  await nextTick()
  return wrapper
}

beforeEach(() => {
  setActivePinia(createPinia())
  vi.resetAllMocks()
  document.body.innerHTML = ''
})

afterEach(() => {
  resetAppEvents()
})

describe('ProFeatureModal', () => {
  it('stays closed until a locked control asks for it', async () => {
    await mountKit(ProFeatureModal, { attachTo: document.body })
    expect(byId('pro-feature-modal')).toBeNull()
  })

  it('shows the Admin Area teaser: 640px, screenshot, heading, eight items with plan badges, no plan line, the pricing link', async () => {
    await openModal()
    const modal = byId('pro-feature-modal')!
    expect(modal).not.toBeNull()
    expect(modal.classList.contains('card-width-640')).toBe(true)
    expect(modal.textContent).toContain('Admin Area')
    expect(modal.textContent).toContain('Manage the whole panel from one place')
    const preview = modal.querySelector<HTMLImageElement>('[data-testid="pro-feature-preview"]')
    expect(preview?.getAttribute('src')).toBeTruthy()
    expect(preview?.getAttribute('alt')).toBe('The dashboard of the PanelAlpha Admin Area with the number of projects, users and services')
    expect(modal.querySelector('.pro-feature-details__heading')?.textContent).toContain('What You Get in the Admin Area')
    const items = [...modal.querySelectorAll('[data-testid="pro-feature-highlights"] li')]
    expect(items).toHaveLength(8)
    expect(items.map(li => li.querySelector('.pro-feature-details__name')?.textContent?.replace(/\s+/g, ' ').trim().replace(/ (Pro|Business)$/, ''))).toEqual([
      'Users and Admins',
      'Projects and Services',
      'Activity Logs',
      'Integrations',
      'API and MCP Access',
      'Hosting Plans',
      'White-label Branding',
      'Stripe Integration',
    ])
    expect(modal.querySelectorAll('[data-testid="pro-feature-highlights"] .pro-badge--pro')).toHaveLength(5)
    expect(modal.querySelectorAll('[data-testid="pro-feature-highlights"] .pro-badge--business')).toHaveLength(3)
    expect(modal.textContent).not.toContain('Included in Pro and Business')
    expect(modal.querySelector('.feature-checks')).toBeNull()
    const link = modal.querySelector<HTMLAnchorElement>('a[href="https://panelalpha.com/pricing/"]')
    expect(link?.getAttribute('target')).toBe('_blank')
    expect(link?.getAttribute('rel')).toBe('noopener noreferrer')
    expect(byId('pro-feature-upgrade')?.textContent?.trim()).toBe('Upgrade')
    expect(byId('pro-feature-cancel')?.textContent).toContain('Not Now')
  })

  it('keeps the old body for the project sharing teaser: 560px, plan line, two points, no screenshot, no grid', async () => {
    await mountKit(ProFeatureModal, { attachTo: document.body })
    emit('pro-feature-open', 'project-sharing')
    await nextTick()
    await nextTick()
    const modal = byId('pro-feature-modal')!
    expect(modal.classList.contains('card-width-560')).toBe(true)
    expect(modal.classList.contains('card-width-640')).toBe(false)
    expect(modal.querySelector('[data-testid="pro-feature-preview"]')).toBeNull()
    expect(modal.querySelector('[data-testid="pro-feature-highlights"]')).toBeNull()
    expect(modal.textContent).toContain('Included in Pro and Business')
    expect(modal.querySelectorAll('.feature-checks li')).toHaveLength(2)
  })

  it('goes to the order page on Upgrade, and stays open until the page leaves', async () => {
    const answer = new Promise<{ url: string }>(() => {})
    vi.mocked(startUpgrade).mockReturnValue(answer)
    await openModal()
    byId('pro-feature-upgrade')!.click()
    await flushPromises()
    byId('pro-feature-cancel')!.click()
    await flushPromises()
    expect(startUpgrade).toHaveBeenCalledTimes(1)
    expect(isOpen()).toBe(true)
  })

  it('opens on mount after a direct /upgrade asked for it before the modal was there', async () => {
    requestUpgradeModal()
    await mountKit(ProFeatureModal, { attachTo: document.body })
    await nextTick()
    expect(byId('pro-feature-modal')!.textContent).toContain('Admin Area')
    expect(takeUpgradeRequest()).toBe(false)
  })

  it('gives the focus back to the control that opened it', async () => {
    const gear = document.createElement('button')
    document.body.append(gear)
    gear.focus()
    const wrapper = await openModal()
    const dialog = wrapper.findComponent({ name: 'AppDialog' })

    byId('pro-feature-cancel')!.click()
    await flushPromises()
    // The dialog fires `after-leave` when its transition ends; jsdom has no transitions, so it is emitted here.
    dialog.vm.$emit('after-leave')
    expect(document.activeElement).toBe(gear)
  })

  it('closes on Not now without an order', async () => {
    await openModal()
    byId('pro-feature-cancel')!.click()
    await flushPromises()
    expect(startUpgrade).not.toHaveBeenCalled()
    expect(isOpen()).toBe(false)
  })
})
