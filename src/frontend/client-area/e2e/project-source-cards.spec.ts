import type { Page, Route } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { expect, test } from '@playwright/test'
import { INSTANCE_PAGE_DNS, INSTANCE_PAGE_PRIVILEGES, instancePageRaw } from '../parity/states/instance'
import { shellHandlers, shellHome } from '../parity/states/shell'
import { SINGLE_SERVER_CAPABILITIES } from '../src/shared/session/capabilities.fixtures'
import { BRANDS, setBrandAndTheme, type ThemeName } from './support/brand-gallery'

// The source cards of the General page (Git, Files and the WordPress Installation card, list layout) against a fake API, in light and dark mode. There is no
// backend here, so this spec stands in for a built panel: it asserts the chip and the rows of each state and saves screenshots to compare
// with the mockup sketches (`#source-behind`, `#source-ok`, `#source-files`, `#source-wp`). The screenshots go to the Playwright output folder
// (`test-results/source-cards/`), which is not committed. It does not use `support/fixtures.ts`, whose automatic `backend` fake would answer instead.
// The data shapes are copied from `parity/states/instance-frame.parity.ts` (`sourceState`, the git and files states, the WordPress update states); that file stays untouched.
// Run: `E2E_PORT=4191 npx playwright test e2e/project-source-cards.spec.ts`.

test.use({ viewport: { width: 1440, height: 900 }, timezoneId: 'UTC', locale: 'en-US' })
test.setTimeout(120_000)

const FIXTURES = new URL('../parity/fixtures/lite/', import.meta.url)
const SHOTS_DIR = 'test-results/source-cards'

// `hosting.manage_containers` is what makes the Manage row button show (with `is_container` and the `containers` section of `/home`).
const PRIVILEGES = [...INSTANCE_PAGE_PRIVILEGES, 'general.redeploy', 'general.manage_git', 'hosting.manage_containers']

const APP_HEALTH_OK = {
  data: { available: true, healthy: true, serving: 'ok', ports: [{ port: 8000, status: 'ok', http_code: 200, detail: 'HTTP 200' }], checks: [] },
}

const SOURCE_GIT = {
  available: true,
  stack: { label: 'Node.js' },
  database: { present: true, label: 'MariaDB 11' },
  last_deploy: { status: 'finished', commit: 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678', finished_at: '2026-10-04T09:30:00Z' },
  deploy_steps: {
    dependencies: { commands: ['npm install'], skippable: true },
    build: { commands: ['npm run build'], skippable: true },
    migrations: { commands: [], skippable: false },
  },
  warnings: [],
}

const SOURCE_FILES = {
  available: true,
  stack: { label: 'Node.js' },
  database: { present: true, label: 'MariaDB 11' },
  last_deploy: { status: 'finished', finished_at: '2026-10-20T10:15:00Z' },
  warnings: [],
}

const GIT_CONNECTED = { connected: true, id: 3, repo_url: 'https://github.com/acme/studio-blog.git', branch: 'main', commits_behind: 0, last_deployed_commit_hash: 'a1b2c3d' }

interface Scenario {
  id: string
  project: Record<string, unknown>
  /** `GET /projects/41/source` answer; absent for a WordPress project. */
  source?: unknown
  /** `GET /projects/41/git` answer; absent for a files project. */
  git?: unknown
}

const SCENARIOS: Scenario[] = [
  {
    id: 'source-behind',
    project: { source: { type: 'git', repo_name: 'acme/studio-blog', branch: 'develop', database: { present: true, label: 'MariaDB 11' } }, git_repository: GIT_CONNECTED },
    source: SOURCE_GIT,
    git: { data: { commits_behind: 3 } },
  },
  {
    id: 'source-ok',
    project: { source: { type: 'git', repo_name: 'acme/studio-blog', branch: 'develop', database: { present: true, label: 'MariaDB 11' } }, git_repository: GIT_CONNECTED },
    source: SOURCE_GIT,
    git: { data: { commits_behind: 0 } },
  },
  {
    id: 'source-files',
    project: {
      source: { type: 'files', database: { present: true, label: 'MariaDB 11' }, last_deploy: { status: 'finished', finished_at: '2026-10-20T10:15:00Z' } },
      details: { detected_stack: { label: 'Node.js' }, archive_size: 5_242_880 },
    },
    source: SOURCE_FILES,
  },
  {
    // WordPress 6.4.0 with an update available, WooCommerce not installed (data as `instance-frame.parity.ts` and `instances.ts` give it).
    id: 'source-wp',
    project: { type: 'wordpress', app_type: 'wordpress', version: '6.4.0', update_details: { available_updates: ['6.5.0'] }, plugin_details: [], is_container: false },
  },
]

/** The lite `/home` with the theme of the mode and the `hosting_sections` capability (the fixture has none), so the Manage row button shows. */
function homeFor (theme: ThemeName): Record<string, unknown> {
  const home = JSON.parse(readFileSync(new URL('home.json', FIXTURES), 'utf8'))
  home.app.theme.style = { ...home.app.theme.style, darkMode: theme === 'dark' }
  return shellHome({
    app: { ...home.app, capabilities: SINGLE_SERVER_CAPABILITIES },
    user: { is_ss_default: true, has_hosting_access: true },
  })
}

/** Answers the API of project 41 for a scenario. A request nobody answers is listed in the returned array. */
async function installFake (page: Page, scenario: Scenario, theme: ThemeName): Promise<string[]> {
  const translation = JSON.parse(readFileSync(new URL('translation.en.json', FIXTURES), 'utf8'))
  const unhandled: string[] = []
  const json = (route: Route, body: unknown, status = 200) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) })
  const handlers: Record<string, unknown> = {
    ...Object.fromEntries(Object.entries(shellHandlers([], 'projects')).map(([key, handler]) => [key, (handler as { json?: unknown }).json])),
    'GET /projects/41': { data: instancePageRaw(41, { name: 'Studio Blog', url: 'https://studio.example.com', type: 'custom', app_type: 'custom', privileges: PRIVILEGES, is_container: true, ...scenario.project }) },
    // The frame reads `/source` for every project; a WordPress project gets "not available".
    'GET /projects/41/source': { data: scenario.source ?? { available: false } },
    'GET /projects/41/wordpress/updates': { data: { wp_version: '6.4.0', available_updates: ['6.5.0'] } },
    'GET /projects/41/app-health': APP_HEALTH_OK,
    'GET /projects/41/wordpress/maintenance-mode': { status: false },
    'GET /projects/41/wordpress/debug-mode': { status: false },
    'GET /projects/41/wordpress/automatic-backup': { data: { enabled: false } },
    'GET /server-accounts/1/ssl/certificate/detected': { data: null },
    'GET /projects/41/reporting/visitors/last-week': { data: { visits: { records: [], total: 0, previous_total: 0 }, visits_length: { records: [], total: 0, previous_total: 0 } } },
    'GET /projects/41/reporting/bandwidth/last-week': { data: { records: [], total: 0 } },
    // The analytics cards ask which domains a report can use (`getReportingDomains`, `{ data: string[] }`).
    'GET /projects/41/reporting/domains': { data: ['studio.example.com'] },
    ...(scenario.git === undefined ? {} : { 'GET /projects/41/git': scenario.git }),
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
  // Called after the `/api/**` route: a later route wins, so this `/home` carries the capabilities. `setBrandAndTheme` also sets the brand and the gravatar block.
  await setBrandAndTheme(page, BRANDS[0], theme)
  await page.route('**/api/home', route => json(route, homeFor(theme)))
  await page.route('**/dns.google/**', route => json(route, INSTANCE_PAGE_DNS))
  return unhandled
}

function sourceCard (page: Page, title = 'Source') {
  return page.locator('.v-card', { has: page.locator('.info-card__title-text', { hasText: title }) })
}

function row (page: Page, label: string, title = 'Source') {
  return sourceCard(page, title).locator('.source-info-row', { has: page.locator('.source-info-row__label', { hasText: label }) })
}

for (const theme of ['light', 'dark'] as const) {
  test.describe(`source cards, ${theme} mode`, () => {
    test.use({ colorScheme: theme })

    for (const scenario of SCENARIOS) {
      test(scenario.id, async ({ page }) => {
        const unhandled = await installFake(page, scenario, theme)
        await page.goto('/projects/41/general')
        const wordpress = scenario.id === 'source-wp'
        const card = sourceCard(page, wordpress ? 'Installation' : 'Source')
        // The first load of the project frame can take long while other jobs run on the machine.
        await expect(card).toBeVisible({ timeout: 60_000 })
        const chip = card.locator('.v-card-title .status-label')

        if (wordpress) {
          await expect(chip).toHaveText('Update available')
          await expect(row(page, 'WordPress', 'Installation')).toContainText('6.4.0')
          await expect(row(page, 'WooCommerce', 'Installation')).toContainText('Not Installed')
          await expect(row(page, 'WooCommerce', 'Installation').locator('.v-btn')).toHaveText('Install Now')
          await expect(card.locator('.v-card-actions .v-btn')).toContainText('Update')
          await card.screenshot({ path: `${SHOTS_DIR}/${scenario.id}-${theme}-card.png` })
          await page.screenshot({ path: `${SHOTS_DIR}/${scenario.id}-${theme}-page.png` })
          expect(unhandled, 'unhandled /api requests').toEqual([])
          return
        }

        if (scenario.id === 'source-behind') {
          await expect(chip).toHaveText('3 new commits')
          await expect(row(page, 'Repository')).toContainText('acme/studio-blog, main, ')
          await expect(row(page, 'Repository')).toContainText('ago')
          await expect(card.locator('.v-card-actions .v-btn')).toHaveText('Deploy new commits')
        } else if (scenario.id === 'source-ok') {
          await expect(chip).toHaveText('Up to date')
          await expect(row(page, 'Repository')).toContainText('acme/studio-blog, main, ')
          await expect(card.locator('.v-card-actions .v-btn')).toHaveText('Redeploy')
        } else {
          await expect(chip).toHaveText('Deployed')
          await expect(row(page, 'Files')).toContainText('Node.js, ')
          await expect(row(page, 'Files')).toContainText('ago')
          await expect(card.locator('.v-card-actions .v-btn')).toContainText('Upload new version')
        }
        await expect(row(page, 'Database')).toContainText('MariaDB 11')
        await expect(row(page, 'Database').locator('.v-btn')).toHaveText('Manage')
        await expect(row(page, 'Database').locator('.v-btn')).toHaveAttribute('href', '/projects/41/advanced/containers')

        await card.screenshot({ path: `${SHOTS_DIR}/${scenario.id}-${theme}-card.png` })
        await page.screenshot({ path: `${SHOTS_DIR}/${scenario.id}-${theme}-page.png` })
        expect(unhandled, 'unhandled /api requests').toEqual([])
      })
    }
  })
}

// At 1440 px the failed install's chip must not squeeze the card title to "Installatio / n". The title keeps its word whole and
// the chip goes under it when both do not fit in one row.
test('a failed install keeps the Installation title in one line', async ({ page }) => {
  const scenario: Scenario = {
    id: 'source-wp-failed',
    project: { type: 'wordpress', app_type: 'wordpress', plugin_details: [], is_container: false, async_status: { installation: 'failed' } },
  }
  await installFake(page, scenario, 'light')
  await page.goto('/projects/41/general')
  const card = sourceCard(page, 'Installation')
  await expect(card).toBeVisible({ timeout: 60_000 })
  await expect(card.locator('.v-card-title .status-label')).toHaveText('Installation failed.')

  const title = card.locator('.info-card__title-text')
  await expect(title).toHaveText('Installation')
  const lineHeight = await title.evaluate(element => Number.parseFloat(getComputedStyle(element).lineHeight))
  const box = await title.boundingBox()
  expect(box).not.toBeNull()
  expect(box!.height).toBeLessThan(lineHeight * 1.5)
  await card.screenshot({ path: `${SHOTS_DIR}/source-wp-failed-light-card.png` })
})

// The loading skeleton of a source row is the same 18 px line as the loaded value: a 110x12 bar, centred in the line, at the x of the label,
// and the card does not change its size when the answer of `/source` arrives (base#421 note 618082). At 1440 px the card is stretched by its
// row, so the rows and the body are the real check there, not the card height.
interface Rect { x: number, y: number, w: number, h: number }
interface RowBoxes { row: Rect, label: Rect, skeleton: Rect | null, bone: Rect | null, value: Rect | null }
interface CardBoxes { card: Rect, body: Rect, actions: Rect, rows: RowBoxes[] }

async function measureCard (page: Page): Promise<CardBoxes> {
  return page.evaluate(() => {
    const rect = (element: Element | null): Rect | null => {
      if (!element) {
        return null
      }
      const box = element.getBoundingClientRect()
      return { x: box.x, y: box.y, w: box.width, h: box.height }
    }
    const card = [...document.querySelectorAll('.v-card')].find(item => item.querySelector('.info-card__title-text')?.textContent?.includes('Source'))!
    return {
      card: rect(card)!,
      body: rect(card.querySelector('.v-card-text'))!,
      actions: rect(card.querySelector('.v-card-actions'))!,
      rows: [...card.querySelectorAll('.source-info-row')].map(item => ({
        row: rect(item)!,
        label: rect(item.querySelector('.source-info-row__label'))!,
        skeleton: rect(item.querySelector('.source-info-row__skeleton')),
        bone: rect(item.querySelector('.source-info-row__skeleton .v-skeleton-loader__text')),
        value: rect(item.querySelector('.source-info-row__value')),
      })),
    }
  })
}

test.describe('source card skeleton rows', () => {
  for (const theme of ['light', 'dark'] as const) {
    for (const width of [1440, 390]) {
      for (const id of ['source-ok', 'source-files']) {
        test(`${id} ${theme} ${width}`, async ({ page }) => {
          await page.setViewportSize({ width, height: width === 1440 ? 900 : 844 })
          await page.emulateMedia({ colorScheme: theme })
          const scenario = SCENARIOS.find(item => item.id === id)!
          await installFake(page, scenario, theme)
          let release!: () => void
          const gate = new Promise<void>(resolve => {
            release = resolve
          })
          // A later route wins: hold `/source`, then hand over to the fake handler.
          await page.route('**/api/projects/41/source', async route => {
            await gate
            await route.fallback()
          })
          await page.goto('/projects/41/general')
          const card = sourceCard(page, 'Source')
          await expect(card).toBeVisible({ timeout: 60_000 })
          await expect(card.locator('.source-info-row__skeleton').first()).toBeVisible()
          // The `/git` answer must be in, so the chip is not part of the difference.
          if (id === 'source-ok') {
            await expect(card.locator('.v-card-title .status-label')).toBeVisible()
          }
          const loading = await measureCard(page)
          await card.screenshot({ path: `${SHOTS_DIR}/skeleton-${id}-${theme}-${width}-loading.png` })

          // A row fed by `/git` (the Repository row) shows its value already; the rows fed by `/source` show the skeleton.
          const skeletonRows = loading.rows.filter(item => item.skeleton !== null)
          expect(skeletonRows.length).toBeGreaterThan(0)
          for (const item of skeletonRows) {
            expect(item.bone, 'text bone').not.toBeNull()
            const root = item.skeleton!
            const bone = item.bone!
            expect(root.h).toBeCloseTo(18, 0)
            expect(root.w).toBeCloseTo(110, 0)
            expect(bone.w).toBeCloseTo(110, 0)
            expect(bone.h).toBeCloseTo(12, 0)
            expect(bone.x).toBeGreaterThanOrEqual(root.x - 0.5)
            expect(bone.x + bone.w).toBeLessThanOrEqual(root.x + root.w + 0.5)
            expect(bone.y).toBeGreaterThanOrEqual(root.y - 0.5)
            expect(bone.y + bone.h).toBeLessThanOrEqual(root.y + root.h + 0.5)
            expect(Math.abs(bone.x - item.label.x)).toBeLessThanOrEqual(0.5)
            expect(Math.abs((bone.y + bone.h / 2) - (root.y + root.h / 2))).toBeLessThanOrEqual(0.5)
          }

          release()
          await expect(card.locator('.source-info-row__skeleton')).toHaveCount(0)
          await expect(card.locator('.source-info-row__value').first()).toBeVisible()
          const loaded = await measureCard(page)
          await card.screenshot({ path: `${SHOTS_DIR}/skeleton-${id}-${theme}-${width}-loaded.png` })

          expect(loaded.rows).toHaveLength(loading.rows.length)
          for (const [index, item] of loaded.rows.entries()) {
            expect(Math.abs(item.row.h - loading.rows[index].row.h), `row ${index} height`).toBeLessThanOrEqual(0.5)
            expect(item.value, `row ${index} value`).not.toBeNull()
            const bone = loading.rows[index].bone
            if (bone) {
              expect(Math.abs(item.value!.x - bone.x), `row ${index} value left`).toBeLessThanOrEqual(0.5)
            }
          }
          expect(Math.abs(loaded.body.h - loading.body.h), 'body height').toBeLessThanOrEqual(0.5)
          expect(Math.abs((loaded.actions.y - loaded.card.y) - (loading.actions.y - loading.card.y)), 'actions top').toBeLessThanOrEqual(0.5)
          expect(Math.abs(loaded.card.h - loading.card.h), 'card height').toBeLessThanOrEqual(0.5)
        })
      }
    }
  }
})
