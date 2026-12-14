import type { Handler } from '../parity/states/state'
import type { Locator, Page, Route } from '@playwright/test'
import { copyFileSync, mkdirSync, readFileSync } from 'node:fs'
import { expect, test } from '@playwright/test'
import { DEV_DOMAIN, DEV_HOSTING_ID, DEV_PATH, devHandlers, modal, openPhpSettings, PHP_SETTINGS_CUSTOM, PHP_SETTINGS_FIXED } from '../parity/states/instance-developer-settings'
import { shellHome } from '../parity/states/shell'
import { SINGLE_SERVER_CAPABILITIES } from '../src/shared/session/capabilities.fixtures'
import { BRANDS, setBrandAndTheme } from './support/brand-gallery'

// The edit row of the "Set PHP Settings" dialog (Project > Advanced > Developer settings > PHP settings > Manage) measured in a real browser, against a
// fake API: jsdom has no layout. In the edit row every icon button must sit on one line (same top), the row must be as high as a row that is not in
// edit mode (48 px), the last button must end inside the actions cell, the table must not overflow the dialog body, the empty value shows "Not Set",
// and the hint paragraph starts at the same text edge as the "Domain:" paragraph. Cases: custom list (Save, Cancel, Delete = 3 buttons) and fixed
// list (Save, Cancel = 2 buttons), 1440x900, light theme. One directive has the value '' in both lists.
// Screenshots go to `test-results/php-settings-edit-row/`, which is not committed; `edit-row-custom-after.png` and `view-after.png` are the pair
// kept for the change.
// There is no backend here, so this spec stands in for a built panel. It does not use `support/fixtures.ts`, whose automatic `backend` fake would answer instead.
// The data comes from `parity/states/instance-developer-settings.ts` (`devHandlers`); `openState` is not used, it needs `PARITY_LITE_URL`.
// Run: `E2E_PORT=4193 npx playwright test e2e/php-settings-edit-row.spec.ts`.

test.setTimeout(120_000)
test.use({ timezoneId: 'UTC', locale: 'en-US' })

const FIXTURES = new URL('../parity/fixtures/lite/', import.meta.url)
const SHOTS_DIR = 'test-results/php-settings-edit-row'
const TOLERANCE = 0.5
const ROW_HEIGHT = 48
const BUTTON_SIZE = 32
const SETTINGS_KEY = `GET /server-accounts/${DEV_HOSTING_ID}/domains/${DEV_DOMAIN}/php-settings`

type Kind = 'custom' | 'fixed'

/** The base list with one empty directive (value '') in the second row. */
function withEmptyValue (base: Handler): Handler {
  const json = (base as { json: { directives: Array<{ directive: string, value: string }> } }).json
  const directives = json.directives.map((row, index) => (index === 1 ? { ...row, value: '' } : row))
  return { json: { ...json, directives } }
}

function homeFor (): Record<string, unknown> {
  const home = JSON.parse(readFileSync(new URL('home.json', FIXTURES), 'utf8'))
  return shellHome({
    app: { ...home.app, capabilities: SINGLE_SERVER_CAPABILITIES },
    user: { is_ss_default: true, has_hosting_access: true },
  })
}

/** Answers the API of project 41 from `devHandlers`. A request nobody answers is listed in the returned array. */
async function installFake (page: Page, kind: Kind): Promise<string[]> {
  const translation = JSON.parse(readFileSync(new URL('translation.en.json', FIXTURES), 'utf8'))
  const unhandled: string[] = []
  const json = (route: Route, body: unknown, status = 200) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) })
  const handlers = devHandlers({ [SETTINGS_KEY]: withEmptyValue(kind === 'custom' ? PHP_SETTINGS_CUSTOM : PHP_SETTINGS_FIXED) })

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
      const hasJson = resolved.json !== undefined
      await route.fulfill({
        status: resolved.status ?? 200,
        headers: resolved.headers ?? {},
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

interface Rect { left: number, right: number, top: number, bottom: number, width: number, height: number }

async function rect (locator: Locator): Promise<Rect> {
  const found = await locator.first().boundingBox()
  expect(found, 'element has a box').not.toBeNull()
  const { x, y, width, height } = found!
  return { left: x, right: x + width, top: y, bottom: y + height, width, height }
}

/** The left edge of the first text node of an element: a paragraph box starts at its padding, not at its text. */
async function textLeft (locator: Locator): Promise<number> {
  return locator.first().evaluate(element => {
    const walker = document.createTreeWalker(element, NodeFilter.SHOW_TEXT)
    let node = walker.nextNode()
    while (node && !(node.textContent ?? '').trim()) {
      node = walker.nextNode()
    }
    if (!node) {
      throw new Error('no text node')
    }
    const range = document.createRange()
    range.selectNodeContents(node)
    const first = range.getClientRects()[0]
    return first.left
  })
}

for (const kind of ['custom', 'fixed'] as Kind[]) {
  test(`php settings edit row, ${kind} list`, async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 })
    const unhandled = await installFake(page, kind)
    await page.goto(DEV_PATH)
    await openPhpSettings(page)
    const dialog = modal(page)
    const rows = dialog.locator('.php-settings-table tbody tr')
    await expect(rows).toHaveCount(3)

    // The empty directive shows "Not Set" in view mode.
    await expect(dialog.locator('[data-testid="php-setting-not-set"]')).toHaveCount(1)
    await expect(dialog.locator('[data-testid="php-setting-not-set"]')).toHaveText('Not Set')
    // The row before the edit: its height is the reference.
    const viewHeight = (await rect(rows.nth(0))).height
    await page.screenshot({ path: `${SHOTS_DIR}/${kind}-view.png` })

    // Edit the first row.
    await rows.nth(0).getByRole('button', { name: 'Edit' }).click()
    const editRow = rows.nth(0)
    const buttons = editRow.locator('td:last-child .v-btn')
    await expect(buttons).toHaveCount(kind === 'custom' ? 3 : 2)
    await page.mouse.move(0, 0)
    await page.screenshot({ path: `${SHOTS_DIR}/${kind}-edit-row.png` })

    const failures: string[] = []
    const near = (label: string, actual: number, expected: number) => {
      if (Math.abs(actual - expected) > TOLERANCE) {
        failures.push(`${label}: ${actual.toFixed(1)} (expected ${expected.toFixed(1)})`)
      }
    }

    const count = await buttons.count()
    const boxes: Rect[] = []
    for (let index = 0; index < count; index++) {
      boxes.push(await rect(buttons.nth(index)))
    }
    for (const [index, button] of boxes.entries()) {
      near(`button ${index + 1} top vs first`, button.top, boxes[0].top)
      near(`button ${index + 1} height`, button.height, BUTTON_SIZE)
      near(`button ${index + 1} width`, button.width, BUTTON_SIZE)
    }
    const row = await rect(editRow)
    near('edit row height', row.height, ROW_HEIGHT)
    near('view row height', viewHeight, ROW_HEIGHT)
    near('edit row height vs view row', row.height, viewHeight)

    const cell = await rect(editRow.locator('td:last-child'))
    const last = boxes.at(-1)!
    if (last.right > cell.right + TOLERANCE) {
      failures.push(`last button right ${last.right.toFixed(1)} is outside the actions cell (${cell.right.toFixed(1)})`)
    }

    const table = await rect(dialog.locator('.php-settings-table table'))
    const body = await rect(dialog.locator('.php-settings-table'))
    if (table.right > body.right + TOLERANCE) {
      failures.push(`table right ${table.right.toFixed(1)} overflows the dialog body (${body.right.toFixed(1)})`)
    }
    const overflow = await dialog.locator('.php-settings-table .v-table__wrapper').evaluate(el => el.scrollWidth - el.clientWidth)
    near('table wrapper horizontal overflow', overflow, 0)

    // The hint paragraph and the "Domain:" paragraph start at the same text edge.
    const domain = await textLeft(dialog.locator('p', { hasText: 'Domain' }))
    const hint = await textLeft(dialog.locator('p.text--gray-darken1'))
    near('hint text left vs Domain text left', hint, domain)

    // The empty row in edit mode too: still on one line, still 48 px.
    await rows.nth(1).getByRole('button', { name: 'Edit' }).click()
    const emptyRowEditing = await rect(rows.nth(1))
    near('empty row (edit) height', emptyRowEditing.height, ROW_HEIGHT)

    mkdirSync(SHOTS_DIR, { recursive: true })
    await page.screenshot({ path: `${SHOTS_DIR}/${kind}-edit-row-both.png` })
    if (kind === 'custom') {
      copyFileSync(`${SHOTS_DIR}/custom-edit-row.png`, `${SHOTS_DIR}/edit-row-custom-after.png`)
      copyFileSync(`${SHOTS_DIR}/custom-view.png`, `${SHOTS_DIR}/view-after.png`)
    }
    expect(unhandled, 'unhandled /api requests').toEqual([])
    expect(failures, `buttons: ${boxes.map(item => `${item.top.toFixed(1)}/${item.right.toFixed(1)}`).join(' ')}; cell right=${cell.right.toFixed(1)}; row h=${row.height.toFixed(1)}`).toEqual([])
  })
}
