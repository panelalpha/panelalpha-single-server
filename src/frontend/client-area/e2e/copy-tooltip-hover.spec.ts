import type { ThemeName } from './support/brand-gallery'
import type { Page } from '@playwright/test'
import { expect, test } from '@playwright/test'
import { type Dialog, DIALOGS, installFake, openDialog } from './support/copy-dialogs'

// The "Copy" tooltip of `CopyTextCustomButton` measured in a real browser, against a fake API (base#421 note 618077: the tooltip opened and closed in a loop
// while the cursor stayed on the copy button). jsdom has no layout, no real pointer and no real keyboard focus ring, so it cannot see where the tooltip is
// drawn, whether it takes the hover from the button, or what `pointer-events` the teleported content has. For the buttons of the Access Details popup
// (username, password) and of the FTP Info dialog (host, port, username) it asserts:
// - Hover: the cursor is held 3 s at five points of the first button (centre, 2 px inside each edge). The tooltip must open once and never close.
//   At the centre of every button the tooltip box does not touch the button box, its top is at least 17 px below the button bottom (the arrow is outside),
//   and the tooltip has `pointer-events: none`.
// - Keyboard: a focus-visible button shows "Copy", Enter shows "Copied", Tab away closes the tooltip.
// Cases: dialog (Access Details, FTP Info) x theme (light, dark) x screen (1440 px, 375 px). A case also fails when it finds fewer buttons than
// expected, so an empty dialog cannot pass. Screenshots go to the Playwright output folder (`test-results/copy-tooltip-hover/`), which is not committed.
// The fake API and the dialog openers are shared with `copy-icon-centre.spec.ts` (`support/copy-dialogs.ts`).
// Run: `E2E_PORT=<port> npx playwright test e2e/copy-tooltip-hover.spec.ts`.

test.setTimeout(180_000)
test.use({ timezoneId: 'UTC', locale: 'en-US' })

const SHOTS_DIR = 'test-results/copy-tooltip-hover'
const TOOLTIP = '.v-overlay--active .copy-text-menu'
const HOLD_MS = 3000
const SAMPLE_MS = 40
// The arrow tip is about 17 px above the tooltip top (`_dropdowns.scss`, `.menu-tooltip::after`).
const MIN_GAP = 17

/** Counts, every 40 ms, how often the tooltip appears and disappears. Installed before the page loads. */
const SAMPLER = `
  window.__copyTooltip = { opens: 0, closes: 0, prev: false };
  setInterval(() => {
    const state = window.__copyTooltip;
    const open = !!document.querySelector('${TOOLTIP}');
    if (open && !state.prev) state.opens++;
    if (!open && state.prev) state.closes++;
    state.prev = open;
  }, ${SAMPLE_MS});
`

interface Counts { opens: number, closes: number }
interface Boxes { button: { top: number, bottom: number, left: number, right: number }, tooltip: { top: number, left: number, right: number, bottom: number, pointerEvents: string, text: string } | null }

async function resetCounts (page: Page): Promise<void> {
  await page.evaluate(() => {
    (window as unknown as { __copyTooltip: Counts & { prev: boolean } }).__copyTooltip = { opens: 0, closes: 0, prev: !!document.querySelector('.v-overlay--active .copy-text-menu') }
  })
}

async function readCounts (page: Page): Promise<Counts> {
  return page.evaluate(() => {
    const { opens, closes } = (window as unknown as { __copyTooltip: Counts }).__copyTooltip
    return { opens, closes }
  })
}

async function readBoxes (page: Page, selector: string, index: number): Promise<Boxes> {
  return page.evaluate(({ sel, i, tip }) => {
    const b = document.querySelectorAll<HTMLElement>(sel)[i].getBoundingClientRect()
    const el = document.querySelector<HTMLElement>(tip)
    const t = el?.getBoundingClientRect()
    return {
      button: { top: b.top, bottom: b.bottom, left: b.left, right: b.right },
      tooltip: el && t ? { top: t.top, bottom: t.bottom, left: t.left, right: t.right, pointerEvents: getComputedStyle(el).pointerEvents, text: (el.textContent ?? '').trim() } : null,
    }
  }, { sel: selector, i: index, tip: TOOLTIP })
}

const DIALOG_NAMES: Dialog[] = ['access', 'ftp']
const THEMES: ThemeName[] = ['light', 'dark']
const SCREENS = [1440, 375]

for (const dialog of DIALOG_NAMES) {
  for (const theme of THEMES) {
    for (const screen of SCREENS) {
      const spec = DIALOGS[dialog]
      test(`copy tooltip, ${spec.label}, ${theme}, ${screen}`, async ({ page }) => {
        await page.emulateMedia({ colorScheme: theme })
        await page.setViewportSize({ width: screen, height: 900 })
        await page.addInitScript(SAMPLER)
        const unhandled = await installFake(page, dialog, theme)
        await openDialog(page, dialog)

        const buttons = page.locator(spec.selector)
        const found = await buttons.count()
        expect(found, `copy buttons found in ${spec.label}`).toBeGreaterThanOrEqual(spec.expected)
        const failures: string[] = []

        // Hover: five points of the first button, 3 s each.
        await buttons.first().scrollIntoViewIfNeeded()
        const box = (await buttons.first().boundingBox())!
        const points: Array<[string, number, number]> = [
          ['centre', box.x + box.width / 2, box.y + box.height / 2],
          ['top', box.x + box.width / 2, box.y + 2],
          ['bottom', box.x + box.width / 2, box.y + box.height - 2],
          ['left', box.x + 2, box.y + box.height / 2],
          ['right', box.x + box.width - 2, box.y + box.height / 2],
        ]
        for (const [label, x, y] of points) {
          await page.mouse.move(2, 2)
          await page.waitForTimeout(500)
          await resetCounts(page)
          await page.mouse.move(x, y, { steps: 4 })
          await page.waitForTimeout(HOLD_MS)
          const counts = await readCounts(page)
          if (counts.opens !== 1 || counts.closes !== 0) {
            failures.push(`hover ${label}: ${counts.opens} opens, ${counts.closes} closes (expected 1 and 0)`)
          }
        }

        // Position of the tooltip at the centre of every button.
        for (let i = 0; i < found; i++) {
          await buttons.nth(i).scrollIntoViewIfNeeded()
          await page.mouse.move(2, 2)
          await page.waitForTimeout(500)
          await buttons.nth(i).hover()
          await page.waitForTimeout(700)
          const { button, tooltip } = await readBoxes(page, spec.selector, i)
          if (!tooltip) {
            failures.push(`button ${i}: no tooltip at the centre`)
            continue
          }
          const intersects = tooltip.left < button.right && tooltip.right > button.left && tooltip.top < button.bottom && tooltip.bottom > button.top
          if (intersects) {
            failures.push(`button ${i}: tooltip box ${tooltip.top.toFixed(1)}..${tooltip.bottom.toFixed(1)} overlaps button ${button.top.toFixed(1)}..${button.bottom.toFixed(1)}`)
          }
          const gap = tooltip.top - button.bottom
          if (gap < MIN_GAP) {
            failures.push(`button ${i}: gap ${gap.toFixed(1)} px (expected >= ${MIN_GAP})`)
          }
          if (tooltip.pointerEvents !== 'none') {
            failures.push(`button ${i}: tooltip pointer-events ${tooltip.pointerEvents} (expected none)`)
          }
        }
        await page.screenshot({ path: `${SHOTS_DIR}/hover-${dialog}-${theme}-${screen}.png` })
        // Asserted here, before the keyboard part, so a hover failure is never hidden by a later step.
        expect(failures).toEqual([])

        // Keyboard: focus-visible opens "Copy", Enter shows "Copied", Tab closes.
        await page.mouse.move(2, 2)
        await page.waitForTimeout(500)
        await buttons.first().scrollIntoViewIfNeeded()
        // A key press first: the browser then treats the next focus as keyboard focus (`:focus-visible`), as for a user who tabs in.
        // Focusing first would count as mouse focus after the hover steps above, and the component (rightly) ignores that.
        await page.keyboard.press('Shift')
        await buttons.first().evaluate(el => (el as HTMLElement).focus())
        await expect(page.locator(TOOLTIP)).toHaveText('Copy')
        await page.keyboard.press('Enter')
        await expect(page.locator(TOOLTIP)).toHaveText('Copied')
        await page.screenshot({ path: `${SHOTS_DIR}/focus-${dialog}-${theme}-${screen}.png` })
        await page.keyboard.press('Tab')
        await expect(page.locator(TOOLTIP)).toHaveCount(0)

        expect(unhandled, 'unhandled /api requests').toEqual([])
      })
    }
  }
}
