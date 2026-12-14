import type { Locator, Page } from '@playwright/test'
import { mkdirSync } from 'node:fs'
import { join } from 'node:path'
import { expect, test } from './support/fixtures'

// Guards the logo of the first-run wizard: the black wordmark on the start page (270x61) and in the sidebar (213x48, not stretched), and the
// mark in the rail (1100 px, 56x47) and the bar (375 px, 40x40). The wizard is always light. The file name of this spec selects the wizard fake.
// The wordmark is checked as in `e2e/editions/brand-logo.spec.ts` (the hashed file name has the colour, the fetched file has the fill). The 2 KB mark
// is inlined by Vite as a `data:image/svg+xml` URI, so it is checked by content: the mark has the gradient `pa_mark`, no wordmark fill, a square size.
// Run: `E2E_PORT=4181 npx playwright test e2e/admin-wizard-logo.spec.ts`.
// Screenshots are evidence only: set `LOGO_SHOTS_DIR` to save `wizard-<start-desktop|step-desktop|step-rail|step-mobile>.png`. No baseline image is compared.

const SHOTS_DIR = process.env.LOGO_SHOTS_DIR
const WORDMARK_SRC = /panelalpha-logo-black-[\w-]+\.svg$/

/** The black wordmark: the file name says black and the fetched file has the black fill. */
async function expectBlackWordmark (page: Page, image: Locator): Promise<void> {
  await expect(image).toHaveAttribute('src', WORDMARK_SRC)
  const src = (await image.getAttribute('src'))!
  const response = await page.request.get(new URL(src, page.url()).toString())
  expect(response.ok()).toBe(true)
  const svg = await response.text()
  expect(svg).toContain('fill="#000000"')
  expect(svg).not.toContain('fill="#ffffff"')
  await expect.poll(() => image.evaluate((element: HTMLImageElement) => element.complete && element.naturalWidth > 0)).toBe(true)
}

/** The mark: an inlined SVG with the mark's gradient, no wordmark fill, and a square natural size. */
async function expectMark (image: Locator): Promise<void> {
  const src = (await image.getAttribute('src'))!
  expect(src.startsWith('data:image/svg+xml')).toBe(true)
  const payload = src.slice(src.indexOf(',') + 1)
  const text = src.includes(';base64,') ? Buffer.from(payload, 'base64').toString('utf8') : decodeURIComponent(payload)
  expect(text).toContain('pa_mark')
  expect(text).not.toContain('fill="#000000"')
  expect(text).not.toContain('fill="#ffffff"')
  await expect.poll(() => image.evaluate((element: HTMLImageElement) => element.naturalWidth > 0)).toBe(true)
  const natural = await image.evaluate((element: HTMLImageElement) => ({ width: element.naturalWidth, height: element.naturalHeight }))
  expect(natural.width).toBe(natural.height)
}

async function expectBox (image: Locator, width: number, height: number): Promise<void> {
  const box = await image.boundingBox()
  expect(box).not.toBeNull()
  expect(Math.round(box!.width)).toBe(width)
  expect(Math.round(box!.height)).toBe(height)
}

async function shot (page: Page, name: string): Promise<void> {
  if (SHOTS_DIR === undefined) {
    return
  }
  mkdirSync(SHOTS_DIR, { recursive: true })
  await page.screenshot({ path: join(SHOTS_DIR, `${name}.png`) })
}

test.use({ timezoneId: 'UTC', locale: 'en-US', colorScheme: 'light' })

test.describe('wizard logo', () => {
  test('start page, desktop: the black wordmark in 270x61', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 })
    await page.goto('/wizard')
    const logo = page.locator('.wizard-start__logo')
    await expect(logo).toBeVisible()
    await expectBlackWordmark(page, logo)
    await expectBox(logo, 270, 61)
    await shot(page, 'wizard-start-desktop')
  })

  test('step page, desktop: the black wordmark in the sidebar, 213x48', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 })
    await page.goto('/wizard/general-config')
    const logo = page.locator('img.wizard-sidebar__logo:not(.wizard-sidebar__logo--short):not(.wizard-sidebar__logo--bar)')
    await expect(logo).toBeVisible()
    await expectBlackWordmark(page, logo)
    await expectBox(logo, 213, 48)
    await shot(page, 'wizard-step-desktop')
  })

  test('step page, rail: the mark in 56x47', async ({ page }) => {
    await page.setViewportSize({ width: 1100, height: 800 })
    await page.goto('/wizard/general-config')
    const icon = page.locator('img.wizard-sidebar__logo--short')
    await expect(icon).toBeVisible()
    await expectMark(icon)
    await expectBox(icon, 56, 47)
    await shot(page, 'wizard-step-rail')
  })

  test('step page, mobile: the mark in the bar, 40x40', async ({ page }) => {
    await page.setViewportSize({ width: 375, height: 812 })
    await page.goto('/wizard/general-config')
    const icon = page.locator('img.wizard-sidebar__logo--bar')
    await expect(icon).toBeVisible()
    await expectMark(icon)
    await expectBox(icon, 40, 40)
    await shot(page, 'wizard-step-mobile')
  })
})
