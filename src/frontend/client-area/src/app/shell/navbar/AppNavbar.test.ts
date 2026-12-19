import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it } from 'vitest'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { VApp } from 'vuetify/components'
import ProFeatureModal from '@/app/shell/upgrade/ProFeatureModal.vue'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import AppNavbar from './AppNavbar.vue'

const APP_URL = 'https://admin.example.com'

// The navbar decides whether the Admin Area gear is there (`admin_area`); the gear itself is AdminAreaDropdown.test.ts.
async function mountNavbar ({ edition, admin, demo = false }: { edition: string, admin: boolean, demo?: boolean }) {
  setActivePinia(createPinia())
  useSessionStore().hydrateHome({
    // The backend turns `admin_area` on for an admin signed in to the session and sends `admin` with the Admin Area's address.
    app: { ...editionApp(edition, { admin_area: admin }), demo_mode: demo },
    user: { email: 'client@example.com' },
    ...(admin ? { admin: { email: 'admin@example.com', app_url: APP_URL } } : {}),
  } as never)
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/', component: { render: () => null } }] })
  await router.push('/')
  const Host = defineComponent({ render: () => h(VApp, null, () => h(AppNavbar)) })
  return mountKit(Host, {
    global: {
      plugins: [router],
      stubs: {
        AddNewInstanceButton: true,
        HubStatusMenu: true,
        NavbarTopNavigation: true,
        NotificationsDropdown: true,
        ProFeatureModal: true,
        UserInfoDropdown: true,
      },
    },
  })
}

const gear = (wrapper: Awaited<ReturnType<typeof mountNavbar>>) => wrapper.find('[data-testid="shell-admin-activator"]')

describe('AppNavbar Admin Area gear on the paid editions', () => {
  beforeEach(() => {
    document.body.innerHTML = ''
  })

  describe.each(['single-server-pro', 'single-server-business', 'multi-server-business'])('%s', edition => {
    it('shows an admin the gear, linked to the Admin Area', async () => {
      const wrapper = await mountNavbar({ edition, admin: true })
      expect(gear(wrapper).exists()).toBe(true)
      expect(gear(wrapper).attributes('href')).toBe(APP_URL)
      expect(gear(wrapper).attributes('aria-label')).toBeUndefined()
    })

    it('shows a client who is not an admin no gear and no upsell', async () => {
      const wrapper = await mountNavbar({ edition, admin: false })
      expect(gear(wrapper).exists()).toBe(false)
      expect(wrapper.findComponent(ProFeatureModal).exists()).toBe(false)
    })
  })
})

describe('AppNavbar on the public demo', () => {
  it('links a demo panel to the PanelAlpha website', async () => {
    const wrapper = await mountNavbar({ edition: 'single-server-pro', admin: false, demo: true })
    expect(wrapper.find('[data-testid="shell-demo-website"]').attributes('href')).toBe('https://www.panelalpha.com/')
  })

  it('has no website link on another panel', async () => {
    const wrapper = await mountNavbar({ edition: 'single-server-pro', admin: false })
    expect(wrapper.find('[data-testid="shell-demo-website"]').exists()).toBe(false)
  })
})
