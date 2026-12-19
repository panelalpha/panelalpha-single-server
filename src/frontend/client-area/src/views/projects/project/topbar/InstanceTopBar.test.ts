import type { RawInstance } from '@/entities/project/instance-resource'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { getCollaborationLink } from '@/entities/project/collaboration-link.api'
import { toInstanceResource } from '@/entities/project/instance-resource'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { on as onAppEvent, resetAppEvents } from '@/shared/events/app-events'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import InstanceTopBar from './InstanceTopBar.vue'

vi.mock('@/entities/project/collaboration-link.api', () => ({ getCollaborationLink: vi.fn() }))

const ALL = [
  'general.manage_shared_access',
  'general.collaboration',
  'general.copy_instance',
  'general.delete_instance',
  'wordpress.update',
  'wordpress.clear_cache',
]

function raw (overrides: Partial<RawInstance> = {}): RawInstance {
  return {
    id: 7,
    type: 'wordpress',
    app_type: 'wordpress',
    name: 'Acme',
    url: 'https://acme.example.com',
    domain: 'acme.example.com',
    service_status: 'active',
    staging: false,
    staging_apps: [],
    labels: [],
    created_at: '2026-08-26T12:00:00.000Z',
    version: '7.1.4',
    update_details: { available_updates: [] },
    status: 'active',
    async_status: { installation: 'finished' },
    privileges: ALL,
    shared_access: [],
    plan_settings: { copy_instance_allowed: true },
    ...overrides,
  } as RawInstance
}

// `edition` adds that edition's capability map (`upgrade` is on in Community only); without it the home has no capabilities.
async function mountTopBar (atarimEnabled: boolean, overrides: Partial<RawInstance> = {}, edition?: string) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.home = {
    app: { ...(edition ? editionApp(edition) : {}), single_server: { active: false }, integrations: { atarim_enabled: atarimEnabled } },
    user: { services: [] },
  } as never
  const instance = toInstanceResource(raw(overrides), session.home)
  const host = document.createElement('div')
  document.body.append(host)
  const wrapper = await mountKit(InstanceTopBar, {
    props: { instance, fetching: false },
    attachTo: host,
    global: {
      plugins: [pinia],
      stubs: { TopBarSubinstanceBar: true, TopBarTitle: true, InstanceTopBarTabs: true, SharesLabelBig: true },
    },
  })
  return { wrapper, instance }
}

function testIds (root: ParentNode, prefix: string): Array<string | undefined> {
  return [...root.querySelectorAll<HTMLElement>(`[data-testid^="${CSS.escape(prefix)}"]`)].map(element => element.dataset.testid)
}

async function openMore (wrapper: Awaited<ReturnType<typeof mountTopBar>>['wrapper']): Promise<HTMLElement> {
  await wrapper.get('[data-testid="top-bar-more"]').trigger('click')
  await flushPromises()
  return document.body.querySelector<HTMLElement>('[data-testid="top-bar-more-menu"]')!
}

describe('InstanceTopBar', () => {
  const width = window.innerWidth

  beforeEach(() => {
    vi.resetAllMocks()
    resetAppEvents()
    window.innerWidth = 1600
  })

  afterEach(() => {
    window.innerWidth = width
    document.body.innerHTML = ''
  })

  it('lists every button in the row and has no Collaborate or "more" menu while Atarim is off (layout B)', async () => {
    const { wrapper } = await mountTopBar(false)

    expect(wrapper.find('[data-testid="top-bar-collaborate"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="top-bar-more"]').exists()).toBe(false)
    for (const id of ['top-bar-share', 'top-bar-copy', 'top-bar-update', 'top-bar-cache', 'top-bar-delete']) {
      expect(wrapper.find(`[data-testid="${id}"]`).exists()).toBe(true)
    }
    wrapper.unmount()
  })

  it('offers Preview, Staging and Copy on every server type, WP Cloud and cPanel included, as 1.x did', async () => {
    const privileges = [...ALL, 'general.create_staging', 'general.preview_instance']
    for (const type of ['panelalpha', 'wp-cloud', 'cpanel']) {
      const { wrapper } = await mountTopBar(false, { privileges, hosting_server_type: type }, 'multi-server-business')
      for (const id of ['top-bar-preview', 'top-bar-staging', 'top-bar-copy']) {
        expect(wrapper.find(`[data-testid="${id}"]`).exists(), `${type} ${id}`).toBe(true)
      }
      wrapper.unmount()
    }
  })

  it('shows Collaborate and Clear cache in the row and moves the rest into the "more" menu while Atarim is on (layout A)', async () => {
    const { wrapper } = await mountTopBar(true)

    expect(wrapper.find('[data-testid="top-bar-collaborate"]').text()).toContain('button.collaborate')
    expect(wrapper.find('[data-testid="top-bar-cache"]').exists()).toBe(true)
    for (const id of ['top-bar-share', 'top-bar-copy', 'top-bar-update', 'top-bar-delete']) {
      expect(wrapper.find(`[data-testid="${id}"]`).exists()).toBe(false)
    }

    const menu = await openMore(wrapper)
    expect(testIds(menu, 'top-bar-more-')).toEqual(['top-bar-more-share', 'top-bar-more-copy', 'top-bar-more-update', 'top-bar-more-delete'])
    wrapper.unmount()
  })

  it('opens the Atarim link of the project in a new tab from Collaborate', async () => {
    vi.mocked(getCollaborationLink).mockResolvedValue('https://atarim.example/collaborate')
    const open = vi.spyOn(window, 'open').mockReturnValue(null)
    const { wrapper } = await mountTopBar(true)

    await wrapper.get('[data-testid="top-bar-collaborate"]').trigger('click')
    await flushPromises()

    expect(getCollaborationLink).toHaveBeenCalledWith(7)
    expect(open).toHaveBeenCalledWith('https://atarim.example/collaborate', '_blank')
    open.mockRestore()
    wrapper.unmount()
  })

  it('shows the error of a refused collaboration link as an alert', async () => {
    vi.mocked(getCollaborationLink).mockRejectedValue({ response: { data: { message: 'Forbidden.' } } })
    const { wrapper } = await mountTopBar(true)

    await wrapper.get('[data-testid="top-bar-collaborate"]').trigger('click')
    await flushPromises()

    expect(useAlertsStore().activeAlerts.map(alert => alert.errorMessage)).toEqual(['Forbidden.'])
    wrapper.unmount()
  })

  it('hides Collaborate without the collaboration privilege, and disables it for an inactive project', async () => {
    const { wrapper } = await mountTopBar(true, { privileges: ALL.filter(privilege => privilege !== 'general.collaboration') })
    expect(wrapper.find('[data-testid="top-bar-collaborate"]').exists()).toBe(false)
    wrapper.unmount()

    const { wrapper: inactive } = await mountTopBar(true, { status: 'suspended', service_status: 'suspended' })
    expect(inactive.get('[data-testid="top-bar-collaborate"]').attributes('disabled')).toBeDefined()
    inactive.unmount()
  })

  it('emits each menu action with the project and closes the menu first', async () => {
    const { wrapper, instance } = await mountTopBar(true)

    const events = [
      ['top-bar-more-share', 'action-button-share'],
      ['top-bar-more-copy', 'action-button-copy'],
      ['top-bar-more-delete', 'action-button-delete'],
    ] as const
    for (const [testId, event] of events) {
      const menu = await openMore(wrapper)
      menu.querySelector<HTMLElement>(`[data-testid="${CSS.escape(testId)}"]`)!.click()
      await flushPromises()
      expect(wrapper.emitted(event)).toEqual([[instance]])
      expect(document.body.querySelector('[data-testid="top-bar-more-menu"]')?.closest('.v-overlay--active') ?? null).toBeNull()
    }
    wrapper.unmount()
  })

  it('keeps Update in the menu disabled while no update is available, and emits it once one is', async () => {
    const { wrapper } = await mountTopBar(true)
    let menu = await openMore(wrapper)
    expect(menu.querySelector('[data-testid="top-bar-more-update"]')!.classList.contains('v-list-item--disabled')).toBe(true)
    wrapper.unmount()

    const { wrapper: updatable, instance } = await mountTopBar(true, { update_details: { available_updates: ['7.2.0'] } })
    menu = await openMore(updatable)
    const update = menu.querySelector<HTMLElement>('[data-testid="top-bar-more-update"]')!
    expect(update.classList.contains('v-list-item--disabled')).toBe(false)
    update.click()
    await flushPromises()
    expect(updatable.emitted('action-button-update')).toEqual([[instance]])
    updatable.unmount()
  })

  it('has no "more" menu when none of its actions is allowed', async () => {
    const { wrapper } = await mountTopBar(true, { privileges: ['general.collaboration'] })

    expect(wrapper.find('[data-testid="top-bar-collaborate"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="top-bar-more"]').exists()).toBe(false)
    wrapper.unmount()
  })

  describe('Share in Community (the Pro teaser)', () => {
    const NO_SHARE = ALL.filter(privilege => privilege !== 'general.manage_shared_access')
    const share = (wrapper: Awaited<ReturnType<typeof mountTopBar>>['wrapper']) => wrapper.find('[data-testid="top-bar-share"]')
    const locked = (wrapper: Awaited<ReturnType<typeof mountTopBar>>['wrapper']) => wrapper.find('[data-testid="top-bar-share-locked"]')

    it('shows the locked Share with a PRO badge, and no real Share, when Community has no share privilege', async () => {
      const { wrapper } = await mountTopBar(false, { privileges: NO_SHARE }, 'single-server-community')

      expect(locked(wrapper).exists()).toBe(true)
      expect(locked(wrapper).text()).toContain('button.share')
      expect(locked(wrapper).attributes('aria-label')).toBe('Share, Pro Feature')
      expect(wrapper.find('.top-bar__locked [data-testid="pro-badge"]').exists()).toBe(true)
      // The button label already says "Pro feature", so a screen reader skips the badge.
      expect(wrapper.get('.top-bar__locked [data-testid="pro-badge"]').attributes('aria-hidden')).toBe('true')
      expect(share(wrapper).exists()).toBe(false)
      wrapper.unmount()
    })

    it('opens the sharing teaser from the locked Share', async () => {
      const opened: unknown[] = []
      onAppEvent('pro-feature-open', key => opened.push(key))
      const { wrapper } = await mountTopBar(false, { privileges: NO_SHARE }, 'single-server-community')

      await locked(wrapper).trigger('click')

      expect(opened).toEqual(['project-sharing'])
      expect(wrapper.emitted('action-button-share')).toBeUndefined()
      wrapper.unmount()
    })

    it('shows the real Share only, with no badge, when Community has the share privilege', async () => {
      const { wrapper } = await mountTopBar(false, {}, 'single-server-community')

      expect(share(wrapper).exists()).toBe(true)
      expect(locked(wrapper).exists()).toBe(false)
      expect(wrapper.find('[data-testid="pro-badge"]').exists()).toBe(false)
      wrapper.unmount()
    })

    it('keeps the real Share of a paid client and shows no badge', async () => {
      const { wrapper } = await mountTopBar(false, {}, 'single-server-pro')

      expect(share(wrapper).exists()).toBe(true)
      expect(locked(wrapper).exists()).toBe(false)
      expect(wrapper.find('[data-testid="pro-badge"]').exists()).toBe(false)
      wrapper.unmount()
    })

    it('shows neither Share nor the lock to a paid client without the share privilege', async () => {
      const { wrapper } = await mountTopBar(false, { privileges: NO_SHARE }, 'single-server-pro')

      expect(share(wrapper).exists()).toBe(false)
      expect(locked(wrapper).exists()).toBe(false)
      expect(wrapper.find('[data-testid="pro-badge"]').exists()).toBe(false)
      wrapper.unmount()
    })

    it('shows the locked Share with a PRO badge in the layout A "more" menu, and no real Share there', async () => {
      const { wrapper } = await mountTopBar(true, { privileges: NO_SHARE }, 'single-server-community')

      const menu = await openMore(wrapper)
      const item = menu.querySelector<HTMLElement>('[data-testid="top-bar-more-share-locked"]')!
      expect(item).not.toBeNull()
      expect(item.textContent).toContain('button.share')
      expect(item.getAttribute('aria-label')).toBe('Share, Pro Feature')
      expect(item.querySelector('[data-testid="pro-badge"]')).not.toBeNull()
      expect(menu.querySelector('[data-testid="top-bar-more-share"]')).toBeNull()
      expect(locked(wrapper).exists()).toBe(false)
      wrapper.unmount()
    })

    it('opens the sharing teaser from the locked Share in the "more" menu and closes the menu', async () => {
      const opened: unknown[] = []
      onAppEvent('pro-feature-open', key => opened.push(key))
      const { wrapper } = await mountTopBar(true, { privileges: NO_SHARE }, 'single-server-community')

      const menu = await openMore(wrapper)
      menu.querySelector<HTMLElement>('[data-testid="top-bar-more-share-locked"]')!.click()
      await flushPromises()

      expect(opened).toEqual(['project-sharing'])
      expect(wrapper.emitted('action-button-share')).toBeUndefined()
      wrapper.unmount()
    })

    it('shows the "more" menu when the locked Share is its only item', async () => {
      const { wrapper } = await mountTopBar(true, { privileges: [] }, 'single-server-community')

      const menu = await openMore(wrapper)
      expect(testIds(menu, 'top-bar-more-')).toEqual(['top-bar-more-share-locked'])
      wrapper.unmount()
    })

    it('has no locked Share in the layout A menu when upgrade is off', async () => {
      const { wrapper } = await mountTopBar(true, { privileges: NO_SHARE }, 'single-server-pro')

      const menu = await openMore(wrapper)
      expect(menu.querySelector('[data-testid="top-bar-more-share-locked"]')).toBeNull()
      wrapper.unmount()
    })

    it('shows the real Share, not the lock, in the layout A menu with the share privilege', async () => {
      const { wrapper } = await mountTopBar(true, {}, 'single-server-community')

      const menu = await openMore(wrapper)
      expect(menu.querySelector('[data-testid="top-bar-more-share"]')).not.toBeNull()
      expect(menu.querySelector('[data-testid="top-bar-more-share-locked"]')).toBeNull()
      wrapper.unmount()
    })

    it('has no locked Share button in the top row in the Atarim layout', async () => {
      const { wrapper } = await mountTopBar(true, { privileges: NO_SHARE }, 'single-server-community')

      expect(locked(wrapper).exists()).toBe(false)
      expect(wrapper.find('[data-testid="pro-badge"]').exists()).toBe(false)
      wrapper.unmount()
    })
  })
})
