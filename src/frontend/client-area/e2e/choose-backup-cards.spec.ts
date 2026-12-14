import type { Page, Route } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { expect, test } from '@playwright/test'
import { liteOnboardingHome, onboardingService } from '../parity/states/onboarding'
import { shellHandlers } from '../parity/states/shell'
import { SINGLE_SERVER_CAPABILITIES } from '../src/shared/session/capabilities.fixtures'
import { BRANDS, setBrandAndTheme, type ThemeName } from './support/brand-gallery'

// The Choose Backup step of "Create from backup" (the cards, the list, the room for the ring and the footer) measured in a real browser, against a fake
// API: jsdom has no layout, so it cannot see a card cut off by its list, a ring that touches the list edge or a footer pushed off the screen. It asserts
// that no card is clipped (`scrollHeight <= clientHeight`), that a list of eight backups scrolls and stays within 360 px (+ 8 px), that the first and
// the last card keep 4 px of room above and below and 4 px at the sides (the hover and checked ring is 2 px), that the cards start where the title starts,
// that the picked card has a 2 px border and its check mark, that Continue and Cancel stay on the screen with the other-server note shown, and that no
// card of the installation type step (the step before) is clipped. The spec prints the footer's bottom edge and the viewport height of every case.
// Cases: 1, 3 and 8 backups, light and dark theme, 1920x950, 1366x768 and 375x812. Screenshots go to the Playwright output folder
// (`test-results/choose-backup/`), which is not committed.
// There is no parity state: this step exists only in the new app (v1-only). There is no backend here, so this spec stands in for a built panel. It does
// not use `support/fixtures.ts`, whose automatic `backend` fake would answer instead. The `/home` services come from `parity/states/onboarding.ts`.
// Run: `E2E_PORT=4193 npx playwright test e2e/choose-backup-cards.spec.ts`.

test.setTimeout(120_000)
test.use({ timezoneId: 'UTC', locale: 'en-US' })

const FIXTURES = new URL('../parity/fixtures/lite/', import.meta.url)
const SHOTS_DIR = 'test-results/choose-backup'
const TOLERANCE = 0.5
const RING_ROOM = 4
const LIST_MAX_HEIGHT = 360 + 8
const SERVICE_ID = 10
const OWN_SERVER = 1

interface Viewport { name: string, width: number, height: number }

const VIEWPORTS: Viewport[] = [
  { name: '1920x950', width: 1920, height: 950 },
  { name: '1366x768', width: 1366, height: 768 },
  { name: '375x812', width: 375, height: 812 },
]

interface Backup {
  [key: string]: unknown
  id: number
  instance_id: number
  domain: string
  name: string
  created_at: string
  size: number
  type: 'manual' | 'automatic'
  note: string | null
  server_id: number
  other_server_ids: number[]
}

function backup (id: number, patch: Partial<Backup> = {}): Backup {
  return {
    id,
    instance_id: 40 + id,
    domain: `site${id}.example.com`,
    name: `site${id}`,
    created_at: `2026-11-${String(20 - id).padStart(2, '0')}T10:00:00+00:00`,
    size: 1_048_576 * id,
    type: id % 2 === 0 ? 'automatic' : 'manual',
    note: null,
    server_id: OWN_SERVER,
    other_server_ids: [],
    ...patch,
  }
}

interface DataSet {
  name: string
  backups: Backup[]
  /** Index of the last card a user can pick (the other-server one in the 8 set). */
  lastUsable: number
  /** The set has a backup that goes onto another server, so the note shows when it is picked. */
  otherServer: boolean
}

const NOTE = 'Before the redesign, kept by Anna for the client review next week'
const EIGHT: Backup[] = [
  backup(1),
  backup(2),
  backup(3, { note: NOTE }),
  backup(4),
  backup(5),
  // No service can take it: the "no service on this server" hint shows and the card is disabled.
  backup(6, { server_id: 9, other_server_ids: [] }),
  backup(7),
  // Only another server can take it: its note shows when it is picked.
  backup(8, { server_id: 2, other_server_ids: [OWN_SERVER] }),
]

const DATA_SETS: DataSet[] = [
  { name: '1 backup', backups: [backup(1)], lastUsable: 0, otherServer: false },
  { name: '3 backups', backups: [backup(1), backup(2, { note: NOTE }), backup(3)], lastUsable: 2, otherServer: false },
  { name: '8 backups', backups: EIGHT, lastUsable: 7, otherServer: true },
]

/** The lite `/home` with one active service on a known server and the theme of the case (set here, not by the helper). */
function homeFor (theme: ThemeName): Record<string, unknown> {
  const fixture = JSON.parse(readFileSync(new URL('home.json', FIXTURES), 'utf8'))
  const home = liteOnboardingHome([
    onboardingService({
      id: SERVICE_ID,
      server_id: OWN_SERVER,
      create_instance_from_backup_enabled: true,
      // Two types, so the installation type step shows before the backup step.
      onboarding: { installation_type: { git: true, files: true } },
    }),
  ])
  const app = home.app as Record<string, unknown>
  home.app = {
    ...app,
    capabilities: SINGLE_SERVER_CAPABILITIES,
    theme: { ...fixture.app.theme, style: { ...fixture.app.theme.style, darkMode: theme === 'dark' } },
  }
  return home
}

/** Answers the API of the step. A request nobody answers is listed in the returned array. */
async function installFake (page: Page, backups: Backup[], theme: ThemeName): Promise<string[]> {
  const translation = JSON.parse(readFileSync(new URL('translation.en.json', FIXTURES), 'utf8'))
  const unhandled: string[] = []
  const json = (route: Route, body: unknown, status = 200) => route.fulfill({ status, contentType: 'application/json', body: JSON.stringify(body) })
  const handlers: Record<string, unknown> = {
    ...Object.fromEntries(Object.entries(shellHandlers([], 'projects')).map(([key, handler]) => [key, (handler as { json?: unknown }).json])),
    'GET /backups/restorable': { data: backups },
    [`GET /services/${SERVICE_ID}/domains`]: { data: [] },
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
  // Called after the `/api/**` route and after `setBrandAndTheme` (it registers its own `**\/api/home` with no onboarding service): a later route wins.
  await setBrandAndTheme(page, BRANDS[0], theme)
  await page.route('**/api/home', route => json(route, homeFor(theme)))
  return unhandled
}

for (const data of DATA_SETS) {
  for (const theme of ['light', 'dark'] as ThemeName[]) {
    for (const viewport of VIEWPORTS) {
      test(`choose backup, ${data.name}, ${theme}, ${viewport.name}`, async ({ page }) => {
        await page.setViewportSize({ width: viewport.width, height: viewport.height })
        const unhandled = await installFake(page, data.backups, theme)
        const failures: string[] = []
        const near = (label: string, ok: boolean, detail: string) => {
          if (!ok) {
            failures.push(`${label}: ${detail}`)
          }
        }

        // Empty project list -> Create -> installation type step.
        await page.goto('/projects')
        await page.getByTestId('instances-no-data-create').click({ timeout: 60_000 })
        const typeModal = page.getByTestId('onboarding-installation-type-modal')
        await expect(typeModal.locator('.checkbox-big').first()).toBeVisible({ timeout: 30_000 })

        // Other column user: no card of the installation type step is clipped.
        const typeCards = await typeModal.locator('.checkbox-big').evaluateAll(cards => cards.map(card => ({ scroll: card.scrollHeight, client: card.clientHeight })))
        for (const [index, card] of typeCards.entries()) {
          near(`installation type card ${index} clipped`, card.scroll - card.client <= TOLERANCE, `scrollHeight ${card.scroll} > clientHeight ${card.client}`)
        }

        // "From a Backup" -> Continue -> Choose Backup.
        await page.getByTestId('onboarding-installation-type-backup').click()
        await typeModal.locator('.onboarding-step-footer__buttons .v-btn').last().click()
        const modal = page.getByTestId('onboarding-choose-backup-modal')
        const cards = modal.getByTestId('backup-item')
        await expect(cards).toHaveCount(data.backups.length, { timeout: 30_000 })
        await expect(cards.first()).toBeVisible()
        const list = modal.locator('.choose-backup__list')
        await page.waitForTimeout(500)

        // No card is clipped.
        const heights = await cards.evaluateAll(items => items.map(card => ({ scroll: card.scrollHeight, client: card.clientHeight })))
        for (const [index, card] of heights.entries()) {
          near(`card ${index} clipped`, card.scroll - card.client <= TOLERANCE, `scrollHeight ${card.scroll} > clientHeight ${card.client}`)
        }

        // The list: eight backups scroll and stay within 360 px (+ 8 px).
        const listSize = await list.evaluate(el => ({ scroll: el.scrollHeight, client: el.clientHeight, height: el.getBoundingClientRect().height }))
        if (data.backups.length === 8) {
          near('list scrolls', listSize.scroll > listSize.client, `scrollHeight ${listSize.scroll} <= clientHeight ${listSize.client}`)
          near('list height', listSize.height <= LIST_MAX_HEIGHT + TOLERANCE, `${listSize.height.toFixed(1)} > ${LIST_MAX_HEIGHT}`)
        }

        // Ring room: at the top, at the bottom and at the sides (the scrollbar is not counted).
        const room = await list.evaluate(el => {
          const first = el.querySelector('[data-testid="backup-item"]')
          const items = el.querySelectorAll('[data-testid="backup-item"]')
          const last = Array.from(items).at(-1)
          const rect = (node: Element) => {
            const r = node.getBoundingClientRect()
            return { top: r.top, bottom: r.bottom, left: r.left, right: r.right }
          }
          el.scrollTop = 0
          const topList = el.getBoundingClientRect().top
          const top = first ? rect(first).top - topList : 0
          el.scrollTop = el.scrollHeight
          const bottomList = el.getBoundingClientRect().bottom
          const bottom = last ? bottomList - rect(last).bottom : 0
          const box = el.getBoundingClientRect()
          const inner = { left: box.left + el.clientLeft, right: box.left + el.clientLeft + el.clientWidth }
          const sides = Array.from(items).map(item => {
            const r = rect(item)
            return { left: r.left - inner.left, right: inner.right - r.right }
          })
          el.scrollTop = 0
          return { top, bottom, sides }
        })
        near('room above the first card', room.top >= RING_ROOM - TOLERANCE, `${room.top.toFixed(1)} < ${RING_ROOM}`)
        near('room below the last card', room.bottom >= RING_ROOM - TOLERANCE, `${room.bottom.toFixed(1)} < ${RING_ROOM}`)
        for (const [index, side] of room.sides.entries()) {
          near(`card ${index} left room`, side.left >= RING_ROOM - TOLERANCE, `${side.left.toFixed(1)} < ${RING_ROOM}`)
          near(`card ${index} right room`, side.right >= RING_ROOM - TOLERANCE, `${side.right.toFixed(1)} < ${RING_ROOM}`)
        }

        // The card's left edge equals the title's.
        const titleLeft = await modal.locator('#onboarding-choose-backup-title').evaluate(el => el.getBoundingClientRect().left)
        const cardLeft = await cards.first().evaluate(el => el.getBoundingClientRect().left)
        near('card left vs title left', Math.abs(cardLeft - titleLeft) <= TOLERANCE, `card ${cardLeft.toFixed(1)}, title ${titleLeft.toFixed(1)}`)

        // Pick the last usable card (in the 8 set the other-server one): 2 px border and the check mark.
        await list.evaluate((el, last) => {
          el.querySelectorAll('[data-testid="backup-item"]')[last]?.scrollIntoView({ block: 'end' })
          el.scrollTop = el.scrollHeight
        }, data.lastUsable)
        const picked = cards.nth(data.lastUsable)
        await picked.click()
        await expect(picked).toHaveClass(/checkbox-big--checked/)
        await page.waitForTimeout(500)
        const pickedBorder = await picked.evaluate(el => getComputedStyle(el).borderTopWidth)
        near('picked card border', pickedBorder === '2px', pickedBorder)
        const check = picked.locator('.checkbox-big__check')
        await expect.poll(() => check.evaluate(el => getComputedStyle(el).opacity), { timeout: 10_000 }).toBe('1').catch(() => undefined)
        const checkOpacity = await check.evaluate(el => getComputedStyle(el).opacity)
        const checkMarkBox = await check.boundingBox()
        near('check mark visible', checkOpacity === '1' && checkMarkBox !== null && checkMarkBox.width > 0 && checkMarkBox.height > 0, `opacity ${checkOpacity}, box ${JSON.stringify(checkMarkBox)}`)

        // The other-server note shows for the other-server backup; the footer stays on the screen.
        if (data.otherServer) {
          await expect(modal.getByTestId('backup-other-server-note')).toBeVisible()
        }
        const footer = await modal.locator('.onboarding-step-footer__buttons .v-btn').evaluateAll(buttons => buttons.map(button => {
          const r = button.getBoundingClientRect()
          return { top: r.top, bottom: r.bottom, left: r.left, right: r.right }
        }))
        expect(footer, 'footer buttons (Cancel, Continue)').toHaveLength(2)
        const bottomEdge = Math.max(...footer.map(button => button.bottom))
        const info = `footer bottom ${bottomEdge.toFixed(1)}, viewport height ${viewport.height}`
        console.log(`[choose-backup] ${data.name}, ${theme}, ${viewport.name}: ${info}${data.otherServer ? ' (other-server note shown)' : ''}`)
        test.info().annotations.push({ type: 'footer', description: info })
        for (const [index, button] of footer.entries()) {
          const name = index === 0 ? 'Cancel' : 'Continue'
          near(`${name} on screen`, button.top >= -TOLERANCE && button.left >= -TOLERANCE && button.bottom <= viewport.height + TOLERANCE && button.right <= viewport.width + TOLERANCE, `${JSON.stringify(button)} in ${viewport.width}x${viewport.height}`)
        }

        // The sticky footer has the card's background and no gap shows under it (its bottom is the card's bottom or the bottom of the scrolling dialog).
        const stick = await modal.locator('.choose-backup__footer').evaluate(el => {
          const card = el.closest('.v-card') ?? el.parentElement
          const own = getComputedStyle(el).backgroundColor
          const cardColor = card ? getComputedStyle(card).backgroundColor : ''
          let scroller: Element | null = el.parentElement
          while (scroller && !(scroller.scrollHeight > scroller.clientHeight && /auto|scroll/.test(getComputedStyle(scroller).overflowY))) {
            scroller = scroller.parentElement
          }
          const cardBottom = card ? card.getBoundingClientRect().bottom : 0
          return { own, cardColor, bottom: el.getBoundingClientRect().bottom, cardBottom: scroller ? Math.min(cardBottom, scroller.getBoundingClientRect().bottom) : cardBottom }
        })
        near('footer background', stick.own === stick.cardColor && stick.own !== 'rgba(0, 0, 0, 0)', `footer ${stick.own}, card ${stick.cardColor}`)
        near('gap under footer', Math.abs(stick.bottom - Math.min(stick.cardBottom, viewport.height)) <= TOLERANCE, `footer bottom ${stick.bottom.toFixed(1)}, card or dialog bottom ${stick.cardBottom.toFixed(1)}, viewport ${viewport.height}`)

        await page.screenshot({ path: `${SHOTS_DIR}/${data.name.replace(/ /g, '-')}-${theme}-${viewport.name}.png` })
        expect(unhandled, 'unhandled /api requests').toEqual([])
        expect(failures, failures.join('\n')).toEqual([])
      })
    }
  }
}
