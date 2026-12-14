import type { EditionKey } from '../support/editions'
import type { UserMenuItem } from './edition-page'
import { EDITIONS, MAIN_EDITIONS, withSupportLink } from '../support/editions'
import { expect, test } from '../support/fixtures'
import { expectHintsCentred } from '../support/hint-alignment'
import { missingTranslationKeys, navbarTabs, openAs, userMenuItems } from './edition-page'

// The signed-in shell of every edition: the same navbar and user menu (the Community panel's), with only the items the server's
// capabilities turn on. Run: `E2E_PORT=4187 npx playwright test e2e/editions`.

test.use({ viewport: { width: 1440, height: 900 }, timezoneId: 'UTC', locale: 'en-US', colorScheme: 'light' })

interface ShellExpectation {
  tabs: string[]
  upgrade: boolean
  /** The locked Admin Area gear: Community only (Upgrade on, no Admin Area). */
  adminLocked: boolean
  menu: UserMenuItem[]
}

/**
 * Per panel: Connect AI wherever the user's MCP is on (always for the Community owner), no API tab (the keys are My Account's),
 * Settings for the Community owner only (not on the demo), My Plans for a paid client, My Server where the panel is one
 * server and shows its Usage (Community and the demo: a paid client's plan usage is on My Plans, and these services have no DNS or
 * e-mail page, so a Pro or Business client gets no My Server), and the help item: without a support link Discord for the Community
 * owner and none for a paid panel's client.
 */
const EXPECTED: Record<EditionKey, ShellExpectation> = {
  'community': { tabs: ['my-instances', 'connect-ai'], upgrade: true, adminLocked: true, menu: ['dark-mode', 'account', 'my-server', 'tasks', 'settings', 'community', 'logout'] },
  'pro': { tabs: ['my-instances', 'connect-ai'], upgrade: false, adminLocked: false, menu: ['dark-mode', 'account', 'tasks', 'plans', 'logout'] },
  'business': { tabs: ['my-instances', 'connect-ai'], upgrade: false, adminLocked: false, menu: ['dark-mode', 'account', 'tasks', 'plans', 'logout'] },
  'multi': { tabs: ['my-instances', 'connect-ai'], upgrade: false, adminLocked: false, menu: ['dark-mode', 'account', 'tasks', 'plans', 'logout'] },
  'demo': { tabs: ['my-instances', 'connect-ai'], upgrade: false, adminLocked: false, menu: ['dark-mode', 'account', 'my-server', 'tasks', 'settings', 'community', 'logout'] },
  'pro-no-mcp': { tabs: ['my-instances'], upgrade: false, adminLocked: false, menu: ['dark-mode', 'account', 'tasks', 'plans', 'logout'] },
}

for (const edition of Object.values(EDITIONS)) {
  const expected = EXPECTED[edition.key]

  test.describe(`shell: ${edition.title}`, () => {
    test('navbar tabs, Hub pill and the Admin Area', async ({ page, editions }) => {
      await openAs(page, editions, edition, '/projects')
      await expect(page.getByTestId('instances-title')).toBeVisible()
      expect(await navbarTabs(page)).toEqual(expected.tabs)
      await expect(page.getByTestId('shell-hub-status')).toHaveCount(expected.upgrade ? 1 : 0)
      await expect(page.getByTestId('shell-add-new')).toBeVisible()
      await expect(page.getByTestId('shell-bell')).toBeVisible()
      // A client is never the panel's administrator here: no gear. Community gets the locked gear (the Pro teaser), the demo none.
      await expect(page.getByTestId('shell-admin-activator')).toHaveCount(expected.adminLocked ? 1 : 0)
    })

    test('user menu items', async ({ page, editions }) => {
      await openAs(page, editions, edition, '/projects')
      expect(await userMenuItems(page)).toEqual(expected.menu)
    })

    if (expected.adminLocked) {
      test('locked Admin Area gear opens the Pro teaser, then asks for the order link', async ({ page, editions }) => {
        await openAs(page, editions, edition, '/projects')
        const gear = page.getByTestId('shell-admin-activator')
        await gear.hover()
        await expect(gear.getByText('Go to Admin Area')).toBeVisible()
        await expect(gear.getByTestId('pro-badge')).toHaveCount(0)
        await expect(page.getByTestId('shell-admin-menu')).toHaveCount(0)
        await gear.click()
        const teaser = page.getByTestId('pro-feature-modal')
        await expect(teaser).toBeVisible()
        await expect(teaser.getByTestId('pro-feature-preview')).toBeVisible()
        const items = teaser.getByTestId('pro-feature-highlights').locator('li')
        await expect(items).toHaveCount(8)
        await expect(teaser.getByTestId('pro-feature-highlights').locator('.pro-badge--pro')).toHaveCount(5)
        await expect(teaser.getByTestId('pro-feature-highlights').locator('.pro-badge--business')).toHaveCount(3)
        // The dialog card is 640px wide; the grid has two columns (the first two items share a top and differ in left).
        expect((await teaser.boundingBox())?.width).toBeCloseTo(640, 0)
        const [first, second] = [await items.nth(0).boundingBox(), await items.nth(1).boundingBox()]
        expect(first!.y).toBeCloseTo(second!.y, 0)
        expect(second!.x).toBeGreaterThan(first!.x + 100)
        const order = page.waitForRequest('**/community/upgrade/start')
        await page.getByTestId('pro-feature-upgrade').click()
        await order
      })
      test('the Admin Area teaser has one column and fits a phone screen', async ({ page, editions }) => {
        await page.setViewportSize({ width: 390, height: 844 })
        await openAs(page, editions, edition, '/projects')
        await page.getByTestId('shell-admin-activator').click()
        const teaser = page.getByTestId('pro-feature-modal')
        await expect(teaser).toBeVisible()
        const items = teaser.getByTestId('pro-feature-highlights').locator('li')
        await expect(items).toHaveCount(8)
        const [first, second] = [await items.nth(0).boundingBox(), await items.nth(1).boundingBox()]
        expect(first!.x).toBeCloseTo(second!.x, 0)
        expect(second!.y).toBeGreaterThan(first!.y)
        // The whole card sits inside the dialog box, which scrolls: a card wider than the box loses its right edge.
        const card = (await teaser.boundingBox())!
        const box = (await page.locator('.v-dialog > .v-overlay__content').filter({ has: teaser }).boundingBox())!
        expect(card.x).toBeGreaterThanOrEqual(box.x)
        expect(card.x + card.width).toBeLessThanOrEqual(box.x + box.width + 0.5)
      })
      test('Hub pill menu: the (i) icons are centred on their lines (Hub not connected)', async ({ page, editions }) => {
        await openAs(page, editions, edition, '/projects')
        await page.getByTestId('shell-hub-status').click()
        const menu = page.getByTestId('shell-hub-menu')
        await expect(menu).toBeVisible()
        await expect(menu.locator('.feature-checks__hint')).toHaveCount(4)
        // The menu scales in: measure after the opening transition, not during it.
        await menu.evaluate(el => Promise.all(el.getAnimations({ subtree: true }).map(animation => animation.finished)))
        // All four lines must fit on one line in the 440px menu.
        await expectHintsCentred(menu)
        // The intro sentence above them fits on one line too (14px text, line height 1.5 = 21px): at 400px it wrapped.
        const intro = (await menu.locator('.hub-card__text').first().boundingBox())!
        expect(intro.height).toBeLessThan(2 * 21)
      })
      test('Hub pill opens the license popover, Upgrade opens the teaser', async ({ page, editions }) => {
        await openAs(page, editions, edition, '/projects')
        await page.getByTestId('shell-hub-status').click()
        await expect(page.getByTestId('shell-hub-menu')).toBeVisible()
        await expect(page.getByTestId('shell-license')).toBeVisible()
        await page.getByTestId('shell-license-upgrade').click()
        await expect(page.getByTestId('pro-feature-modal')).toBeVisible()
      })
    } else {
      test('no Pro teaser and no Pro badge in the navbar', async ({ page, editions }) => {
        await openAs(page, editions, edition, '/projects')
        await expect(page.getByTestId('pro-feature-modal')).toHaveCount(0)
        await expect(page.getByTestId('pro-badge')).toHaveCount(0)
      })
    }

    test('no translation key is shown raw', async ({ page, editions }) => {
      await openAs(page, editions, edition, '/projects')
      await expect(page.getByTestId('instances-title')).toBeVisible()
      await userMenuItems(page)
      if (expected.upgrade) {
        await expect(page.getByTestId('shell-hub-status')).toHaveAttribute('aria-label', /PanelAlpha Hub/)
      }
      await expect(page.getByTestId('shell-tab-api-access')).toHaveCount(0)
      expect(await missingTranslationKeys(page)).toEqual([])
    })
  })
}

/** With a support link set, the help item is Support (the link) on every panel, in place of Discord or of no item. */
for (const edition of MAIN_EDITIONS) {
  test.describe(`shell: ${edition.title}, support link set`, () => {
    test('user menu items', async ({ page, editions }) => {
      await openAs(page, editions, withSupportLink(edition), '/projects')
      const menu = EXPECTED[edition.key].menu.filter(item => item !== 'community' && item !== 'logout')
      expect(await userMenuItems(page)).toEqual([...menu, 'support', 'logout'])
    })
  })
}
