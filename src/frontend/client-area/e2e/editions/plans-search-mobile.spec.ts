import { EDITIONS } from '../support/editions'
import { expect, test } from '../support/fixtures'
import { openAs } from './edition-page'

// My Plans on a phone: the status select and the search shared one row, and the search hint ("Enter search term") was cut. The search
// takes its own full-width row under the select; from 600 px on both stay in one row.
// Run: `E2E_PORT=4195 npx playwright test e2e/editions/plans-search-mobile.spec.ts`.

test.use({ timezoneId: 'UTC', locale: 'en-US', colorScheme: 'light' })

for (const width of [320, 375, 390, 599, 768, 1440]) {
  test(`the My Plans search hint is not cut at ${width} px`, async ({ page, editions }) => {
    await page.setViewportSize({ width, height: 800 })
    await openAs(page, editions, EDITIONS.pro, '/services')
    const input = page.getByTestId('services-view').getByPlaceholder('Enter search term')
    await expect(input).toBeVisible()

    const fit = await input.evaluate((element: HTMLInputElement) => {
      const style = getComputedStyle(element)
      const context = document.createElement('canvas').getContext('2d')!
      context.font = `${style.fontWeight} ${style.fontSize} ${style.fontFamily}`
      const room = element.clientWidth - Number.parseFloat(style.paddingLeft) - Number.parseFloat(style.paddingRight)
      return { hint: context.measureText(element.placeholder).width, room }
    })
    expect(fit.room, `hint ${fit.hint}px in ${fit.room}px`).toBeGreaterThanOrEqual(fit.hint)

    const select = await page.getByTestId('services-status-filter').boundingBox()
    const search = await page.locator('.services-search').boundingBox()
    expect(select && search).toBeTruthy()
    if (width < 600) {
      expect(search!.y).toBeGreaterThanOrEqual(select!.y + select!.height)
      expect(search!.x + search!.width).toBeLessThanOrEqual(width)
    } else {
      expect(Math.abs(search!.y + search!.height / 2 - (select!.y + select!.height / 2))).toBeLessThan(4)
    }
  })
}
