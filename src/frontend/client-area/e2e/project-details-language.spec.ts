import type { Handler } from '../parity/states/state'
import type { Locator, Page, Route } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { expect, test } from '@playwright/test'
import { INSTANCE_PAGE_DNS } from '../parity/states/instance'
import { ADVANCED_PROJECT_ID, advancedFrameHandlers, advancedFrameInstance } from '../parity/states/instance-advanced-frame'
import { shellHome } from '../parity/states/shell'
import { SINGLE_SERVER_CAPABILITIES } from '../src/shared/session/capabilities.fixtures'
import { BRANDS, setBrandAndTheme, type ThemeName } from './support/brand-gallery'

// The Language row of Project > Advanced > Project details (`SiteLanguageSelect.vue` on `EditableSelect.vue`) measured in a real browser,
// against a fake API: jsdom has no layout, so it cannot see the row height, the pencil or the field overrides of Vuetify's underlined select.
// Assertions: (1) closed, the Language row is as high as the Created row (within 1 px) and its value starts at the x of the Created value;
// (2) the pencil has opacity 0 at rest and 1 on hover; (3) opened, the select shows with a check and a close button and the row is at most
// EDITOR_GROWTH (2) px higher than the closed Site Name row (measured 0 px in all four cases; the constant allows 2 px); (4) the check sends
// `PUT .../wp/language` with `{ language: 'pl_PL' }`, the editor stays open with both buttons disabled until the (delayed) answer, then it
// closes and shows Polish; (5) a 503 on the PUT closes the editor and keeps the old language. The Site Name editor is opened once to prove
// it still opens and closes (the styles of both editors share `_editable.scss`). A case fails when it finds no Language row.
// Focus: opening moves focus into the select, a finished save puts it back on the value, and a keyboard-only run
// (Enter to open, Esc to close) never leaves focus on the page body.
// Cases: theme (light, dark) x width (1440 px, 375 px). Screenshots go to `test-results/project-details-language/` (not committed).
// There is no backend here, so this spec stands in for a built panel. It does not use `support/fixtures.ts`, whose automatic `backend` fake would answer instead.
// Data: the Details page state of project 41 (`parity/states/instance-advanced-frame.ts`) with `wordpress.manage_config` added.
// Run: `E2E_PORT=<port> npx playwright test e2e/project-details-language.spec.ts`.

test.setTimeout(120_000)
test.use({ timezoneId: 'UTC', locale: 'en-US' })

const FIXTURES = new URL('../parity/fixtures/lite/', import.meta.url)
const SHOTS_DIR = 'test-results/project-details-language'
const BASE = `/projects/${ADVANCED_PROJECT_ID}`
const SAVE_DELAY_MS = 1500
/** Tolerance of (1): the closed Language row against the Created row, in px. */
const ROW_TOLERANCE = 1
/** Tolerance of (3): how much higher the open editor row may be than the closed Site Name row, in px. */
const EDITOR_GROWTH = 2

const INSTANCE = {
  ...advancedFrameInstance,
  privileges: [...(advancedFrameInstance.privileges as string[]), 'wordpress.manage_config'],
}

/** The lite `/home` with the theme of the case and the capabilities of the single-server panel. */
function homeFor (theme: ThemeName): Record<string, unknown> {
  const home = JSON.parse(readFileSync(new URL('home.json', FIXTURES), 'utf8'))
  home.app.theme.style = { ...home.app.theme.style, darkMode: theme === 'dark' }
  return shellHome({
    app: { ...home.app, capabilities: SINGLE_SERVER_CAPABILITIES },
    user: { is_ss_default: true, has_hosting_access: true },
  })
}

interface Fake { unhandled: string[], puts: unknown[] }

/** Answers the API of project 41. `putStatus` is what `PUT .../wp/language` answers after SAVE_DELAY_MS. */
async function installFake (page: Page, theme: ThemeName, putStatus: number): Promise<Fake> {
  const translation = JSON.parse(readFileSync(new URL('translation.en.json', FIXTURES), 'utf8'))
  const fake: Fake = { unhandled: [], puts: [] }
  const handlers: Record<string, Handler> = advancedFrameHandlers({
    [`GET ${BASE}`]: { json: { data: INSTANCE } },
    // Fake of the WPLANG read (shape `{ data: { value } }`), read by `getSiteLanguage` (`wp-tools.api.ts:15-17`).
    [`GET ${BASE}/wp/options/WPLANG`]: { json: { data: { value: 'en_US' } } },
  })
  const json = (route: Route, body: unknown, status = 200) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) })

  await page.route('**/api/**', async (route: Route) => {
    const request = route.request()
    const url = new URL(request.url())
    const path = url.pathname.replace(/^.*?\/api(?=\/)/, '')
    const key = `${request.method()} ${path}`
    if (request.method() === 'GET' && /^\/[A-Za-z_-]+\/translation\.json$/.test(path)) {
      await json(route, translation)
      return
    }
    switch (key) {
      case 'GET /csrf-cookie': {
        await route.fulfill({ status: 204, body: '' })
        return
      }
      case 'POST /broadcasting/auth': {
        await json(route, { message: 'Websocket disabled.' }, 403)
        return
      }
      case `PUT ${BASE}/wp/language`: {
        fake.puts.push(request.postDataJSON())
        await new Promise(resolve => setTimeout(resolve, SAVE_DELAY_MS))
        await (putStatus === 200 ? json(route, { data: [] }) : json(route, { message: 'Service Unavailable' }, putStatus))
        return
      }
      case `PUT ${BASE}/wordpress/site-name`: {
        await json(route, { data: { name: 'Studio Blog' } })
        return
      }
      default: {
        break
      }
    }
    if (key in handlers) {
      const entry = handlers[key]
      const spec = Array.isArray(entry) ? entry[0] : entry
      if (spec === 'hold') {
        return
      }
      const resolved = typeof spec === 'function' ? spec({ home: homeFor(theme), query: url.searchParams }) : spec
      const hasJson = resolved.json !== undefined
      await route.fulfill({
        status: resolved.status ?? 200,
        headers: resolved.headers ?? {},
        ...(hasJson ? { contentType: 'application/json', body: JSON.stringify(resolved.json) } : { body: resolved.body ?? '' }),
      })
    } else {
      fake.unhandled.push(key)
      await route.abort('failed')
    }
  })
  // Called after the `/api/**` route: a later route wins, so this `/home` carries the capabilities and the theme.
  await setBrandAndTheme(page, BRANDS[0], theme)
  await page.route('**/api/home', route => json(route, homeFor(theme)))
  await page.route('**/dns.google/**', route => json(route, INSTANCE_PAGE_DNS))
  return fake
}

async function open (page: Page, theme: ThemeName, screen: number, putStatus = 200): Promise<{ fake: Fake, language: Locator, created: Locator, siteName: Locator }> {
  await page.emulateMedia({ colorScheme: theme })
  await page.setViewportSize({ width: screen, height: 1000 })
  const fake = await installFake(page, theme, putStatus)
  await page.goto(`${BASE}/advanced/details`)
  const language = page.getByTestId('site-details-language-row')
  await expect(language, 'the Language row').toBeVisible({ timeout: 60_000 })
  await expect(language.getByRole('button', { name: 'Language' })).toBeVisible({ timeout: 60_000 })
  const row = (label: string) => page.locator('.details').filter({ has: page.locator('.details-label', { hasText: new RegExp(`^${label}$`) }) })
  return { fake, language, created: row('Created'), siteName: row('Site Name') }
}

async function box (locator: Locator): Promise<{ x: number, y: number, width: number, height: number }> {
  const b = await locator.boundingBox()
  if (!b) {
    throw new Error('no box')
  }
  return b
}

/** The list is virtual: scroll it until the option is drawn, then click it. */
async function pickLanguage (page: Page, title: string): Promise<void> {
  const option = page.getByRole('option', { name: title, exact: true })
  const list = page.getByRole('listbox')
  await list.hover()
  for (let i = 0; i < 20 && !(await option.count()); i++) {
    await page.mouse.wheel(0, 400)
    await page.waitForTimeout(100)
  }
  await option.click()
}

const THEMES: ThemeName[] = ['light', 'dark']
const SCREENS = [1440, 375]

for (const theme of THEMES) {
  for (const screen of SCREENS) {
    const name = `${theme}, ${screen}`

    test(`language row, closed and editing, ${name}`, async ({ page }) => {
      const { fake, language, created, siteName } = await open(page, theme, screen)
      // Let the skeletons and the fonts settle before measuring.
      await page.waitForTimeout(800)

      // (1) the closed row is as high as the Created row, the value starts where the other values start.
      const languageBox = await box(language)
      const createdBox = await box(created)
      const siteNameBox = await box(siteName)
      const valueX = (await box(language.getByText('English', { exact: true }))).x
      const createdX = (await box(created.locator('.details-value'))).x
      const siteNameX = (await box(siteName.locator('.dotted-underscore'))).x
      console.log(`MEASURE ${name}: language h=${languageBox.height} created h=${createdBox.height} siteName h=${siteNameBox.height}; x language=${valueX} created=${createdX} siteName=${siteNameX}`)
      expect(Math.abs(languageBox.height - createdBox.height), 'row height vs Created').toBeLessThanOrEqual(ROW_TOLERANCE)
      expect(Math.abs(valueX - createdX), 'value x vs Created').toBeLessThanOrEqual(ROW_TOLERANCE)

      // (2) the pencil.
      const pencil = language.locator('.edit-icon--edit')
      await page.mouse.move(0, 0)
      await expect.poll(() => pencil.evaluate(node => getComputedStyle(node).opacity)).toBe('0')
      await language.getByRole('button', { name: 'Language' }).hover()
      await expect.poll(() => pencil.evaluate(node => getComputedStyle(node).opacity)).toBe('1')
      await page.mouse.move(0, 0)
      await page.screenshot({ path: `${SHOTS_DIR}/closed-${theme}-${screen}.png` })

      // The Site Name editor still opens and closes (guards the style move of the shared partial).
      await siteName.locator('.info-panel__data').click()
      await expect(siteName.getByRole('button', { name: 'Save' })).toBeVisible()
      const siteNameEditingBox = await box(siteName)
      await siteName.getByRole('button', { name: 'Cancel' }).click()
      await expect(siteName.getByRole('button', { name: 'Save' })).toHaveCount(0)
      const siteNameClosed = await box(siteName)

      // (3) opened: select, check and close buttons; the row is not much higher than the closed Site Name row.
      await language.getByRole('button', { name: 'Language' }).click()
      const save = language.getByRole('button', { name: 'Save' })
      const cancel = language.getByRole('button', { name: 'Cancel' })
      await expect(save).toBeVisible()
      await expect(cancel).toBeVisible()
      await expect(language.locator('.v-select')).toBeVisible()
      await expect(language.locator('.v-select input[role="combobox"]'), 'focus moves into the select').toBeFocused()
      const editingBox = await box(language)
      console.log(`MEASURE ${name}: editing row h=${editingBox.height} closed siteName h=${siteNameClosed.height} growth=${editingBox.height - siteNameClosed.height}; siteName editing h=${siteNameEditingBox.height}`)
      expect(Math.abs(editingBox.height - siteNameEditingBox.height), 'open editor vs open Site Name editor').toBeLessThanOrEqual(EDITOR_GROWTH)
      expect(editingBox.height - siteNameClosed.height, 'open editor vs closed Site Name row').toBeLessThanOrEqual(EDITOR_GROWTH)
      await page.screenshot({ path: `${SHOTS_DIR}/editing-${theme}-${screen}.png` })

      // (4) pick Polish, confirm: the PUT body, the editor stays open with disabled buttons until the answer, then Polish is shown.
      await language.locator('.v-field').click()
      await pickLanguage(page, 'Polish')
      await save.click()
      await expect.poll(() => fake.puts).toEqual([{ language: 'pl_PL' }])
      await expect(save).toBeDisabled()
      await expect(cancel).toBeDisabled()
      await page.screenshot({ path: `${SHOTS_DIR}/saving-${theme}-${screen}.png` })
      await expect(language.getByRole('button', { name: 'Language' })).toBeVisible({ timeout: 10_000 })
      await expect(save).toHaveCount(0)
      await expect(language.getByText('Polish', { exact: true })).toBeVisible()
      await expect(language.getByRole('button', { name: 'Language' }), 'focus returns to the value').toBeFocused()
      expect(fake.unhandled, 'unhandled /api requests').toEqual([])
    })

    test(`language row, failed save, ${name}`, async ({ page }) => {
      const { fake, language } = await open(page, theme, screen, 503)
      await language.getByRole('button', { name: 'Language' }).click()
      await language.locator('.v-field').click()
      await pickLanguage(page, 'Polish')
      await language.getByRole('button', { name: 'Save' }).click()
      await expect.poll(() => fake.puts).toEqual([{ language: 'pl_PL' }])
      // (5) the editor closes and the old language stays.
      await expect(language.getByRole('button', { name: 'Save' })).toHaveCount(0, { timeout: 10_000 })
      await expect(language.getByText('English', { exact: true })).toBeVisible()
      await expect(language.getByText('Polish', { exact: true })).toHaveCount(0)
      expect(fake.unhandled, 'unhandled /api requests').toEqual([])
    })
  }
}

test('language row, keyboard only, light, 1440', async ({ page }) => {
  const { language } = await open(page, 'light', 1440)
  const value = language.getByRole('button', { name: 'Language' })
  await expect(value, 'the label carries the shown language').toHaveAttribute('aria-label', 'Language: English')

  await value.focus()
  await page.keyboard.press('Enter')
  await expect(language.getByRole('button', { name: 'Save' })).toBeVisible()
  await expect(language.locator('.v-select input[role="combobox"]'), 'Enter moves focus into the select').toBeFocused()

  await page.keyboard.press('Escape')
  await expect(language.getByRole('button', { name: 'Save' })).toHaveCount(0)
  await expect(value, 'Esc puts focus back on the value').toBeFocused()
})
