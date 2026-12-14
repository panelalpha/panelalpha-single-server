import type { Handler } from '../parity/states/state'
import type { Page, Route } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { expect, test } from '@playwright/test'
import { ftpProjectHandlers } from '../parity/states/ftp'
import { INSTANCE_PAGE_DNS, INSTANCE_PAGE_PRIVILEGES, instancePageRaw } from '../parity/states/instance'
import { shellHandlers, shellHome } from '../parity/states/shell'
import { SINGLE_SERVER_CAPABILITIES } from '../src/shared/session/capabilities.fixtures'
import { BRANDS, setBrandAndTheme, type ThemeName } from './support/brand-gallery'

// The copy icons of the Access Details popup (username, password) and of the FTP Info dialog (host, port, username) measured in a real browser,
// against a fake API: jsdom has no layout, so it cannot see where the icon is drawn inside its button. For every copy button it asserts that the
// button is 48 x 48 px and that the centre of the drawn icon (the union of the SVG path boxes) is at the centre of the button, within a quarter of a pixel. The tolerance is below the half pixel of the viewBox fix in `copy.vue`, so reverting it fails the spec. The button radius must stay 5 px.
// Cases: dialog (Access Details, FTP Info) x theme (light, dark) x screen (1440 px, 375 px). A case also fails when it finds fewer buttons than
// expected, so an empty dialog cannot pass. Screenshots go to the Playwright output folder (`test-results/copy-icon-centre/`), which is not committed.
// There is no backend here, so this spec stands in for a built panel. It does not use `support/fixtures.ts`, whose automatic `backend` fake would answer instead.
// The Access Details data is the General page state of project 41 with `app_credentials`; the FTP data comes from `parity/states/ftp.ts` (`ftpProjectHandlers`).
// Run: `E2E_PORT=<port> npx playwright test e2e/copy-icon-centre.spec.ts`.

test.setTimeout(120_000)
test.use({ timezoneId: 'UTC', locale: 'en-US' })

const FIXTURES = new URL('../parity/fixtures/lite/', import.meta.url)
const SHOTS_DIR = 'test-results/copy-icon-centre'
// Below 0.5: the 20 px drawing was 0.5 px off centre before the viewBox fix, and that must be red.
const TOLERANCE = 0.25
const BUTTON_RADIUS = '5px'
const BUTTON_SIZE = 48
const PROJECT_ID = 41

type Dialog = 'access' | 'ftp'

const CREDENTIALS = { available: true, revealable: true, dismissed: false, login_url: null, fields: [{ kind: 'username' }, { kind: 'password' }] }
const CREDENTIAL_VALUES = {
  data: {
    available: true,
    login_url: null,
    created_at: null,
    note: null,
    fields: [{ kind: 'username', name: 'Username', value: 'admin' }, { kind: 'password', name: 'Password', value: 'secret-secret' }],
  },
}

const DIALOGS: Record<Dialog, { label: string, selector: string, expected: number }> = {
  access: { label: 'Access Details', selector: '[data-testid="access-details-popup"] [data-testid$="-copy"]', expected: 2 },
  ftp: { label: 'FTP Info', selector: '[data-testid="ftp-modal"] [data-testid$="-copy"]', expected: 3 },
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

function accessHandlers (): Record<string, Handler> {
  const json = (body: unknown): Handler => ({ json: body })
  const shell = Object.fromEntries(Object.entries(shellHandlers([], 'projects')).map(([key, handler]) => [key, handler as Handler]))
  return {
    ...shell,
    [`GET /projects/${PROJECT_ID}`]: json({
      data: instancePageRaw(PROJECT_ID, {
        name: 'Studio Blog',
        url: 'https://studio.example.com',
        type: 'custom',
        app_type: 'custom',
        privileges: INSTANCE_PAGE_PRIVILEGES,
        app_credentials: CREDENTIALS,
      }),
    }),
    [`GET /projects/${PROJECT_ID}/app-credentials`]: json(CREDENTIAL_VALUES),
    [`GET /projects/${PROJECT_ID}/source`]: json({ data: { available: false } }),
    [`GET /projects/${PROJECT_ID}/app-health`]: json({ data: { available: true, healthy: true, serving: 'ok', ports: [], checks: [] } }),
    [`GET /projects/${PROJECT_ID}/wordpress/updates`]: json({ data: { wp_version: '6.4.0', available_updates: [] } }),
    [`GET /projects/${PROJECT_ID}/wordpress/maintenance-mode`]: json({ status: false }),
    [`GET /projects/${PROJECT_ID}/wordpress/debug-mode`]: json({ status: false }),
    [`GET /projects/${PROJECT_ID}/wordpress/automatic-backup`]: json({ data: { enabled: false } }),
    'GET /server-accounts/1/ssl/certificate/detected': json({ data: null }),
    [`GET /projects/${PROJECT_ID}/reporting/visitors/last-week`]: json({ data: { visits: { records: [], total: 0, previous_total: 0 }, visits_length: { records: [], total: 0, previous_total: 0 } } }),
    [`GET /projects/${PROJECT_ID}/reporting/bandwidth/last-week`]: json({ data: { records: [], total: 0 } }),
  }
}

/** Answers the API of project 41 for a dialog. A request nobody answers is listed in the returned array. */
async function installFake (page: Page, dialog: Dialog, theme: ThemeName): Promise<string[]> {
  const translation = JSON.parse(readFileSync(new URL('translation.en.json', FIXTURES), 'utf8'))
  const unhandled: string[] = []
  const json = (route: Route, body: unknown, status = 200) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) })
  const handlers: Record<string, Handler> = dialog === 'ftp' ? ftpProjectHandlers() : accessHandlers()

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
      const resolved = typeof spec === 'function' ? spec({ home: homeFor(theme), query: url.searchParams }) : spec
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
  // Called after the `/api/**` route: a later route wins, so this `/home` carries the capabilities and the theme.
  await setBrandAndTheme(page, BRANDS[0], theme)
  await page.route('**/api/home', route => json(route, homeFor(theme)))
  await page.route('**/dns.google/**', route => json(route, INSTANCE_PAGE_DNS))
  return unhandled
}

interface Measure { id: string, width: number, height: number, radius: string, dx: number, dy: number }

/** Button size and the offset of the drawn icon (the union of the SVG path boxes) from the button centre. */
async function measure (page: Page, selector: string): Promise<Measure[]> {
  return page.evaluate((sel: string) => {
    return [...document.querySelectorAll<HTMLElement>(sel)].map(btn => {
      const b = btn.getBoundingClientRect()
      const paths = [...btn.querySelectorAll('svg path')].map(p => p.getBoundingClientRect())
      const cx = (Math.min(...paths.map(r => r.left)) + Math.max(...paths.map(r => r.right))) / 2
      const cy = (Math.min(...paths.map(r => r.top)) + Math.max(...paths.map(r => r.bottom))) / 2
      return { id: btn.dataset.testid ?? '', width: b.width, height: b.height, radius: getComputedStyle(btn).borderTopLeftRadius, dx: cx - (b.x + b.width / 2), dy: cy - (b.y + b.height / 2) }
    })
  }, selector)
}

const DIALOG_NAMES: Dialog[] = ['access', 'ftp']
const THEMES: ThemeName[] = ['light', 'dark']
const SCREENS = [1440, 375]

for (const dialog of DIALOG_NAMES) {
  for (const theme of THEMES) {
    for (const screen of SCREENS) {
      const spec = DIALOGS[dialog]
      test(`copy icons, ${spec.label}, ${theme}, ${screen}`, async ({ page }) => {
        await page.emulateMedia({ colorScheme: theme })
        await page.setViewportSize({ width: screen, height: 900 })
        const unhandled = await installFake(page, dialog, theme)

        if (dialog === 'access') {
          await page.goto(`/projects/${PROJECT_ID}/general`)
          // TopBarTitle.vue:92: the project URL opens the popup.
          await page.locator('[data-testid="instance-url"]').first().click({ timeout: 60_000 })
        } else {
          await page.goto(`/projects/${PROJECT_ID}/advanced/ftp`)
          const row = page.getByTestId('ftp-table').locator('tbody tr').first()
          await expect(row).toBeVisible({ timeout: 60_000 })
          // The Info button is the first row action. It is found by its name because the 375 px layout has no `.actions-row`.
          await row.getByRole('button', { name: 'Show Access Details' }).evaluate(node => (node as HTMLElement).click())
          await expect(page.getByTestId('ftp-modal').getByTestId('login-details')).toBeVisible()
        }
        await expect(page.locator(spec.selector).first()).toBeVisible({ timeout: 60_000 })
        // Let the dialog finish its opening animation before measuring.
        await page.waitForTimeout(800)

        const measured = await measure(page, spec.selector)
        await page.screenshot({ path: `${SHOTS_DIR}/${dialog}-${theme}-${screen}.png` })
        expect(unhandled, 'unhandled /api requests').toEqual([])

        const failures: string[] = []
        const near = (label: string, actual: number, expected: number) => {
          if (Math.abs(actual - expected) > TOLERANCE) {
            failures.push(`${label}: ${actual.toFixed(2)} (expected ${expected.toFixed(2)})`)
          }
        }
        for (const item of measured) {
          near(`${item.id} width`, item.width, BUTTON_SIZE)
          near(`${item.id} height`, item.height, BUTTON_SIZE)
          near(`${item.id} dx`, item.dx, 0)
          near(`${item.id} dy`, item.dy, 0)
          if (item.radius !== BUTTON_RADIUS) {
            failures.push(`${item.id} radius: ${item.radius} (expected ${BUTTON_RADIUS})`)
          }
        }
        const summary = measured.map(item => `${item.id} ${item.width}x${item.height} dx=${item.dx.toFixed(2)} dy=${item.dy.toFixed(2)}`).join('; ')
        console.log(`COPY-ICON ${dialog} ${theme} ${screen}: ${summary}`)
        expect(measured.length, `copy buttons found: ${summary}`).toBe(spec.expected)
        expect(failures, summary).toEqual([])
      })
    }
  }
}
