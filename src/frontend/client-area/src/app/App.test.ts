import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { emit } from '@/shared/events/app-events'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import App from './App.vue'
import { homeConnectionFailed } from './router/connection-error'

vi.mock('@/shared/realtime/echo-client', () => ({ echoClient: { connect: vi.fn(async () => undefined), disconnect: vi.fn() } }))
vi.mock('./shell/notifications/notifications.api', () => ({
  fetchNotifications: vi.fn(() => Promise.resolve({ data: [], meta: { total: 0 } })),
  fetchNotificationsPage: vi.fn(),
  markNotificationsAsRead: vi.fn(),
  deleteNotification: vi.fn(),
  deleteAllNotifications: vi.fn(),
}))

const expired = { id: 1, status: 'active', is_trial: true, trial_expiry_at: '2000-01-01T00:00:00Z', plan_upgrade_link: 'https://example.com/up' }
const home = (services: unknown[]) => ({ app: {}, user: { email: 'a@b.c', services } }) as never

async function setup (meta?: Record<string, unknown>) {
  setActivePinia(createPinia())
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/', component: { template: '<div />' }, meta: meta ?? { displayNavbar: true } }],
  })
  await router.push('/')
  const session = useSessionStore()
  const wrapper = await mountKit(App, {
    global: {
      plugins: [router],
      stubs: {
        AppNavbar: true,
        NewInstanceFloatingButton: true,
        // The footer relays the language switch; a stub keeps the test off `PUT /user/language`.
        AppFooter: { emits: ['language-changed'], template: '<footer data-testid="footer" @click="$emit(\'language-changed\')" />' },
      },
    },
  })
  return { session, wrapper }
}

const modalOpen = () => document.body.querySelector('[data-testid="shell-trial-modal"]') !== null

beforeEach(() => {
  document.body.innerHTML = ''
})

describe('App trial modal', () => {
  it('opens on the first /home hydration with an expired trial', async () => {
    const { session } = await setup()
    expect(modalOpen()).toBe(false)
    session.hydrateHome(home([expired]))
    await nextTick()
    await nextTick()
    expect(modalOpen()).toBe(true)
  })

  it('does not open for a second hydration (sign-in after a cold start without session)', async () => {
    const { session } = await setup()
    session.hydrateHome({ app: {} } as never)
    await nextTick()
    session.hydrateHome(home([expired]))
    await nextTick()
    await nextTick()
    expect(modalOpen()).toBe(false)
  })

  it('does not reopen after the language remount', async () => {
    const { session, wrapper } = await setup()
    session.hydrateHome(home([expired]))
    await nextTick()
    await nextTick()
    expect(modalOpen()).toBe(true)

    // Close through the v-model, then remount `v-app` as the footer's language change does.
    const cancel = [...document.body.querySelectorAll('[data-testid="shell-trial-modal"] button')].find(b => b.textContent?.includes('button.cancel'))
    ;(cancel as HTMLElement).click()
    await new Promise(resolve => setTimeout(resolve, 50))
    await nextTick()
    await wrapper.find('[data-testid="footer"]').trigger('click')
    await new Promise(resolve => setTimeout(resolve, 50))
    expect(modalOpen()).toBe(false)
  })

  it('puts disable-shadow on v-app from style.disableShadows of the theme store', async () => {
    const { session, wrapper } = await setup()
    expect(wrapper.find('.v-application').classes()).not.toContain('disable-shadow')
    session.hydrateHome({ app: { theme: { style: { disableShadows: true, darkMode: false } } } } as never)
    await nextTick()
    expect(wrapper.find('.v-application').classes()).toContain('disable-shadow')
  })

  it('renders the trial bar only on a navbar route and the alert manager always', async () => {
    const { session, wrapper } = await setup()
    session.hydrateHome(home([{ ...expired, trial_expiry_at: '2999-01-01T00:00:00Z' }]))
    await nextTick()
    expect(wrapper.find('[data-testid="shell-trial-info"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="shell-alert-manager"]').exists()).toBe(true)
  })

  it('ends the page above the mobile Add Project button, and only where it shows', async () => {
    const width = window.innerWidth
    try {
      window.innerWidth = 375
      const phone = await setup()
      phone.session.hydrateHome(home([]))
      await nextTick()
      expect(phone.wrapper.findComponent({ name: 'NewInstanceFloatingButton' }).exists()).toBe(true)
      expect(phone.wrapper.find('.v-application').classes()).toContain('has-fab')

      window.innerWidth = 1440
      const desktop = await setup()
      desktop.session.hydrateHome(home([]))
      await nextTick()
      expect(desktop.wrapper.findComponent({ name: 'NewInstanceFloatingButton' }).exists()).toBe(false)
      expect(desktop.wrapper.find('.v-application').classes()).not.toContain('has-fab')
    } finally {
      window.innerWidth = width
    }
  })

  it('shows the shell footer to a signed-in user, but not on a route with hideShellFooter (the wizard)', async () => {
    const shown = await setup()
    shown.session.hydrateHome(home([]))
    await nextTick()
    expect(shown.wrapper.find('[data-testid="footer"]').exists()).toBe(true)
    expect(shown.wrapper.find('.v-application').classes()).toContain('has-shell-footer')

    const hidden = await setup({ displayNavbar: false, hideShellFooter: true })
    hidden.session.hydrateHome(home([]))
    await nextTick()
    expect(hidden.wrapper.find('[data-testid="footer"]').exists()).toBe(false)
    expect(hidden.wrapper.find('.v-application').classes()).not.toContain('has-shell-footer')
  })
})

describe('App demo shell', () => {
  it('shows the feedback button and the demo footer in place of the bottom inset on a demo panel', async () => {
    const { session, wrapper } = await setup()
    session.hydrateHome({ app: { demo_mode: true }, user: { email: 'a@b.c', services: [] } } as never)
    await nextTick()
    expect(wrapper.find('[data-testid="shell-demo-feedback"]').attributes('href')).toBe('mailto:feedback@panelalpha.com?subject=PanelAlpha%20Demo%20Feedback')
    expect(wrapper.find('[data-testid="shell-demo-footer"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="shell-bottom-inset"]').exists()).toBe(false)
  })

  it('shows neither on another panel', async () => {
    const { session, wrapper } = await setup()
    session.hydrateHome(home([]))
    await nextTick()
    expect(wrapper.find('[data-testid="shell-demo-feedback"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="shell-demo-footer"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="shell-bottom-inset"]').exists()).toBe(true)
  })
})

describe('App document title', () => {
  it('recomputes document.title on the document-title-update event', async () => {
    const { session } = await setup()
    session.hydrateHome({ app: { name: 'Before' } } as never)
    await nextTick()
    expect(document.title).toBe('Before')
    session.home!.app.name = 'After'
    emit('document-title-update')
    expect(document.title).toBe('After')
  })
})

describe('App connection error', () => {
  it('shows only the connection-error page, without the shell, when the boot /home failed', async () => {
    homeConnectionFailed.value = true
    try {
      const { wrapper } = await setup()
      expect(wrapper.find('[data-testid="connection-error"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="shell-routed-view"]').exists()).toBe(false)
      wrapper.unmount()
    } finally {
      homeConnectionFailed.value = false
    }
  })

  it('shows the shell otherwise', async () => {
    const { wrapper } = await setup()
    expect(wrapper.find('[data-testid="connection-error"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="shell-routed-view"]').exists()).toBe(true)
    wrapper.unmount()
  })
})
