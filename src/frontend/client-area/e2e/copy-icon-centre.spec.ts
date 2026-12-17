import type { ThemeName } from './support/brand-gallery'
import type { Page } from '@playwright/test'
import { expect, test } from '@playwright/test'
import { type Dialog, DIALOGS, installFake, openDialog } from './support/copy-dialogs'

// The copy icons of the Access Details popup (username, password) and of the FTP Info dialog (host, port, username) measured in a real browser,
// against a fake API: jsdom has no layout, so it cannot see where the icon is drawn inside its button. For every copy button it asserts that the
// button is 48 x 48 px and that the centre of the drawn icon (the union of the SVG path boxes) is at the centre of the button, within a quarter of a pixel. The tolerance is below the half pixel of the viewBox fix in `copy.vue`, so reverting it fails the spec. The button radius must stay 5 px.
// Cases: dialog (Access Details, FTP Info) x theme (light, dark) x screen (1440 px, 375 px). A case also fails when it finds fewer buttons than
// expected, so an empty dialog cannot pass. Screenshots go to the Playwright output folder (`test-results/copy-icon-centre/`), which is not committed.
// There is no backend here, so this spec stands in for a built panel. It does not use `support/fixtures.ts`, whose automatic `backend` fake would answer instead.
// The Access Details data is the General page state of project 41 with `app_credentials`; the FTP data comes from `parity/states/ftp.ts` (`ftpProjectHandlers`).
// The fake API and the dialog openers live in `support/copy-dialogs.ts`.
// Run: `E2E_PORT=<port> npx playwright test e2e/copy-icon-centre.spec.ts`.

test.setTimeout(120_000)
test.use({ timezoneId: 'UTC', locale: 'en-US' })

const SHOTS_DIR = 'test-results/copy-icon-centre'
// Below 0.5: the 20 px drawing was 0.5 px off centre before the viewBox fix, and that must be red.
const TOLERANCE = 0.25
const BUTTON_RADIUS = '5px'
const BUTTON_SIZE = 48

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

        await openDialog(page, dialog)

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
