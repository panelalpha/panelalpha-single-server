import type * as ShellApi from '@/app/shell/shell.api'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { putUserDarkMode } from '@/app/shell/shell.api'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { useThemeStore } from '@/shared/theme/theme.store'
import { mountKit } from '@/test/mount-kit'
import { normalizeHtml } from '@/test/normalize-html'
import UserInfoDropdown from './UserInfoDropdown.vue'

vi.mock('@/app/shell/shell.api', async importOriginal => ({
  ...await importOriginal<typeof ShellApi>(),
  putUserDarkMode: vi.fn(),
}))

async function openMenu (app: Record<string, unknown>, user: Record<string, unknown> = {}) {
  setActivePinia(createPinia())
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:pathMatch(.*)*', component: { template: '<div />' } }],
  })
  await router.push('/')
  useSessionStore().hydrateHome({ app, user: { email: 'a@b.c', services: [], ...user } } as never)
  const wrapper = await mountKit(UserInfoDropdown, { global: { plugins: [router] }, attachTo: document.body })
  await wrapper.get('[data-testid="shell-user-activator"]').trigger('click')
  await nextTick()
  await nextTick()
  const menu = document.body.querySelector('[data-testid="shell-user-menu"]')
  return { wrapper, menu }
}

function titles (menu: Element | null) {
  return [...(menu?.querySelectorAll('.v-list-item-title') ?? [])].map(el => el.textContent?.trim())
}

beforeEach(() => {
  document.body.innerHTML = ''
  localStorage.clear()
  vi.mocked(putUserDarkMode).mockReset()
  vi.mocked(putUserDarkMode).mockResolvedValue()
})

describe('UserInfoDropdown Tasks item', () => {
  it('sits after My Account and before Settings and My Plans where /home offers them (LITE `UserInfoDropdown.vue:93-123`)', async () => {
    const { menu } = await openMenu({ ...editionApp('single-server-community', { services_page: true }), community_panel: true, billing_enabled: true })
    const items = titles(menu)
    const tasks = items.indexOf('general.tasks')
    expect(tasks).toBe(items.indexOf('button.account.details') + 1)
    expect(items.indexOf('general.settings')).toBe(tasks + 1)
    expect(items.indexOf('general.myPlans')).toBe(tasks + 2)
    expect(menu?.querySelector('a[href="/tasks"]')).not.toBeNull()
  })

  it('is absent without tasks_page (no capability map, or a panel whose /home turns it off)', async () => {
    const { menu, wrapper } = await openMenu({ billing_enabled: true })
    expect(titles(menu)).not.toContain('general.tasks')
    expect(menu?.querySelector('a[href="/tasks"]')).toBeNull()
    wrapper.unmount()
    document.body.innerHTML = ''
    const off = await openMenu({ ...editionApp('single-server-pro', { tasks_page: false }), billing_enabled: true })
    expect(titles(off.menu)).not.toContain('general.tasks')
    off.wrapper.unmount()
  })

  it('is there for a client of a panel with an Admin Area (their own and shared projects\' tasks)', async () => {
    for (const edition of ['single-server-pro', 'single-server-business', 'multi-server-business']) {
      document.body.innerHTML = ''
      const paid = await openMenu({ ...editionApp(edition), billing_enabled: true })
      expect(titles(paid.menu)).toContain('general.tasks')
      expect(paid.menu?.querySelector('a[href="/tasks"]')).not.toBeNull()
      paid.wrapper.unmount()
    }
  })

  it('shows the dot only while a task is running', async () => {
    const running = await openMenu({ ...editionApp('single-server-community'), community_panel: true, single_server: { has_running_tasks: true } })
    const item = running.menu?.querySelector('a[href="/tasks"]')
    const visible = (el: Element | null | undefined) => el instanceof HTMLElement && el.style.display !== 'none'
    expect(visible(item?.querySelector('.user-dropdown-dot-badge .v-badge__badge'))).toBe(true)
    running.wrapper.unmount()
    document.body.innerHTML = ''

    const idle = await openMenu({ ...editionApp('single-server-community'), community_panel: true, single_server: { has_running_tasks: false } })
    const hidden = idle.menu?.querySelector('a[href="/tasks"] .user-dropdown-dot-badge .v-badge__badge')
    expect(visible(hidden)).toBe(false)
  })
})

describe('UserInfoDropdown Hub dots', () => {
  it('shows no dot on the avatar or the Settings item for a Community panel that is not paired with the Hub', async () => {
    const visible = (el: Element | null | undefined) => el instanceof HTMLElement && el.style.display !== 'none'
    const { menu, wrapper } = await openMenu({ ...editionApp('single-server-community'), community_panel: true, hub_paired: false })
    expect(titles(menu)).toContain('general.settings')
    expect(visible(menu?.querySelector('a[href="/settings"] .user-dropdown-dot-badge .v-badge__badge'))).toBe(false)
    expect(visible(wrapper.find('.user-dot-badge .v-badge__badge').element)).toBe(false)
    wrapper.unmount()
  })
})

describe('UserInfoDropdown My Server item (usage-redesign)', () => {
  it('is the second item, right after Account details, where the backend offers a page of its menu', async () => {
    const { menu } = await openMenu({ single_server: { active: true }, ...editionApp('single-server-community'), community_panel: true }, { has_hosting_access: true, hosting: { pages: ['usage', 'containers'], service_switcher: false } })
    const items = titles(menu)
    expect(items.indexOf('heading.navbar.tab.myServer')).toBe(items.indexOf('button.account.details') + 1)
    expect(menu?.querySelector('[data-testid="shell-user-menu-my-server"]')?.getAttribute('href')).toBe('/hosting/')
  })

  // A paid panel shows a client no server Usage: with no DNS or e-mail page left, the frame would be empty, so the item goes.
  it('is absent for a client of a paid single-server panel whose frame has only Usage, and there with DNS', async () => {
    const usageOnly = await openMenu({ ...editionApp('single-server-pro'), single_server: { active: true }, community_panel: false }, { has_hosting_access: true, hosting: { pages: ['usage', 'containers'], service_switcher: false } })
    expect(titles(usageOnly.menu)).not.toContain('heading.navbar.tab.myServer')
    expect(usageOnly.menu?.querySelector('[data-testid="shell-user-menu-my-server"]')).toBeNull()
    usageOnly.wrapper.unmount()
    document.body.innerHTML = ''

    const { menu } = await openMenu({ ...editionApp('single-server-pro'), single_server: { active: true }, community_panel: false }, { has_hosting_access: true, hosting: { pages: ['usage', 'containers', 'dns'], service_switcher: false } })
    expect(menu?.querySelector('[data-testid="shell-user-menu-my-server"]')?.getAttribute('href')).toBe('/hosting/')
  })

  it('is absent without hosting access, and where the backend offers no page of its menu (a multi-server panel: Containers only)', async () => {
    const noAccess = await openMenu({ single_server: { active: true }, ...editionApp('single-server-community'), community_panel: true }, { has_hosting_access: false, hosting: { pages: ['usage', 'containers'], service_switcher: false } })
    expect(titles(noAccess.menu)).not.toContain('heading.navbar.tab.myServer')
    noAccess.wrapper.unmount()
    document.body.innerHTML = ''

    const multi = await openMenu({ ...editionApp('multi-server-business'), single_server: { active: false }, community_panel: false }, { has_hosting_access: true, hosting: { pages: ['containers'], service_switcher: false } })
    expect(titles(multi.menu)).not.toContain('heading.navbar.tab.myServer')
    expect(multi.menu?.querySelector('[data-testid="shell-user-menu-my-server"]')).toBeNull()
    multi.wrapper.unmount()
    document.body.innerHTML = ''

    const paid = await openMenu({ ...editionApp('single-server-pro'), single_server: { active: true }, community_panel: false }, { has_hosting_access: true, hosting: { pages: [], service_switcher: false } })
    expect(titles(paid.menu)).not.toContain('heading.navbar.tab.myServer')
    expect(paid.menu?.querySelector('[data-testid="shell-user-menu-my-server"]')).toBeNull()
  })
})

describe('UserInfoDropdown help item', () => {
  const supportItem = (menu: Element | null) => menu?.querySelector('a[href="https://support.example.test"]')

  it('shows Support with the support link when the panel sends one', async () => {
    const { menu } = await openMenu({ ...editionApp('single-server-pro'), single_server: { active: true }, support_link: 'https://support.example.test' })
    expect(supportItem(menu)?.textContent?.trim()).toBe('general.support')
    expect(titles(menu)).not.toContain('general.joinOurCommunity')
  })

  it('shows the community (Discord) where /home names it (help: community) and the support link is null', async () => {
    const { menu } = await openMenu({ ...editionApp('single-server-community'), single_server: { active: true }, support_link: null })
    expect(titles(menu)).toContain('general.joinOurCommunity')
    expect(titles(menu)).not.toContain('general.support')
    expect(menu?.querySelector('a[href^="https://discord.gg/"]')).not.toBeNull()
  })

  it('draws the Discord item with the $discordIcon alias at the size of its neighbours', async () => {
    const { menu } = await openMenu({ ...editionApp('single-server-community'), single_server: { active: true }, support_link: null })
    const icon = menu?.querySelector('a[href^="https://discord.gg/"] .v-icon')
    expect(icon).not.toBeNull()
    expect(icon?.querySelector('svg')).not.toBeNull()
    expect((icon as HTMLElement).style.fontSize).toBe('20px')
  })

  it('shows Support with the link off a single server', async () => {
    const { menu } = await openMenu({ support_link: 'https://support.example.test' })
    expect(supportItem(menu)?.textContent?.trim()).toBe('general.support')
  })

  it('shows no help item to a paid panel\'s client without a support link', async () => {
    for (const edition of ['single-server-pro', 'single-server-business', 'multi-server-business']) {
      const { wrapper, menu } = await openMenu({ ...editionApp(edition), support_link: null })
      expect(titles(menu)).not.toContain('general.support')
      expect(titles(menu)).not.toContain('general.joinOurCommunity')
      expect(menu?.querySelector('a[href^="https://discord.gg/"]')).toBeNull()
      expect(menu?.querySelector('[data-testid="shell-user-logout"]')).not.toBeNull()
      wrapper.unmount()
      document.body.innerHTML = ''
    }
  })

  it('shows Support with the link to a paid panel\'s client whose administrator set one', async () => {
    const { menu } = await openMenu({ ...editionApp('multi-server-business', { help: 'support' }), support_link: 'https://support.example.test' })
    expect(supportItem(menu)?.textContent?.trim()).toBe('general.support')
    expect(titles(menu)).not.toContain('general.joinOurCommunity')
  })
})

describe('UserInfoDropdown My Plans and Billing (ID-56)', () => {
  it('shows My Plans and not Billing where /home offers My Plans without billing', async () => {
    const { menu } = await openMenu({ ...editionApp('single-server-pro'), community_panel: false, billing_enabled: false })
    expect(titles(menu)).toContain('general.myPlans')
    expect(titles(menu)).not.toContain('general.myBilling')
  })

  it('shows neither where /home offers no My Plans and billing is off', async () => {
    const { menu } = await openMenu({ ...editionApp('single-server-community'), community_panel: true, billing_enabled: false })
    expect(titles(menu)).not.toContain('general.myPlans')
    expect(titles(menu)).not.toContain('general.myBilling')
  })
})

describe('UserInfoDropdown Upgrade item', () => {
  it('is absent even where /home offers Upgrade', async () => {
    const { menu } = await openMenu({ ...editionApp('single-server-community'), community_panel: true, billing_enabled: true })
    expect(titles(menu)).toContain('general.settings')
    expect(titles(menu)).not.toContain('upgrade.button')
    expect(menu?.querySelector('[data-testid="shell-user-upgrade"]')).toBeNull()
  })
})

// Characterization of the DOM: written on the code with a raw `v-switch` in `DarkModeSwitch`, kept after it moved to `AppSwitch`; `readonly`, `aria-hidden` and `tabindex="-1"` come from the user-menu row, which is the switch itself.
describe('UserInfoDropdown mode switch DOM', () => {
  it('keeps the DOM of the mode switch', async () => {
    const { menu } = await openMenu({ ...editionApp('single-server-pro'), single_server: { active: true } })
    const root = menu?.querySelector('.dark-mode-switch')
    expect(root).not.toBeNull()
    expect(normalizeHtml(root!.outerHTML).replace(/ id="switch-v-\d+"/g, '')).toMatchInlineSnapshot(`"<div class="v-input v-input--horizontal v-input--center-affix v-input--density-default v-theme--light v-locale--is-ltr v-input--dirty v-input--readonly v-switch v-switch--flat v-switch--size-default dark-mode-switch v-input--switch mt-0 pt-0 text-primary dark-mode-item__switch mr-3"><div class="v-input__control"><div class="v-selection-control v-selection-control--density-default"><div class="v-selection-control__wrapper"><div class="v-switch__track"></div><div class="v-selection-control__input"><input aria-disabled="false" type="checkbox" aria-hidden="true" tabindex="-1" value="true"><div class="v-switch__thumb"><i class="v-icon notranslate v-theme--light text-gray-darken-1 dark-mode-icon--sun" style="font-size: 13px; height: 13px; width: 13px;" aria-hidden="true"><svg></svg></i><i class="v-icon notranslate v-theme--light text-primary dark-mode-icon--moon" style="font-size: 13px; height: 13px; width: 13px; display: none;" aria-hidden="true"><svg></svg></i></div></div></div></div></div></div>"`)
    expect(root!.getAttributeNames().some(name => name.startsWith('data-v-'))).toBe(true)
  })
})

// The activator shows the avatar and the chevron only: without `aria-label` its name is the badge text (a11y).
describe('UserInfoDropdown activator name', () => {
  it('names the user menu button', async () => {
    const { wrapper } = await openMenu({ ...editionApp('single-server-pro'), single_server: { active: true } })
    expect(wrapper.get('[data-testid="shell-user-activator"]').attributes('aria-label')).toBe('button.userMenu')
  })
})

// A fixed `black` ignores the theme: `darkicon` is `#21212B` in light and white in dark, like the bell next to it.
describe('UserInfoDropdown chevron colour', () => {
  it('follows the theme (text-darkicon) and is not fixed to black', async () => {
    const { wrapper } = await openMenu({ ...editionApp('single-server-pro'), single_server: { active: true } })
    const chevron = wrapper.get('.button-activator__chevron')
    expect(chevron.classes()).toContain('text-darkicon')
    expect(chevron.classes()).not.toContain('text-black')
  })
})

// The row is the control: one click anywhere on it (the label, the switch) and Enter/Space each toggle the mode once, and
// the switch inside only shows the state, so a screen reader meets a single switch that says what it controls.
describe('UserInfoDropdown mode row', () => {
  // `applyBodyDarkClasses` drops `no-transition` after 100 ms; let that timer run before jsdom is torn down.
  afterEach(async () => {
    await new Promise(resolve => setTimeout(resolve, 100))
  })

  const row = () => document.body.querySelector('[data-testid="shell-user-menu-first-item"]')!
  const press = (el: Element, key: string) => el.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }))

  it('is one switch named for the setting, with its state on aria-checked', async () => {
    const { menu } = await openMenu({ ...editionApp('single-server-pro'), single_server: { active: true } })
    const item = menu!.querySelector('[data-testid="shell-user-menu-first-item"]')!
    expect(item.getAttribute('role')).toBe('switch')
    expect(item.getAttribute('aria-checked')).toBe('false')
    expect(item.getAttribute('aria-label')).toBe('heading.styleManager.darkMode.darkMode')
    expect(item.getAttribute('tabindex')).toBe('0')

    // The switch inside is not a second control: no tab stop, hidden from assistive technology.
    const input = item.querySelector('input[type=checkbox]')!
    expect(input.getAttribute('tabindex')).toBe('-1')
    expect(input.getAttribute('aria-hidden')).toBe('true')
  })

  it('toggles the mode once from a click on its label', async () => {
    const { menu } = await openMenu({ ...editionApp('single-server-pro'), single_server: { active: true } })
    const store = useThemeStore()
    expect(store.isDark).toBe(false)

    menu!.querySelector('[data-testid="shell-user-menu-first-item"] p')!
      .dispatchEvent(new MouseEvent('click', { bubbles: true }))
    await nextTick()

    expect(vi.mocked(putUserDarkMode).mock.calls).toEqual([[true]])
    expect(store.isDark).toBe(true)
    expect(row().getAttribute('aria-checked')).toBe('true')
    expect((row().querySelector('input[type=checkbox]') as HTMLInputElement).checked).toBe(true)
  })

  it('toggles the mode once from the switch the row shows', async () => {
    const { menu } = await openMenu({ ...editionApp('single-server-pro'), single_server: { active: true } })
    // In the browser the switch is not a hit target (`pointer-events: none`), so its click lands on the row.
    menu!.querySelector<HTMLInputElement>('[data-testid="shell-user-menu-first-item"] input[type=checkbox]')!.click()
    await nextTick()
    expect(vi.mocked(putUserDarkMode).mock.calls).toEqual([[true]])
  })

  it('toggles the mode once from Enter and once from Space', async () => {
    await openMenu({ ...editionApp('single-server-pro'), single_server: { active: true } })
    const store = useThemeStore()

    press(row(), 'Enter')
    await nextTick()
    expect(vi.mocked(putUserDarkMode).mock.calls).toEqual([[true]])
    expect(store.isDark).toBe(true)

    press(row(), ' ')
    await nextTick()
    expect(vi.mocked(putUserDarkMode).mock.calls).toEqual([[true], [false]])
    expect(store.isDark).toBe(false)
  })

  it('names the setting in both modes, so the wording never repeats the switch state', async () => {
    await openMenu({ ...editionApp('single-server-pro'), single_server: { active: true } })
    const text = () => row().querySelector('.v-list-item-title')!.textContent?.trim()
    expect(text()).toBe('heading.styleManager.darkMode.darkMode')

    row().dispatchEvent(new MouseEvent('click', { bubbles: true }))
    await nextTick()
    expect(text()).toBe('heading.styleManager.darkMode.darkMode')
    expect(row().getAttribute('aria-checked')).toBe('true')
  })
})
