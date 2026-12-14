import type { Page, Route } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { expect, test } from '@playwright/test'
import { liteOnboardingHome, onboardingService } from '../parity/states/onboarding'
import { shellHandlers } from '../parity/states/shell'
import { SINGLE_SERVER_CAPABILITIES } from '../src/shared/session/capabilities.fixtures'

// The search of Add New > PanelAlpha GO! > Choose an App measured in a real browser, against a fake API: jsdom has no layout, so it cannot see a
// hint cut by its field (base#411 note 616797: "Search by name, category or what it replaces (e" on a desktop, "Search by name," on a phone).
// It asserts that the hint the field shows fits its text box (the hint's width in the input's own font, against the input's content width) and
// that the field's accessible name is the full hint. Cases: 1920x950, 1440x900, 1366x768, 1280x800, 1200x800, 1199x800, 1024x768, 768x1024
// and 390x844. Screenshots of the toolbar go to the Playwright output folder (`test-results/go-catalog-search/`), which is not committed.
// There is no parity state: the catalog exists only in the new app (v1-only). It does not use `support/fixtures.ts`, whose automatic
// `backend` fake would answer instead. The `/home` services come from `parity/states/onboarding.ts`.
// Run: `E2E_PORT=4194 npx playwright test e2e/go-catalog-search.spec.ts`.

test.setTimeout(120_000)
test.use({ timezoneId: 'UTC', locale: 'en-US' })

const FIXTURES = new URL('../parity/fixtures/lite/', import.meta.url)
const SHOTS_DIR = 'test-results/go-catalog-search'
const SERVICE_ID = 10
const FULL_HINT = 'Search by name, category or what it replaces (e.g. Notion)'

const VIEWPORTS = [
  { width: 1920, height: 950 },
  { width: 1440, height: 900 },
  { width: 1366, height: 768 },
  { width: 1280, height: 800 },
  { width: 1200, height: 800 },
  { width: 1199, height: 800 },
  { width: 1024, height: 768 },
  { width: 768, height: 1024 },
  { width: 390, height: 844 },
]

/** The lite `/home` with one active service that offers Git (a Go app deploys as a Git project) and a panel that reads Go's catalog. */
function home (): Record<string, unknown> {
  const fixture = JSON.parse(readFileSync(new URL('home.json', FIXTURES), 'utf8'))
  const result = liteOnboardingHome([
    onboardingService({ id: SERVICE_ID, onboarding: { installation_type: { git: true, files: true, go: true } } }),
  ])
  const app = result.app as Record<string, unknown>
  result.app = { ...app, capabilities: SINGLE_SERVER_CAPABILITIES, go_catalog: true, hub_paired: true, theme: fixture.app.theme }
  return result
}

const APP = {
  slug: 'memos',
  name: 'Memos',
  tagline: 'Lightweight notes',
  categories: ['Notes'],
  repository: 'https://github.com/usememos/memos',
  page_url: null,
  icon_url: null,
  cover_url: null,
  verified: '2026-11-10',
  tried_30_days: 12,
  ready_image: false,
  stars: 41_250,
  stars_updated_at: '2026-11-17T09:30:00Z',
  replaces: ['Notion'],
}

/** Answers the API of the catalog. A request nobody answers is listed in the returned array. */
async function installFake (page: Page): Promise<string[]> {
  const translation = JSON.parse(readFileSync(new URL('translation.en.json', FIXTURES), 'utf8'))
  const unhandled: string[] = []
  const json = (route: Route, body: unknown, status = 200) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) })
  const handlers: Record<string, unknown> = {
    ...Object.fromEntries(Object.entries(shellHandlers([], 'projects')).map(([key, handler]) => [key, (handler as { json?: unknown }).json])),
    // Shapes of `src/views/onboarding/go/go-catalog.api.ts` (`GoStatus`, `GoCategory`, `GoAppsPage`).
    'GET /go': { connected: true, available: true, plan: 'free' },
    'GET /go/categories': { data: [{ name: 'Notes', apps: 1 }] },
    'GET /go/apps': { data: [APP], meta: { current_page: 1, last_page: 1, total: 1544 } },
  }

  await page.route('**/api/**', async (route: Route) => {
    const request = route.request()
    const path = new URL(request.url()).pathname.replace(/^.*?\/api(?=\/)/, '')
    const key = `${request.method()} ${path}`
    if (request.method() === 'GET' && /^\/[A-Za-z_-]+\/translation\.json$/.test(path)) {
      await json(route, translation)
    } else if (key === 'GET /csrf-cookie') {
      await route.fulfill({ status: 204, body: '' })
    } else if (key === 'POST /broadcasting/auth') {
      await json(route, { message: 'Websocket disabled.' }, 403)
    } else if (key in handlers && handlers[key] !== undefined) {
      await json(route, handlers[key])
    } else {
      unhandled.push(key)
      await route.abort('failed')
    }
  })
  await page.route('**/api/home', route => json(route, home()))
  return unhandled
}

for (const viewport of VIEWPORTS) {
  test(`go catalog search hint fits, ${viewport.width}x${viewport.height}`, async ({ page }) => {
    await page.setViewportSize(viewport)
    await installFake(page)

    await page.goto('/projects')
    await page.getByTestId('instances-no-data-create').click({ timeout: 60_000 })
    const typeModal = page.getByTestId('onboarding-installation-type-modal')
    await typeModal.getByTestId('onboarding-installation-type-go').click({ timeout: 30_000 })
    await typeModal.locator('.onboarding-step-footer__buttons .v-btn').last().click()

    const input = page.getByTestId('go-catalog-search').locator('.v-text-field:not(.v-select) input')
    await expect(input).toBeVisible({ timeout: 30_000 })
    await page.waitForTimeout(500)

    const fit = await input.evaluate(el => {
      const field = el as HTMLInputElement
      const style = getComputedStyle(field)
      const context = document.createElement('canvas').getContext('2d')!
      context.font = style.font
      const room = field.clientWidth - Number.parseFloat(style.paddingLeft) - Number.parseFloat(style.paddingRight)
      return { hint: field.placeholder, label: field.getAttribute('aria-label'), text: context.measureText(field.placeholder).width, room }
    })
    // The toolbar alone: a full-page shot of the wide catalog shows only the blurred page behind the dialog.
    await page.getByTestId('go-catalog-search').screenshot({ path: `${SHOTS_DIR}/${viewport.width}x${viewport.height}.png` })
    console.log(`${viewport.width}x${viewport.height}: "${fit.hint}" ${fit.text.toFixed(1)} px in ${fit.room.toFixed(1)} px`)

    expect(fit.label).toBe(FULL_HINT)
    expect(fit.text, `"${fit.hint}" is ${fit.text.toFixed(1)} px, the field has ${fit.room.toFixed(1)} px`).toBeLessThanOrEqual(fit.room)
  })
}
