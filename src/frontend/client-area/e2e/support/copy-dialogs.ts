import type { Handler } from '../../parity/states/state'
import type { ThemeName } from './brand-gallery'
import type { Page, Route } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { expect } from '@playwright/test'
import { ftpProjectHandlers } from '../../parity/states/ftp'
import { INSTANCE_PAGE_DNS, INSTANCE_PAGE_PRIVILEGES, instancePageRaw } from '../../parity/states/instance'
import { shellHandlers, shellHome } from '../../parity/states/shell'
import { SINGLE_SERVER_CAPABILITIES } from '../../src/shared/session/capabilities.fixtures'
import { BRANDS, setBrandAndTheme } from './brand-gallery'

// The fake API and the dialog openers shared by the specs that need real copy buttons in a browser: `copy-icon-centre.spec.ts` and
// `copy-tooltip-hover.spec.ts`. There is no backend, so the fake stands in for a built panel. It does not use `support/fixtures.ts`,
// whose automatic `backend` fake would answer instead.
// The Access Details data is the General page state of project 41 with `app_credentials`; the FTP data comes from `parity/states/ftp.ts` (`ftpProjectHandlers`).

const FIXTURES = new URL('../../parity/fixtures/lite/', import.meta.url)
export const PROJECT_ID = 41

export type Dialog = 'access' | 'ftp'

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

export const DIALOGS: Record<Dialog, { label: string, selector: string, expected: number }> = {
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
export async function installFake (page: Page, dialog: Dialog, theme: ThemeName): Promise<string[]> {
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

/** Opens the dialog and waits until its first copy button is visible and the opening animation is over. */
export async function openDialog (page: Page, dialog: Dialog): Promise<void> {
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
  await expect(page.locator(DIALOGS[dialog].selector).first()).toBeVisible({ timeout: 60_000 })
  // Let the dialog finish its opening animation before measuring.
  await page.waitForTimeout(800)
}
