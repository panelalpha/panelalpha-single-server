import type { Locator, Page } from '@playwright/test'
import { mkdirSync } from 'node:fs'
import { join } from 'node:path'
import { NO_DNS_RECORD, previewItem } from '../../parity/states/instances'
import { editionHome, EDITIONS } from '../support/editions'
import { expect, test } from '../support/fixtures'
import { openAs } from './edition-page'

// Guards the arrow icon (`$arrowRightUp`): its two paths take the color of the text next to them. The measured value is the computed
// `stroke` of each `path` (`rgb(...)`), never the `svg` color, which is inherited and right even with a hard-coded stroke.
// Cases, in both themes: "Connect to Claude" (rest, hover, keyboard focus), "Read docs", and "Preview site" (the real project card, with a
// failed DNS check, in the edition fake).
// Run: `E2E_PORT=4182 npx playwright test e2e/editions/arrow-icon-color.spec.ts`.
// Screenshots are evidence only: set `ARROW_SHOTS_DIR` (and `ARROW_SHOTS_TAG`, `before` or `after`) to save
// `<tag>-<connect|read-docs|preview-site>-<light|dark>.png`. No baseline image is compared.

const OLD_BLUE = 'rgb(0, 94, 234)'
const SHOTS_DIR = process.env.ARROW_SHOTS_DIR
const SHOTS_TAG = process.env.ARROW_SHOTS_TAG ?? 'after'
// `--v-info-base` of the themes (`src/app/plugins/theme-colors.ts`).
const INFO: Record<Theme, string> = { light: OLD_BLUE, dark: 'rgb(12, 158, 241)' }

type Theme = 'light' | 'dark'
const themes: Theme[] = ['light', 'dark']

test.use({ viewport: { width: 1440, height: 900 }, timezoneId: 'UTC', locale: 'en-US' })

/** Serves the edition's `/home` with the theme (and the preview provider on); a later route wins over the fake's. */
async function setTheme (page: Page, theme: Theme): Promise<void> {
  const home = editionHome(EDITIONS.business)
  home.app.theme = { ...home.app.theme, style: { ...home.app.theme?.style, darkMode: theme === 'dark' } }
  home.app.integrations = { ...home.app.integrations, preview_site_provider_enabled: true }
  home.user.dark_mode = theme === 'dark'
  await page.route('**/api/home', route => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(home) }))
}

/** The computed strokes of the arrow's paths, and the computed color of the label of `host`. */
async function measure (host: Locator, arrow: Locator): Promise<{ strokes: string[], label: string }> {
  const strokes = await arrow.locator('path').evaluateAll(paths => paths.map(path => getComputedStyle(path).stroke))
  const label = await host.evaluate(element => getComputedStyle(element).color)
  return { strokes, label }
}

async function shot (host: Locator, name: string): Promise<void> {
  if (!SHOTS_DIR) {
    return
  }
  mkdirSync(SHOTS_DIR, { recursive: true })
  await host.scrollIntoViewIfNeeded()
  const box = await host.boundingBox()
  if (box) {
    await host.page().screenshot({
      path: join(SHOTS_DIR, `${SHOTS_TAG}-${name}.png`),
      clip: { x: Math.max(0, box.x - 16), y: Math.max(0, box.y - 16), width: box.width + 32, height: box.height + 32 },
      scale: 'device',
    })
  }
}

for (const theme of themes) {
  test.describe(`arrow color, ${theme} theme`, () => {
    test.beforeEach(async ({ page, editions }) => {
      await setTheme(page, theme)
      // `editions` is requested only so its edition fake is installed before the hook body, so the theme route above is the later one and wins.
      void editions
    })

    for (const state of ['rest', 'hover', 'focus'] as const) {
      test(`Connect to Claude, ${state}`, async ({ page, editions }) => {
        await openAs(page, editions, EDITIONS.business, '/connect-ai')
        const link = page.getByTestId('connect-ai-connect-link')
        await expect(link).toBeVisible()
        if (state === 'hover') {
          await link.hover()
        } else if (state === 'focus') {
          await page.mouse.move(0, 0)
          await page.keyboard.press('Tab')
          for (let index = 0; index < 60 && !(await link.evaluate(element => element === document.activeElement)); index += 1) {
            await page.keyboard.press('Tab')
          }
          await expect(link).toBeFocused()
        }
        await shot(link, `connect${state === 'rest' ? '' : `-${state}`}-${theme}`)
        const { strokes, label } = await measure(link, link.locator('.ca-oauth__icon'))
        expect(strokes).toHaveLength(2)
        if (theme === 'light') {
          expect(label).toBe('rgb(255, 255, 255)')
        }
        for (const stroke of strokes) {
          expect(stroke).toBe(label)
          expect(stroke).not.toBe(OLD_BLUE)
        }
      })
    }

    test('Read docs', async ({ page, editions }) => {
      await openAs(page, editions, EDITIONS.business, '/connect-ai')
      await page.getByTestId('ai-tile-chatgpt').click()
      const docs = page.getByTestId('connect-ai-docs')
      await expect(docs).toBeVisible()
      await shot(docs, `read-docs-${theme}`)
      const icons = docs.locator('.v-icon svg')
      const { strokes, label } = await measure(docs, icons.last())
      expect(strokes).toHaveLength(2)
      // The document icon paints with `stroke` or with `fill`, by how it is drawn.
      const documentColors = await icons.first().locator('path').evaluateAll(paths => paths.flatMap(path => {
        const style = getComputedStyle(path)
        return [style.stroke, style.fill].filter(color => color !== 'none')
      }))
      expect(documentColors.length).toBeGreaterThan(0)
      for (const stroke of strokes) {
        expect(stroke).toBe(label)
        expect(documentColors).toContain(stroke)
      }
    })

    test('Preview site', async ({ page, editions }) => {
      // The card checks DNS from the browser: `dns.google` has no record, so the card offers "Preview site" (`NameItem.vue:94-97`).
      await page.route(/^https:\/\/dns\.google\//, route => route.fulfill({ status: 200, contentType: 'application/json', headers: { 'access-control-allow-origin': '*' }, body: JSON.stringify((NO_DNS_RECORD as { json: unknown }).json) }))
      // A 1x1 transparent PNG for the card's screenshot.
      editions.extra['GET /projects/1/screenshot.jpg'] = { headers: { 'content-type': 'image/png' }, body: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', 'base64') }
      editions.extra['GET /projects'] = { json: { data: [previewItem()], meta: { total: 1, current_page: 1, last_page: 1, per_page: 24 } } }
      await openAs(page, editions, EDITIONS.business, '/projects')
      // The button sits in the table row (`NameItem.vue`).
      await page.getByRole('button', { name: 'Table' }).click()
      const button = page.locator('.preview-btn').first()
      await expect(button).toBeVisible()
      await shot(button, `preview-site-${theme}`)
      const { strokes } = await measure(button, button.locator('svg'))
      expect(strokes).toHaveLength(2)
      for (const stroke of strokes) {
        expect(stroke).toBe(INFO[theme])
      }
    })
  })
}
