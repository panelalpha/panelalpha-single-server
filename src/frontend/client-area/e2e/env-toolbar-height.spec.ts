import type { Handler } from '../parity/states/state'
import type { Page, Route } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { expect, test } from '@playwright/test'
import { ENV_META, ENV_PROJECT_ID, envHandlers } from '../parity/states/instance-env-vars'
import { shellHome } from '../parity/states/shell'
import { SINGLE_SERVER_CAPABILITIES } from '../src/shared/session/capabilities.fixtures'
import { BRANDS, setBrandAndTheme } from './support/brand-gallery'

// The toolbar of Project > Advanced > Environment variables (the File path field, the Key / value | Raw switch and the raw Save button) measured in a
// real browser, against a fake API: jsdom has no layout, so it cannot see control heights, alignment or the space under the hint. It asserts that the
// field, the switch, both toggle buttons and Save are 40 px high, that the group starts at the field's top edge when it sits beside the field (or 12 px
// under the hint or field when it wraps), and that the last element ends 24 px above the card's bottom edge. Cases: container and classic project,
// Key/value and Raw, four card widths (1440 px and 375 px screens, plus 520 px and 563 px forced on the card). Screenshots go to the Playwright output
// folder (`test-results/env-toolbar/`), which is not committed.
// There is no backend here, so this spec stands in for a built panel. It does not use `support/fixtures.ts`, whose automatic `backend` fake would answer instead.
// The data comes from `parity/states/instance-env-vars.ts` (`envHandlers`); `openState` is not used, it needs `PARITY_LITE_URL`.
// Run: `E2E_PORT=4192 npx playwright test e2e/env-toolbar-height.spec.ts`.

test.setTimeout(120_000)
test.use({ timezoneId: 'UTC', locale: 'en-US' })

const FIXTURES = new URL('../parity/fixtures/lite/', import.meta.url)
const SHOTS_DIR = 'test-results/env-toolbar'
const TOLERANCE = 0.5
const CONTROL_HEIGHT = 40
const ROW_GAP = 12
const CARD_BOTTOM_GAP = 24
const META_KEY = `GET /server-accounts/1/projects/${ENV_PROJECT_ID}/env-file/meta`

type Kind = 'container' | 'classic'
type Mode = 'kv' | 'raw'

interface Width {
  name: string
  screen: number
  /** Card width forced with a style tag; absent: the natural width of the screen. */
  forced?: number
}

const WIDTHS: Width[] = [
  { name: '1440 natural', screen: 1440 },
  { name: '375 natural', screen: 375 },
  { name: '520 forced', screen: 1440, forced: 520 },
  { name: '563 forced', screen: 1440, forced: 563 },
]

function homeFor (): Record<string, unknown> {
  const home = JSON.parse(readFileSync(new URL('home.json', FIXTURES), 'utf8'))
  return shellHome({
    app: { ...home.app, capabilities: SINGLE_SERVER_CAPABILITIES },
    user: { is_ss_default: true, has_hosting_access: true },
  })
}

/** Answers the API of project 41 from `envHandlers`. A request nobody answers is listed in the returned array. */
async function installFake (page: Page, kind: Kind): Promise<string[]> {
  const translation = JSON.parse(readFileSync(new URL('translation.en.json', FIXTURES), 'utf8'))
  const unhandled: string[] = []
  const json = (route: Route, body: unknown, status = 200) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) })
  const overrides: Record<string, Handler> = kind === 'classic' ? { [META_KEY]: { json: ENV_META_CLASSIC } } : {}
  const handlers = envHandlers(overrides)

  await page.route('**/api/**', async (route: Route) => {
    const request = route.request()
    const url = new URL(request.url())
    const path = url.pathname.replace(/^.*?\/api(?=\/)/, '')
    const key = `${request.method()} ${path}`
    if (request.method() === 'GET' && /^\/[A-Za-z_-]+\/translation\.json$/.test(path)) {
      await json(route, translation)
    } else if (key === 'GET /csrf-cookie') {
      await route.fulfill({ status: 204, body: '' })
    } else if (key === 'POST /broadcasting/auth') {
      await json(route, { message: 'Websocket disabled.' }, 403)
    } else if (key in handlers) {
      const entry = handlers[key]
      const spec = Array.isArray(entry) ? entry[0] : entry
      if (spec === 'hold') {
        return
      }
      const resolved = typeof spec === 'function' ? spec({ home: homeFor(), query: url.searchParams }) : spec
      const headers = resolved.headers ?? {}
      const hasJson = resolved.json !== undefined
      await route.fulfill({
        status: resolved.status ?? 200,
        headers,
        ...(hasJson ? { contentType: 'application/json', body: JSON.stringify(resolved.json) } : { body: resolved.body ?? '' }),
      })
    } else {
      unhandled.push(key)
      await route.abort('failed')
    }
  })
  // Called after the `/api/**` route: a later route wins, so this `/home` carries the capabilities.
  await setBrandAndTheme(page, BRANDS[0], 'light')
  await page.route('**/api/home', route => json(route, homeFor()))
  return unhandled
}

const ENV_META_CLASSIC = { ...ENV_META, is_dind: false }

interface Box { top: number, bottom: number, height: number }

async function box (page: Page, selector: string): Promise<Box> {
  const found = await page.locator(selector).first().boundingBox()
  expect(found, `${selector} has a box`).not.toBeNull()
  const { y, height } = found!
  return { top: y, bottom: y + height, height }
}

const KINDS: Kind[] = ['container', 'classic']
const MODES: Mode[] = ['kv', 'raw']

for (const kind of KINDS) {
  for (const mode of MODES) {
    for (const width of WIDTHS) {
      test(`env toolbar, ${kind} project, ${mode === 'kv' ? 'Key/value' : 'Raw'}, ${width.name}`, async ({ page }) => {
        await page.setViewportSize({ width: width.screen, height: 900 })
        const unhandled = await installFake(page, kind)
        await page.goto(`/projects/${ENV_PROJECT_ID}/advanced/env-file`)
        const card = page.locator('[data-testid="env-toolbar"]')
        await expect(card).toBeVisible({ timeout: 60_000 })
        if (mode === 'raw') {
          await page.locator('[data-testid="env-mode-raw"]').click()
          await expect(page.locator('[data-testid="env-raw-save"]')).toBeVisible()
        }
        if (width.forced !== undefined) {
          await page.addStyleTag({ content: `[data-testid="env-toolbar"] { width: ${width.forced}px; max-width: ${width.forced}px }` })
          const cardBox = await card.boundingBox()
          expect(cardBox?.width, 'card width').toBeCloseTo(width.forced, 0)
          expect(Math.abs((cardBox?.width ?? 0) - width.forced)).toBeLessThanOrEqual(TOLERANCE)
        }

        const field = await box(page, '[data-testid="env-path"] .v-field')
        const group = await box(page, '[data-testid="env-mode"]')
        const cardBox = await box(page, '[data-testid="env-toolbar"]')
        const hint = kind === 'container' ? await box(page, '[data-testid="env-path"] .v-messages__message') : null
        const kvButton = await box(page, '[data-testid="env-mode-kv"]')
        const rawButton = await box(page, '[data-testid="env-mode-raw"]')
        const save = mode === 'raw' ? await box(page, '[data-testid="env-raw-save"]') : null

        await page.screenshot({ path: `${SHOTS_DIR}/${kind}-${mode}-${width.name.replace(/ /g, '-')}.png` })
        expect(unhandled, 'unhandled /api requests').toEqual([])

        const failures: string[] = []
        const near = (label: string, actual: number, expected: number) => {
          if (Math.abs(actual - expected) > TOLERANCE) {
            failures.push(`${label}: ${actual.toFixed(1)} (expected ${expected.toFixed(1)})`)
          }
        }
        near('field height', field.height, CONTROL_HEIGHT)
        near('group height', group.height, CONTROL_HEIGHT)
        near('Key/value button height', kvButton.height, CONTROL_HEIGHT)
        near('Raw button height', rawButton.height, CONTROL_HEIGHT)
        if (save !== null) {
          near('Save height', save.height, CONTROL_HEIGHT)
        }

        const beside = group.top < field.bottom
        if (beside) {
          near('group top vs field top', group.top, field.top)
          near('group bottom vs field bottom', group.bottom, field.bottom)
        } else {
          near('wrapped group top vs row gap', group.top, (hint ?? field).bottom + ROW_GAP)
        }
        if (kind === 'container') {
          // d600dd59: the hint wraps in full. A hint cut off with an ellipsis or by overflow is wider inside than its box.
          const cut = await page.locator('[data-testid="env-path"] .v-messages__message').evaluate(el => el.scrollWidth - el.clientWidth)
          near('hint cut-off width', cut, 0)
        }
        const lowest = Math.max(field.bottom, group.bottom, hint?.bottom ?? 0)
        near('card bottom gap', cardBox.bottom - lowest, CARD_BOTTOM_GAP)

        expect(failures, `${beside ? 'group beside the field' : 'group wrapped'}; field h=${field.height.toFixed(1)} group h=${group.height.toFixed(1)} group top-field top=${(group.top - field.top).toFixed(1)} group bottom-field bottom=${(group.bottom - field.bottom).toFixed(1)} card gap=${(cardBox.bottom - lowest).toFixed(1)}`).toEqual([])
      })
    }
  }
}
