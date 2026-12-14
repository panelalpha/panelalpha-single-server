import type { HubStatus } from '@/entities/hub/hub.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { rememberHubStatus } from '@/entities/hub/hub-status-cache'
import { getHubStatus } from '@/entities/hub/hub.api'
import { on, resetAppEvents } from '@/shared/events/app-events'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import HubStatusMenu from './HubStatusMenu.vue'

vi.mock('@/entities/hub/hub.api', () => ({ getHubStatus: vi.fn() }))

// `xlAndUp` is a media query of the window; jsdom has none, so the width is set per test.
function setWidth (width: number) {
  vi.stubGlobal('innerWidth', width)
  window.dispatchEvent(new Event('resize'))
}

// Vuetify puts `v-overlay--active` on the overlay root and the content class (`hub-menu`) on its content element.
const activeMenu = () => document.body.querySelector('.v-overlay--active .hub-menu')

const byId = (id: string) => document.body.querySelector<HTMLElement>(`[data-testid="${CSS.escape(id)}"]`)

async function mountMenu (options: { app?: Record<string, unknown>, status?: HubStatus | Error, width?: number } = {}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:pathMatch(.*)*', component: { template: '<div />' } }] })
  await router.push('/')
  const session = useSessionStore()
  session.hydrateHome({ app: { ...editionApp('single-server-community'), hub_paired: false, ...options.app }, user: { email: 'a@b.c' } } as never)
  const status = options.status ?? { paired: false }
  if (status instanceof Error) {
    vi.mocked(getHubStatus).mockRejectedValue(status)
  } else {
    vi.mocked(getHubStatus).mockResolvedValue(status)
  }
  setWidth(options.width ?? 1400)
  const wrapper = await mountKit(HubStatusMenu, { global: { plugins: [pinia, router] }, attachTo: document.body })
  await flushPromises()
  return { wrapper, session }
}

async function openMenu (wrapper: Awaited<ReturnType<typeof mountMenu>>['wrapper']) {
  await wrapper.get('[data-testid="shell-hub-status"]').trigger('click')
  await flushPromises()
  await nextTick()
}

beforeEach(() => {
  document.body.innerHTML = ''
  sessionStorage.clear()
  vi.mocked(getHubStatus).mockReset()
})

afterEach(() => {
  resetAppEvents()
  vi.unstubAllGlobals()
})

describe('HubStatusMenu pill', () => {
  it('reads "Hub | Community" from 1200 px up, with a dot of the state', async () => {
    const { wrapper } = await mountMenu({ width: 1400 })
    const pill = wrapper.get('[data-testid="shell-hub-status"]')
    expect(pill.classes()).not.toContain('hub-pill--compact')
    expect(pill.classes()).toContain('ml-4')
    expect(pill.text()).toContain('Hub')
    expect(pill.text()).toContain('Community')
    expect(pill.find('.hub-pill__sep').exists()).toBe(true)
    expect(pill.get('.hub-dot').classes()).toContain('hub-dot--off')
    expect(pill.attributes('aria-label')).toBe('PanelAlpha Hub: Not Connected')
  })

  it('is a dot-only button below 1200 px', async () => {
    const { wrapper } = await mountMenu({ width: 800 })
    const pill = wrapper.get('[data-testid="shell-hub-status"]')
    expect(pill.classes()).toContain('hub-pill--compact')
    expect(pill.classes()).toContain('ml-2')
    expect(pill.text()).toBe('')
    expect(pill.find('.hub-pill__license').exists()).toBe(false)
    expect(pill.find('.hub-dot').exists()).toBe(true)
  })

  it('leaves the license name out without upgrade', async () => {
    const { wrapper } = await mountMenu({ app: editionApp('single-server-community', { upgrade: false }) })
    expect(wrapper.find('.hub-pill__license').exists()).toBe(false)
    expect(wrapper.find('.hub-pill__sep').exists()).toBe(false)
  })

  it('has a green dot when connected', async () => {
    const { wrapper } = await mountMenu({ app: { hub_paired: true }, status: { paired: true } })
    expect(wrapper.get('.hub-dot').classes()).toContain('hub-dot--connected')
  })
})

describe('HubStatusMenu popover', () => {
  it('connected: text, the account, Open Hub for an http(s) address and Manage in Settings', async () => {
    const { wrapper } = await mountMenu({ app: { hub_paired: true }, status: { paired: true, account_name: 'Anna', hub_url: 'https://hub.example.com/account' } })
    await openMenu(wrapper)
    expect(byId('shell-hub-menu')).not.toBeNull()
    expect(byId('shell-hub-badge')!.textContent).toBe('Connected')
    expect(byId('shell-hub-menu')!.textContent).toContain('This server is connected to your Hub account.')
    expect(byId('shell-hub-account')!.textContent).toBe('Anna')
    const open = byId('shell-hub-open') as HTMLAnchorElement
    expect(open.getAttribute('href')).toBe('https://hub.example.com/account')
    expect(open.getAttribute('target')).toBe('_blank')
    expect(open.getAttribute('rel')).toBe('noopener noreferrer')
    expect(byId('shell-hub-settings')!.getAttribute('href')).toBe('/settings')
  })

  it('connected: no Open Hub for a missing or non-http address, no account row without a name', async () => {
    for (const hub_url of [null, 'javascript:alert(1)', 'ftp://hub.example.com']) {
      document.body.innerHTML = ''
      const { wrapper } = await mountMenu({ app: { hub_paired: true }, status: { paired: true, hub_url } })
      await openMenu(wrapper)
      expect(byId('shell-hub-open')).toBeNull()
      expect(byId('shell-hub-account')).toBeNull()
      expect(byId('shell-hub-settings')).not.toBeNull()
      wrapper.unmount()
    }
  })

  it('connected: says when the Hub refuses this server for its clock, and nothing while it accepts it', async () => {
    const { wrapper } = await mountMenu({ app: { hub_paired: true }, status: { paired: true, account_name: 'Anna', clock_skew_seconds: 259_200 } })
    await openMenu(wrapper)
    expect(byId('shell-hub-badge')!.textContent).toBe('Connected')
    expect(byId('shell-hub-clock-skew')!.textContent).toContain('its clock is 3 days ahead')
    expect(byId('shell-hub-clock-skew')!.textContent).toContain('The connection is kept')
    wrapper.unmount()

    document.body.innerHTML = ''
    const accepted = await mountMenu({ app: { hub_paired: true }, status: { paired: true, account_name: 'Anna', clock_skew_seconds: null } })
    await openMenu(accepted.wrapper)
    expect(byId('shell-hub-clock-skew')).toBeNull()
  })

  it('not connected: the four benefits with hints and Connect with Hub', async () => {
    const { wrapper } = await mountMenu()
    await openMenu(wrapper)
    expect(byId('shell-hub-badge')!.textContent).toBe('Not Connected')
    const hub = byId('shell-hub-menu')!.querySelector('.hub-card')!
    expect(hub.querySelectorAll('.feature-checks li')).toHaveLength(4)
    expect(hub.querySelectorAll('.feature-checks__hint')).toHaveLength(4)
    const connect = byId('shell-hub-connect') as HTMLAnchorElement
    expect(connect.textContent).toContain('Connect with Hub')
    expect(connect.getAttribute('href')).toBe('/settings')
  })

  it('error: the text, and Check again fetches the status once more', async () => {
    const { wrapper } = await mountMenu({ status: new Error('offline') })
    expect(wrapper.get('.hub-dot').classes()).toContain('hub-dot--error')
    await openMenu(wrapper)
    expect(byId('shell-hub-badge')!.textContent).toBe('Not checked')
    expect(byId('shell-hub-error')).not.toBeNull()
    vi.mocked(getHubStatus).mockClear()
    vi.mocked(getHubStatus).mockResolvedValue({ paired: true })
    byId('shell-hub-retry')!.click()
    await flushPromises()
    expect(getHubStatus).toHaveBeenCalledTimes(1)
    expect(byId('shell-hub-error')).toBeNull()
    expect(byId('shell-hub-badge')!.textContent).toBe('Connected')
  })

  it('keeps the known state when a refetch fails, and shows the error only before any answer', async () => {
    const { wrapper } = await mountMenu({ app: { hub_paired: true }, status: { paired: true, account_name: 'Acme' } })
    vi.mocked(getHubStatus).mockRejectedValue(new Error('Too many attempts.'))
    await openMenu(wrapper)
    expect(getHubStatus).toHaveBeenCalledTimes(2)
    expect(wrapper.get('.hub-dot').classes()).toContain('hub-dot--connected')
    expect(byId('shell-hub-badge')!.textContent).toBe('Connected')
    expect(byId('shell-hub-account')!.textContent).toContain('Acme')
    expect(byId('shell-hub-error')).toBeNull()
  })

  it('shows a skeleton while the first answer is on its way', async () => {
    vi.mocked(getHubStatus).mockReturnValue(new Promise(() => {}))
    const pinia = createPinia()
    setActivePinia(pinia)
    const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/:pathMatch(.*)*', component: { template: '<div />' } }] })
    await router.push('/')
    useSessionStore().hydrateHome({ app: editionApp('single-server-community'), user: { email: 'a@b.c' } } as never)
    const wrapper = await mountKit(HubStatusMenu, { global: { plugins: [pinia, router] }, attachTo: document.body })
    await openMenu(wrapper)
    expect(wrapper.get('.hub-dot').classes()).toContain('hub-dot--loading')
    expect(byId('shell-hub-badge')!.textContent).toBe('Checking')
    expect(byId('shell-hub-menu')!.querySelector('.v-skeleton-loader')).not.toBeNull()
  })

  it('fetches on mount and on each open', async () => {
    const { wrapper } = await mountMenu()
    expect(getHubStatus).toHaveBeenCalledTimes(1)
    await openMenu(wrapper)
    expect(getHubStatus).toHaveBeenCalledTimes(2)
  })

  it('uses the status kept for the tab session on a page load, and fetches on open', async () => {
    // Every page has the pill: a page load reading the status each time went past its limit with a few tabs open (429).
    rememberHubStatus({ paired: true, account_name: 'Anna' })
    const { wrapper } = await mountMenu({ app: { hub_paired: true } })
    expect(getHubStatus).not.toHaveBeenCalled()
    expect(wrapper.get('.hub-dot').classes()).toContain('hub-dot--connected')

    vi.mocked(getHubStatus).mockResolvedValue({ paired: true, account_name: 'Anna' })
    await openMenu(wrapper)
    expect(getHubStatus).toHaveBeenCalledTimes(1)
    expect(byId('shell-hub-menu')!.textContent).toContain('Anna')
  })

  it('fetches on a page load when the kept status disagrees with /home app.hub_paired', async () => {
    rememberHubStatus({ paired: false })
    const { wrapper } = await mountMenu({ app: { hub_paired: true }, status: { paired: true } })
    expect(getHubStatus).toHaveBeenCalledTimes(1)
    expect(wrapper.get('.hub-dot').classes()).toContain('hub-dot--connected')
  })

  it('fetches again when /home app.hub_paired changes (a Disconnect in Settings)', async () => {
    const { wrapper, session } = await mountMenu({ app: { hub_paired: true }, status: { paired: true } })
    expect(wrapper.get('.hub-dot').classes()).toContain('hub-dot--connected')
    vi.mocked(getHubStatus).mockResolvedValue({ paired: false })
    session.hydrateHome({ app: { ...editionApp('single-server-community'), hub_paired: false }, user: { email: 'a@b.c' } } as never)
    await flushPromises()
    expect(getHubStatus).toHaveBeenCalledTimes(2)
    expect(wrapper.get('.hub-dot').classes()).toContain('hub-dot--off')
  })
})

describe('HubStatusMenu License part', () => {
  it('lists the five points with Pro or Business tags, Upgrade and Compare all plans', async () => {
    const { wrapper } = await mountMenu()
    await openMenu(wrapper)
    const license = byId('shell-license')!
    expect(license.textContent).toContain('Community is free. Pro and Business add:')
    expect(license.textContent).toContain('Community')
    const lines = [...license.querySelectorAll('.feature-checks li')].map(li => li.textContent?.replace(/\s+/g, ' ').trim())
    expect(lines).toEqual([
      'Unlimited users and admins Pro',
      'Project sharing and custom privileges Pro',
      'DNS management with 5 integrations Pro',
      'White-label Branding Business',
      'Stripe Integration Business',
    ])
    const compare = byId('shell-license-compare') as HTMLAnchorElement
    expect(compare.getAttribute('href')).toBe('https://panelalpha.com/pricing/')
    expect(compare.getAttribute('target')).toBe('_blank')
    expect(compare.getAttribute('rel')).toBe('noopener noreferrer')
  })

  it('is absent without the upgrade capability', async () => {
    const { wrapper } = await mountMenu({ app: editionApp('single-server-community', { upgrade: false }) })
    await openMenu(wrapper)
    expect(byId('shell-hub-menu')).not.toBeNull()
    expect(byId('shell-license')).toBeNull()
  })

  it('Upgrade closes the menu and opens the Admin Area popup', async () => {
    const onUpgrade = vi.fn()
    on('pro-feature-open', onUpgrade)
    const { wrapper } = await mountMenu()
    await openMenu(wrapper)
    expect(activeMenu()).not.toBeNull()
    byId('shell-license-upgrade')!.click()
    await flushPromises()
    expect(onUpgrade).toHaveBeenCalledExactlyOnceWith('admin-area')
    expect(activeMenu()).toBeNull()
  })

  it('Manage in Settings closes the menu', async () => {
    const { wrapper } = await mountMenu({ app: { hub_paired: true }, status: { paired: true } })
    await openMenu(wrapper)
    expect(activeMenu()).not.toBeNull()
    byId('shell-hub-settings')!.click()
    await flushPromises()
    expect(activeMenu()).toBeNull()
  })
})
