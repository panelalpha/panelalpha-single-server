import type { EditionSpec } from '../support/editions'
import type { FakeEditionsBackend } from '../support/fake-editions-api'
import type { Page } from '@playwright/test'
import { SUPPORT_LINK } from '../support/editions'
import { expect } from '../support/fixtures'

// Shared steps of the edition matrix (`e2e/editions/*.spec.ts`). Not a spec file.

/** Opens `path` as a user of the edition and waits for the signed-in shell (`shell: false`: a page without it, as the not-found page). */
export async function openAs (page: Page, editions: FakeEditionsBackend, edition: EditionSpec, path: string, options: { shell?: boolean } = {}): Promise<void> {
  editions.edition = edition
  await page.goto(path)
  if (options.shell !== false) {
    await expect(page.getByTestId('shell-app-bar')).toBeVisible()
  }
}

/**
 * The translation keys the screens asked for and the fixture did not have: i18next shows such a key raw, and the app lists it in
 * `localStorage.missingLang` (`src/app/i18n.ts`).
 */
export async function missingTranslationKeys (page: Page): Promise<string[]> {
  return page.evaluate(() => JSON.parse(localStorage.getItem('missingLang') ?? '[]') as string[])
}

/** The keys of the navbar tabs, in order (`shell-tab-<key>`). */
export async function navbarTabs (page: Page): Promise<string[]> {
  const ids = await page.locator('[data-testid^="shell-tab-"]').evaluateAll(elements => elements.map(element => element.dataset.testid ?? ''))
  return ids.map(id => id.replace('shell-tab-', ''))
}

/** The keys of the project page tabs, in order (`instance-tab-<key>`, without their chips). */
export async function projectTabs (page: Page): Promise<string[]> {
  const ids = await page.locator('[data-testid^="instance-tab-"]').evaluateAll(elements => elements.map(element => element.dataset.testid ?? ''))
  return ids.filter(id => !id.endsWith('-chip')).map(id => id.replace('instance-tab-', ''))
}

/** The keys of the Advanced tab's sidebar, in order (`advanced-sidebar-<key>`, without the item dots). */
export async function advancedItems (page: Page): Promise<string[]> {
  await expect(page.getByTestId('advanced-sidebar')).toBeVisible()
  const ids = await page.getByTestId('advanced-sidebar').locator('[data-testid^="advanced-sidebar-"]').evaluateAll(elements => elements.map(element => element.dataset.testid ?? ''))
  return ids.filter(id => !id.endsWith('-dot')).map(id => id.replace('advanced-sidebar-', ''))
}

export type UserMenuItem = 'dark-mode' | 'account' | 'my-server' | 'tasks' | 'settings' | 'plans' | 'billing' | 'community' | 'support' | 'logout'

/** Opens the user menu and names its items, in order. */
export async function userMenuItems (page: Page): Promise<UserMenuItem[]> {
  await page.getByTestId('shell-user-activator').click()
  const menu = page.getByTestId('shell-user-menu')
  await expect(menu.getByTestId('shell-user-logout')).toBeVisible()
  const items = await menu.locator('.v-list-item').evaluateAll(elements => elements.map(element => ({
    role: element.getAttribute('role'),
    testId: element.dataset.testid,
    href: element.getAttribute('href'),
  })))
  const named = items.map(({ role, testId, href }): UserMenuItem | string => {
    if (role === 'switch') {
      return 'dark-mode'
    }
    if (testId === 'shell-user-logout') {
      return 'logout'
    }
    const byHref: Record<string, UserMenuItem> = { '/my-account': 'account', '/hosting/': 'my-server', '/tasks': 'tasks', '/settings': 'settings', '/services': 'plans', '/billing': 'billing' }
    if (href !== null && href in byHref) {
      return byHref[href]!
    }
    if (href?.startsWith('https://discord.gg/')) {
      return 'community'
    }
    return href === SUPPORT_LINK ? 'support' : `unknown:${href}`
  })
  await page.keyboard.press('Escape')
  return named as UserMenuItem[]
}

/**
 * The structure of the screen: the test ids of the visible elements in the page's main area and app bar, in document order, once each.
 * Two editions that render the same layout give the same list; a capability-driven part shows up as an added or a missing id.
 */
export async function layoutSignature (page: Page): Promise<string[]> {
  const ids = await page.locator('header [data-testid], main [data-testid]').evaluateAll(elements => elements
    .filter(element => {
      const box = element.getBoundingClientRect()
      const style = getComputedStyle(element)
      return box.width > 0 && box.height > 0 && style.visibility !== 'hidden' && style.display !== 'none'
    })
    .map(element => element.dataset.testid ?? ''))
  return [...new Set(ids)]
}

/** What `actual` adds to and lacks of `reference`, sorted. */
export function signatureDiff (reference: string[], actual: string[]): { added: string[], missing: string[] } {
  return {
    added: actual.filter(id => !reference.includes(id)).toSorted(),
    missing: reference.filter(id => !actual.includes(id)).toSorted(),
  }
}
