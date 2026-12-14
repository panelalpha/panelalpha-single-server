import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { postAdminAreaSignIn } from '@/app/shell/shell.api'
import { on as onAppEvent } from '@/shared/events/app-events'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import AdminAreaDropdown from './AdminAreaDropdown.vue'

vi.mock('@/app/shell/shell.api', () => ({ postAdminAreaSignIn: vi.fn() }))

const APP_URL = 'https://admin.example.com'
const DESKTOP = 1440
const NARROW = 800
const width = window.innerWidth

type SingleServer = { has_running_tasks?: boolean, has_uncompleted_imports?: boolean }

async function mountGear ({ edition, locked = false, singleServer = {}, innerWidth = DESKTOP, adminSignedIn = true }: {
  edition: string
  locked?: boolean
  singleServer?: SingleServer
  innerWidth?: number
  /** `/home` `admin`: an admin is signed in to the session ("Login as User" from the Admin Area). */
  adminSignedIn?: boolean
}) {
  setActivePinia(createPinia())
  const app = editionApp(edition, edition === 'single-server-community' ? {} : { admin_area: true })
  useSessionStore().hydrateHome({
    app: { ...app, single_server: { active: true, ...singleServer } },
    user: { email: 'a@b.c' },
    ...(adminSignedIn ? { admin: { app_url: APP_URL } } : {}),
  } as never)
  window.innerWidth = innerWidth
  return mountKit(AdminAreaDropdown, { props: { locked }, attachTo: document.body })
}

const activator = (wrapper: Awaited<ReturnType<typeof mountGear>>) => wrapper.get('[data-testid="shell-admin-activator"]')
const hasMenu = () => document.body.querySelector('.v-overlay__content') !== null

describe('AdminAreaDropdown', () => {
  let opened: unknown[]
  let stop: () => void

  beforeEach(() => {
    vi.useFakeTimers()
    document.body.innerHTML = ''
    opened = []
    stop = onAppEvent('pro-feature-open', key => opened.push(key))
  })

  afterEach(() => {
    stop()
    window.innerWidth = width
    vi.useRealTimers()
  })

  describe.each(['single-server-pro', 'single-server-business'])('unlocked on %s', edition => {
    it('links the gear to the Admin Area on desktop, with no menu and no PRO badge', async () => {
      const wrapper = await mountGear({ edition })
      expect(activator(wrapper).attributes('href')).toBe(APP_URL)
      expect(activator(wrapper).attributes('target')).toBe('_blank')
      expect(activator(wrapper).attributes('rel')).toBe('noopener')
      await activator(wrapper).trigger('mouseenter')
      await vi.advanceTimersByTimeAsync(300)
      expect(hasMenu()).toBe(false)
      expect(wrapper.find('[data-testid="pro-badge"]').exists()).toBe(false)
    })

    it('links the gear to the Admin Area below md as well', async () => {
      const wrapper = await mountGear({ edition, innerWidth: NARROW })
      expect(activator(wrapper).attributes('href')).toBe(APP_URL)
      expect(activator(wrapper).attributes('target')).toBe('_blank')
      expect(activator(wrapper).attributes('rel')).toBe('noopener')
      await activator(wrapper).trigger('click')
      await flushPromises()
      expect(hasMenu()).toBe(false)
    })

    it('shows the dot for running tasks and for uncompleted imports', async () => {
      const tasks = await mountGear({ edition, singleServer: { has_running_tasks: true } })
      expect(activator(tasks).find('.v-badge__badge').isVisible()).toBe(true)
      const imports = await mountGear({ edition, singleServer: { has_uncompleted_imports: true } })
      expect(activator(imports).find('.v-badge__badge').isVisible()).toBe(true)
    })

    it('shows no dot when nothing runs', async () => {
      const wrapper = await mountGear({ edition })
      expect(activator(wrapper).find('.v-badge__badge').isVisible()).toBe(false)
    })

    it('has no aria-label and a click does not open the teaser', async () => {
      const wrapper = await mountGear({ edition })
      expect(activator(wrapper).attributes('aria-label')).toBeUndefined()
      await activator(wrapper).trigger('click')
      await flushPromises()
      expect(opened).toEqual([])
    })
  })

  describe('without an admin in the session (a Community panel upgraded in place)', () => {
    let open: ReturnType<typeof vi.fn>
    let assign: ReturnType<typeof vi.fn>

    beforeEach(() => {
      vi.mocked(postAdminAreaSignIn).mockReset().mockResolvedValue({ url: APP_URL, signedIn: true })
      open = vi.fn().mockReturnValue({ closed: false })
      assign = vi.fn()
      vi.stubGlobal('open', open)
      vi.stubGlobal('location', { ...window.location, assign })
    })

    afterEach(() => {
      vi.unstubAllGlobals()
    })

    it('asks the server for the Admin Area and opens it from the gear', async () => {
      const wrapper = await mountGear({ edition: 'single-server-pro', adminSignedIn: false })
      expect(activator(wrapper).attributes('href')).toBeUndefined()

      await activator(wrapper).trigger('click')
      await flushPromises()

      expect(postAdminAreaSignIn).toHaveBeenCalledTimes(1)
      expect(open).toHaveBeenCalledWith(APP_URL, '_blank')
      expect(assign).not.toHaveBeenCalled()
    })

    it('opens it from the gear below md as well', async () => {
      const wrapper = await mountGear({ edition: 'single-server-pro', adminSignedIn: false, innerWidth: NARROW })
      await activator(wrapper).trigger('click')
      await flushPromises()

      expect(open).toHaveBeenCalledWith(APP_URL, '_blank')
    })

    it('goes there in this tab when the browser blocks the window', async () => {
      open.mockReturnValue(null)
      const wrapper = await mountGear({ edition: 'single-server-pro', adminSignedIn: false })

      await activator(wrapper).trigger('click')
      await flushPromises()

      expect(assign).toHaveBeenCalledWith(APP_URL)
    })

    it('asks nothing while an admin is signed in: the links have the address', async () => {
      const wrapper = await mountGear({ edition: 'single-server-pro' })

      await activator(wrapper).trigger('click')
      await flushPromises()

      expect(postAdminAreaSignIn).not.toHaveBeenCalled()
      expect(open).not.toHaveBeenCalled()
    })
  })

  describe('label animation', () => {
    const label = (wrapper: Awaited<ReturnType<typeof mountGear>>) => wrapper.get('[data-testid="shell-admin-label"]')

    it('opens the label on mouseenter at once', async () => {
      const wrapper = await mountGear({ edition: 'single-server-pro' })
      expect(label(wrapper).classes()).not.toContain('admin-area-btn-text--open')
      await activator(wrapper).trigger('mouseenter')
      expect(label(wrapper).classes()).toContain('admin-area-btn-text--open')
    })

    it('closes the label on mouseleave', async () => {
      const wrapper = await mountGear({ edition: 'single-server-pro' })
      await activator(wrapper).trigger('mouseenter')
      await activator(wrapper).trigger('mouseleave')
      expect(label(wrapper).classes()).not.toContain('admin-area-btn-text--open')
    })

    it('opens the label on keyboard focus and closes it on blur', async () => {
      const wrapper = await mountGear({ edition: 'single-server-pro' })
      const gear = activator(wrapper)
      const matches = gear.element.matches.bind(gear.element)
      vi.spyOn(gear.element, 'matches').mockImplementation(selector => selector === ':focus-visible' ? true : matches(selector))
      await gear.trigger('focusin')
      expect(label(wrapper).classes()).toContain('admin-area-btn-text--open')
      await gear.trigger('focusout')
      expect(label(wrapper).classes()).not.toContain('admin-area-btn-text--open')
    })

    it('does not open the label when focus comes back after a click (not focus-visible)', async () => {
      const wrapper = await mountGear({ edition: 'single-server-pro' })
      const gear = activator(wrapper)
      const matches = gear.element.matches.bind(gear.element)
      vi.spyOn(gear.element, 'matches').mockImplementation(selector => selector === ':focus-visible' ? false : matches(selector))
      await gear.trigger('focusin')
      expect(label(wrapper).classes()).not.toContain('admin-area-btn-text--open')
    })

    it('never opens the label below md', async () => {
      const wrapper = await mountGear({ edition: 'single-server-pro', innerWidth: NARROW })
      await activator(wrapper).trigger('mouseenter')
      expect(label(wrapper).classes()).not.toContain('admin-area-btn-text--open')
    })
  })

  describe('locked (Community)', () => {
    it('has no link, no dot, no PRO badge and no menu', async () => {
      const wrapper = await mountGear({ edition: 'single-server-community', locked: true, singleServer: { has_running_tasks: true } })
      expect(activator(wrapper).attributes('href')).toBeUndefined()
      expect(activator(wrapper).attributes('rel')).toBeUndefined()
      expect(activator(wrapper).attributes('target')).toBeUndefined()
      expect(activator(wrapper).find('.v-badge__badge').isVisible()).toBe(false)
      await activator(wrapper).trigger('mouseenter')
      await vi.advanceTimersByTimeAsync(300)
      expect(wrapper.find('[data-testid="pro-badge"]').exists()).toBe(false)
      expect(wrapper.text()).toContain('appSingleServer.adminAreaDropdown.goTo')
      expect(hasMenu()).toBe(false)
    })

    it('names the gear for assistive tech as a Pro feature', async () => {
      const wrapper = await mountGear({ edition: 'single-server-community', locked: true })
      // The key is new, so the test translator answers with its `defaultValue` (the fixture text is checked by `pro-features-i18n-keys.test.ts`).
      expect(activator(wrapper).attributes('aria-label')).toBe('Admin Area, Pro Feature')
    })

    it('opens the teaser from a click on the gear', async () => {
      const wrapper = await mountGear({ edition: 'single-server-community', locked: true })
      await activator(wrapper).trigger('click')
      expect(opened).toEqual(['admin-area'])
      expect(hasMenu()).toBe(false)
    })
  })
})
