import type { Locator, Page } from '@playwright/test'
import { mkdirSync } from 'node:fs'
import { join } from 'node:path'
import { EDITIONS } from '../support/editions'
import { expect, test } from '../support/fixtures'
import { openAs } from './edition-page'

// Guards the default PanelAlpha logo on the login page, the not-found page and the signed-in navbar: the wordmark of the theme (black in
// light, white in dark) and the box it is drawn in, at 1440 and 375 px. The build hashes the wordmark files, so a wordmark check has two parts:
// the `src` names the colour (`panelalpha-logo-<colour>-<hash>.svg`) and the file itself, fetched from the preview server, has that fill.
// Run: `E2E_PORT=4181 npx playwright test e2e/editions/brand-logo.spec.ts`.
// Screenshots are evidence only: set `LOGO_SHOTS_DIR` to save `<login|404|navbar>-<light|dark>-<desktop|mobile>.png`. No baseline image is compared.

const SHOTS_DIR = process.env.LOGO_SHOTS_DIR
const WORDMARK_SRC = /panelalpha-logo-(black|white)-[\w-]+\.svg$/

const themes = [
  { name: 'light', dark: false, colour: 'black', fill: '#000000' },
  { name: 'dark', dark: true, colour: 'white', fill: '#ffffff' },
] as const

const viewports = [
  { name: 'desktop', width: 1440, height: 900, authWidth: 200, navbarBox: { width: 200, height: 44 } },
  { name: 'mobile', width: 375, height: 812, authWidth: 171, navbarBox: { width: 171, height: 36 } },
] as const

/** The wordmark in `image` is the one of the theme: the file name has the colour and the fetched file has the fill. */
async function expectWordmark (page: Page, image: Locator, theme: typeof themes[number]): Promise<void> {
  await expect(image).toHaveAttribute('src', WORDMARK_SRC)
  const src = (await image.getAttribute('src'))!
  expect(src.match(WORDMARK_SRC)![1]).toBe(theme.colour)
  const response = await page.request.get(new URL(src, page.url()).toString())
  expect(response.ok()).toBe(true)
  const svg = await response.text()
  expect(svg).toContain(`fill="${theme.fill}"`)
  expect(svg).not.toContain(`fill="${theme.fill === '#000000' ? '#ffffff' : '#000000'}"`)
  // The image has loaded (not a broken link).
  await expect.poll(() => image.evaluate((element: HTMLImageElement) => element.complete && element.naturalWidth > 0)).toBe(true)
}

async function expectBox (target: Locator, width: number, height?: number): Promise<void> {
  const box = await target.boundingBox()
  expect(box).not.toBeNull()
  expect(Math.round(box!.width)).toBe(width)
  if (height !== undefined) {
    expect(Math.round(box!.height)).toBe(height)
  }
}

async function shot (page: Page, name: string, theme: string, viewport: string): Promise<void> {
  if (SHOTS_DIR === undefined) {
    return
  }
  mkdirSync(SHOTS_DIR, { recursive: true })
  await page.screenshot({ path: join(SHOTS_DIR, `${name}-${theme}-${viewport}.png`) })
}

for (const theme of themes) {
  for (const viewport of viewports) {
    test.describe(`${theme.name} ${viewport.name}`, () => {
      test.use({ viewport: { width: viewport.width, height: viewport.height }, timezoneId: 'UTC', locale: 'en-US', colorScheme: theme.dark ? 'dark' : 'light' })

      test.beforeEach(({ editions }) => {
        editions.homePatch = home => {
          home.app.theme.style = { ...home.app.theme.style, darkMode: theme.dark }
        }
      })

      test('login page', async ({ page, editions }) => {
        // A guest: `/home` has no user.
        editions.homePatch = home => {
          home.app.theme.style = { ...home.app.theme.style, darkMode: theme.dark }
          delete home.user
        }
        await openAs(page, editions, EDITIONS.community, '/login', { shell: false })
        const logo = page.locator('img.brand-logo')
        await expect(logo).toBeVisible()
        await expectWordmark(page, logo, theme)
        await expectBox(logo, viewport.authWidth, 60)
        await shot(page, 'login', theme.name, viewport.name)
      })

      test('not-found page', async ({ page, editions }) => {
        await openAs(page, editions, EDITIONS.community, '/no-such-page', { shell: false })
        await expect(page.getByTestId('not-found-card')).toBeVisible()
        const logo = page.getByTestId('not-found-logo').locator('img.brand-logo')
        await expectWordmark(page, logo, theme)
        // The not-found view lets the logo box fill the card (`PageNotFoundView.vue` `.brand-logo { flex: 1 0 0 }`); `contain` draws the art 60 px high inside it.
        const card = await page.getByTestId('not-found-card').boundingBox()
        await expectBox(logo, Math.round(card!.width), 60)
        await shot(page, '404', theme.name, viewport.name)
      })

      test('signed-in navbar', async ({ page, editions }) => {
        await openAs(page, editions, EDITIONS.community, '/projects')
        const holder = page.locator('[data-testid="shell-logo"]')
        const logo = holder.locator('img').first()
        await expectWordmark(page, logo, theme)
        const box = (await holder.locator('.v-img').first().boundingBox())!
        expect(Math.round(box.height)).toBe(viewport.navbarBox.height)
        if (viewport.name === 'desktop') {
          expect(Math.round(box.width)).toBe(viewport.navbarBox.width)
        } else {
          // At 375 px the box shrinks to the room the menu leaves (`mobile-shell.spec.ts`): 171 at most, height fixed.
          expect(box.width).toBeLessThanOrEqual(viewport.navbarBox.width)
          expect(box.width).toBeGreaterThan(100)
        }
        await shot(page, 'navbar', theme.name, viewport.name)
      })
    })
  }
}
