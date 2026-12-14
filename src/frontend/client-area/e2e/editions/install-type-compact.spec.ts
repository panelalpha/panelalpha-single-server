import type { Locator, Page } from '@playwright/test'
import { EDITIONS } from '../support/editions'
import { expect, test } from '../support/fixtures'
import { missingTranslationKeys, openAs } from './edition-page'

// The first wizard step ("How do you want to create your project?", `OnboardingChooseInstallationTypeModal`) measured in a real browser: jsdom has
// no layout, so it cannot see the dialog height, where the icon sits next to the text, the locked GO! row or whether Continue is on the screen.
// It checks (1) the order of the rows (WordPress, Git, Files, Backup, GO!), (2) that the whole dialog card fits a 1920 x 950 screen and is at most
// 660 px high, (3) in every row the icon is left of the title and the description starts at the title's left edge, with the icon centred on the
// text block, (4) the locked GO! row is the last one, at most 100 px high at 1920 px, with the Connect link in its right third, (5) Continue is
// inside the screen at 1366 x 768, 1366 x 600 and 375 x 812 (where the dialog scrolls, the footer sticks to the screen's bottom edge and nothing shows under it), and (6) the keyboard path:
// Tab from the checked radio reaches the Connect link without changing the choice, and Enter on it closes the wizard.
// Cases: A all five rows, GO! locked; B all five, GO! paired; C WordPress, Git, Files only; D those and Backup (no GO!). Light theme, plus
// the dark theme of A (screenshot only). Assertions are soft, so every case lists all of its own failures.
// Fake: the editions backend (`support/fake-editions-api.ts`, Community edition) with its `homePatch` hook changing the service's onboarding
// options and `app.hub_paired`. Screenshots go to the Playwright output folder (`test-results/install-type-compact/`), which is not committed.
// Run: `E2E_PORT=4193 npx playwright test e2e/editions/install-type-compact.spec.ts`. CI does not run e2e (`npm test` is the unit suite).

test.setTimeout(120_000)
test.use({ timezoneId: 'UTC', locale: 'en-US', colorScheme: 'light' })

const SHOTS_DIR = 'test-results/install-type-compact'
const MODAL = 'onboarding-installation-type-modal'
const ORDER = ['wordpress', 'git', 'files', 'backup', 'go']
const MAX_CARD_HEIGHT = 660
const MAX_LOCKED_ROW_HEIGHT = 100
const TOLERANCE = 1

interface Case {
  key: string
  title: string
  types: { wordpress: boolean, git: boolean, files: boolean, go: boolean }
  backup: boolean
  paired: boolean
  /** The rows expected, in order. */
  rows: string[]
}

const ALL = { wordpress: true, git: true, files: true, go: true }
const NO_GO = { wordpress: true, git: true, files: true, go: false }
const CASES: Record<'A' | 'B' | 'C' | 'D', Case> = {
  A: { key: 'A', title: 'all five, GO! locked', types: ALL, backup: true, paired: false, rows: ORDER },
  B: { key: 'B', title: 'all five, GO! paired', types: ALL, backup: true, paired: true, rows: ORDER },
  C: { key: 'C', title: 'WordPress, Git, Files', types: NO_GO, backup: false, paired: false, rows: ['wordpress', 'git', 'files'] },
  D: { key: 'D', title: 'WordPress, Git, Files, Backup', types: NO_GO, backup: true, paired: false, rows: ['wordpress', 'git', 'files', 'backup'] },
}

interface Box { x: number, y: number, width: number, height: number }

async function openStep (page: Page, editions: Parameters<typeof openAs>[1], testCase: Case, dark = false): Promise<void> {
  editions.homePatch = home => {
    const service = home.user.services[0]
    service.onboarding.installation_type = { ...service.onboarding.installation_type, ...testCase.types }
    service.create_instance_from_backup_enabled = testCase.backup
    home.app.hub_paired = testCase.paired
    home.app.theme.style = { ...home.app.theme.style, darkMode: dark }
  }
  await openAs(page, editions, EDITIONS.community, '/projects')
  // The navbar button on a desktop, the button of the projects page (or the floating one) on a phone.
  await page.locator('[data-testid="shell-add-new"]:visible, [data-testid="instances-add-project"]:visible, [data-testid="shell-fab"]:visible').first().click()
  await expect(page.getByTestId(MODAL)).toBeVisible()
  // Let the dialog settle (fonts, the icons of the rows) before measuring.
  await page.evaluate(async () => document.fonts.ready.then(() => undefined))
  await expect(page.getByTestId(MODAL).locator('.selection-box')).toBeVisible()
}

const modal = (page: Page): Locator => page.getByTestId(MODAL)
const card = (page: Page): Locator => modal(page).locator('.onboarding-modal')
const rowsOf = (page: Page): Locator => modal(page).locator('.selection-box > *')

async function box (locator: Locator): Promise<Box> {
  const result = await locator.boundingBox()
  if (result === null) {
    throw new Error('Element has no box')
  }
  return result
}

/** The row's own key: the radio value, or `go` for the locked row. */
async function rowKeys (page: Page): Promise<string[]> {
  return rowsOf(page).evaluateAll(rows => rows.map(row => {
    if (row.dataset.testid === 'onboarding-installation-type-go-locked') {
      return 'go'
    }
    return row.querySelector('input[type="radio"]')?.getAttribute('value') ?? `unknown:${row.className}`
  }))
}

async function screenshot (page: Page, name: string): Promise<void> {
  await page.screenshot({ path: `${SHOTS_DIR}/${name}.png` })
  await test.info().attach(name, { path: `${SHOTS_DIR}/${name}.png`, contentType: 'image/png' })
}

async function assertNoMissingKeys (page: Page): Promise<void> {
  expect.soft(await missingTranslationKeys(page), 'missing translation keys').toEqual([])
}

/** The order of the rows (cases A, B, D). */
async function assertOrder (page: Page, testCase: Case): Promise<void> {
  expect.soft(await rowKeys(page), `row order of case ${testCase.key}`).toEqual(testCase.rows)
}

/** Every row: the icon is left of the title, the description starts at the title's left edge, the icon is centred on the text block. */
async function assertRowLayout (page: Page): Promise<void> {
  const rows = await rowsOf(page).evaluateAll(elements => elements.map(element => {
    const rect = (target: Element | null) => {
      const r = target?.getBoundingClientRect()
      return r === undefined ? null : { left: r.left, right: r.right, top: r.top, bottom: r.bottom }
    }
    // The checked mark's icon is not the row's icon.
    const icon = [...element.querySelectorAll('.v-icon, img')].find(candidate => candidate.closest('.checkbox-big__check') === null) ?? null
    const key = element.dataset.testid === 'onboarding-installation-type-go-locked' ? 'go' : (element.querySelector('input[type="radio"]')?.getAttribute('value') ?? 'unknown')
    return { key, icon: rect(icon), title: rect(element.querySelector('h5')), description: rect(element.querySelector('p.font-weight-light')) }
  }))
  for (const row of rows) {
    const { key, icon, title, description } = row
    if (icon === null || title === null || description === null) {
      expect.soft(false, `row ${key}: icon, title and description are found`).toBe(true)
      continue
    }
    expect.soft(icon.right, `row ${key}: icon right edge (${icon.right}) is left of the title (${title.left})`).toBeLessThanOrEqual(title.left)
    expect.soft(Math.abs(description.left - title.left), `row ${key}: description left (${description.left}) equals title left (${title.left})`).toBeLessThanOrEqual(TOLERANCE)
    const centre = (icon.top + icon.bottom) / 2
    expect.soft(centre, `row ${key}: icon centre (${centre}) is below the title top (${title.top})`).toBeGreaterThanOrEqual(title.top)
    expect.soft(centre, `row ${key}: icon centre (${centre}) is above the description bottom (${description.bottom})`).toBeLessThanOrEqual(description.bottom)
  }
}

/** The locked GO! row: last in the list, with the Connect link; its height and the link's place at 1920 px, only visible and inside at 375 px. */
async function assertLockedRow (page: Page, wide: boolean): Promise<void> {
  const locked = page.getByTestId('onboarding-installation-type-go-locked')
  const connect = locked.getByTestId('onboarding-installation-type-go-connect')
  await expect.soft(connect, 'the Connect link is inside the locked row').toHaveCount(1)
  expect.soft(await rowKeys(page).then(keys => keys.at(-1)), 'the locked row is the last one').toBe('go')
  const isLast = await locked.evaluate(element => element.parentElement?.lastElementChild === element)
  expect.soft(isLast, 'the locked row is the last child of the list').toBe(true)
  if (await connect.count() === 0) {
    return
  }
  const rowBox = await box(locked)
  const linkBox = await box(connect)
  if (wide) {
    expect.soft(rowBox.height, `locked row height (${rowBox.height})`).toBeLessThanOrEqual(MAX_LOCKED_ROW_HEIGHT)
    const centre = linkBox.x + linkBox.width / 2
    expect.soft(centre, `the link's centre (${centre}) is in the right third of the row (from ${rowBox.x + rowBox.width * 2 / 3})`).toBeGreaterThanOrEqual(rowBox.x + rowBox.width * 2 / 3)
  } else {
    await expect.soft(connect, 'the Connect link is visible').toBeVisible()
    expect.soft(linkBox.x, 'the link is inside the row (left)').toBeGreaterThanOrEqual(rowBox.x - TOLERANCE)
    expect.soft(linkBox.x + linkBox.width, 'the link is inside the row (right)').toBeLessThanOrEqual(rowBox.x + rowBox.width + TOLERANCE)
    expect.soft(linkBox.y, 'the link is inside the row (top)').toBeGreaterThanOrEqual(rowBox.y - TOLERANCE)
    expect.soft(linkBox.y + linkBox.height, 'the link is inside the row (bottom)').toBeLessThanOrEqual(rowBox.y + rowBox.height + TOLERANCE)
  }
}

/** The dialog's scrolling box (`.v-overlay__content` of the dialog). */
const scrollBox = (page: Page): Locator => modal(page).locator('> .v-overlay__content')

async function scrolls (page: Page): Promise<{ scrollHeight: number, clientHeight: number }> {
  return scrollBox(page).evaluate(element => ({ scrollHeight: element.scrollHeight, clientHeight: element.clientHeight }))
}

/** Continue is fully inside the viewport, with the dialog at the top (not scrolled). */
async function assertContinueInViewport (page: Page, viewportHeight: number): Promise<void> {
  expect.soft(await scrollBox(page).evaluate(element => element.scrollTop), 'the dialog is not scrolled').toBe(0)
  const continueButton = page.locator('.v-overlay--active').getByRole('button', { name: /Continue/ }).last()
  const continueBox = await box(continueButton)
  expect.soft(continueBox.y, `Continue top (${continueBox.y}) is on the screen`).toBeGreaterThanOrEqual(0)
  expect.soft(continueBox.y + continueBox.height, `Continue bottom (${continueBox.y + continueBox.height}) is on the screen (${viewportHeight})`).toBeLessThanOrEqual(viewportHeight)
}

/** The footer sits on the bottom edge of the screen and covers what scrolls under it: the point just above the edge is inside the footer. */
async function assertFooterAtBottom (page: Page, viewportHeight: number): Promise<void> {
  const footer = modal(page).locator('.installation-type__footer')
  const footerBox = await box(footer)
  expect.soft(footerBox.y + footerBox.height, `the footer's bottom (${footerBox.y + footerBox.height}) is the screen's bottom (${viewportHeight})`).toBeGreaterThanOrEqual(viewportHeight - TOLERANCE)
  const probe = { x: footerBox.x + footerBox.width / 2, y: viewportHeight - 2 }
  const insideFooter = await page.evaluate(({ x, y }) => document.elementFromPoint(x, y)?.closest('.installation-type__footer') !== null, probe)
  expect.soft(insideFooter, 'the point 2px above the screen edge belongs to the footer (no row shows under it)').toBe(true)
}

test.describe('first wizard step, desktop 1920 x 950', () => {
  test.use({ viewport: { width: 1920, height: 950 } })

  for (const testCase of Object.values(CASES)) {
    test(`case ${testCase.key} (${testCase.title}): rows${testCase.key === 'A' ? ', fit and locked row' : ''}`, async ({ page, editions }) => {
      await openStep(page, editions, testCase)
      if (testCase.key !== 'C') {
        await assertOrder(page, testCase)
      }
      await assertRowLayout(page)
      if (testCase.key === 'A') {
        const cardBox = await box(card(page))
        console.log(`case A 1920x950: dialog card ${cardBox.y} .. ${cardBox.y + cardBox.height}, height ${cardBox.height}`)
        expect.soft(cardBox.y, `the card's top (${cardBox.y}) is on the screen`).toBeGreaterThanOrEqual(0)
        expect.soft(cardBox.y + cardBox.height, `the card's bottom (${cardBox.y + cardBox.height}) is on the screen`).toBeLessThanOrEqual(950)
        expect.soft(cardBox.height, `the card's height (${cardBox.height})`).toBeLessThanOrEqual(MAX_CARD_HEIGHT)
        await assertLockedRow(page, true)
        const lockedBox = await box(page.getByTestId('onboarding-installation-type-go-locked'))
        console.log(`case A 1920x950: locked row height ${lockedBox.height}`)
      }
      await assertNoMissingKeys(page)
      await screenshot(page, `case-${testCase.key}-1920x950-light`)
    })
  }

  test('case A, dark theme: screenshot', async ({ page, editions }) => {
    await openStep(page, editions, CASES.A, true)
    await assertNoMissingKeys(page)
    await screenshot(page, 'case-A-1920x950-dark')
  })

  test('case A: Tab from the checked radio reaches the Connect link, Enter closes the wizard', async ({ page, editions }) => {
    await openStep(page, editions, CASES.A)
    const wordpress = modal(page).locator('input[type="radio"][value="wordpress"]')
    // The radio group has one tab stop: the checked radio, or the first one when none is checked.
    await modal(page).locator('label.checkbox-big').first().click()
    await expect(wordpress).toBeChecked()
    await wordpress.focus()
    await page.keyboard.press('Tab')
    const connect = page.getByTestId('onboarding-installation-type-go-connect')
    await expect.soft(connect, 'focus is on the Connect link after Tab').toBeFocused()
    await expect.soft(wordpress, 'the checked radio has not changed').toBeChecked()
    expect.soft(await modal(page).locator('input[type="radio"]:checked').evaluateAll(inputs => inputs.map(input => (input as HTMLInputElement).value)), 'only the WordPress radio is checked').toEqual(['wordpress'])
    await page.keyboard.press('Enter')
    // `goConnectHub` closes the wizard and opens Settings.
    await expect.soft(modal(page), 'Enter on the link closes the wizard').toHaveCount(0)
    await assertNoMissingKeys(page)
  })
})

const SMALL = [
  { width: 1366, height: 768, scrolls: false },
  { width: 1366, height: 600, scrolls: true },
  { width: 375, height: 812, scrolls: true },
]

for (const size of SMALL) {
  test.describe(`first wizard step, ${size.width} x ${size.height}`, () => {
    test.use({ viewport: { width: size.width, height: size.height } })

    test(`case A: Continue is on the screen${size.scrolls ? ' while the dialog scrolls' : ', nothing scrolls'}`, async ({ page, editions }) => {
      await openStep(page, editions, CASES.A)
      const { scrollHeight, clientHeight } = await scrolls(page)
      const cardBox = await box(card(page))
      console.log(`case A ${size.width}x${size.height}: dialog card height ${cardBox.height}, scrollHeight ${scrollHeight}, clientHeight ${clientHeight}`)
      if (size.scrolls) {
        expect.soft(scrollHeight, `the dialog box scrolls (${scrollHeight} > ${clientHeight})`).toBeGreaterThan(clientHeight)
      } else {
        expect.soft(scrollHeight, `the dialog box does not scroll (${scrollHeight} <= ${clientHeight})`).toBeLessThanOrEqual(clientHeight)
      }
      await assertContinueInViewport(page, size.height)
      if (size.scrolls) {
        await assertFooterAtBottom(page, size.height)
      }
      if (size.width === 375) {
        await assertLockedRow(page, false)
      }
      await assertNoMissingKeys(page)
      await screenshot(page, `case-A-${size.width}x${size.height}-light`)
    })
  })
}
