import { expect, test } from './support/fixtures'

// A tab strip wider than a phone: at 375 px the Tasks strip scrolls. It shows the arrows, and the side with more
// tabs fades out instead of a label cut mid-word at a hard edge. The selected tab is in view.
// Run: `E2E_PORT=4192 npx playwright test e2e/tasks-mobile-tabs.spec.ts`.

test.use({ viewport: { width: 375, height: 812 }, timezoneId: 'UTC', locale: 'en-US', colorScheme: 'light' })

test.beforeEach(async ({ page }) => {
  await page.route('**/www.gravatar.com/**', route => route.abort())
})

test('the overflowing tab strip shows its arrows and fades its scrolled edge', async ({ page }) => {
  await page.goto('/tasks')
  await expect(page.getByTestId('tasks-row').first()).toBeVisible()

  const strip = page.locator('.v-tabs.v-slide-group--is-overflowing').first()
  await expect(strip).toBeVisible()
  await expect(strip.locator('.v-slide-group__next')).toBeVisible()
  await expect(strip.locator('.v-slide-group__prev')).toBeVisible()

  const mask = await strip.locator('.v-slide-group__container').evaluate(el => getComputedStyle(el).maskImage)
  expect(mask).toContain('linear-gradient')

  const selected = strip.locator('.v-tab--selected')
  const box = await selected.boundingBox()
  const container = await strip.locator('.v-slide-group__container').boundingBox()
  expect(box && container && box.x >= container.x - 1 && box.x + box.width <= container.x + container.width + 1).toBe(true)
})

// The fixed Add Project button must not cover page controls at 375 px. The page keeps a bottom inset for it, and it slides
// away while the page scrolls down and comes back on the way up.
test('the floating Add Project button leaves room under the page and hides while scrolling down', async ({ page }) => {
  await page.goto('/tasks')
  await expect(page.getByTestId('tasks-row').first()).toBeVisible()
  const fab = page.getByTestId('shell-fab')
  await expect(fab).toBeVisible()
  await expect(page.getByTestId('shell-bottom-inset')).toHaveClass(/shell-fab-inset/)

  await page.evaluate(() => {
    document.body.style.minHeight = '3000px'
    window.scrollTo(0, 400)
  })
  await expect(page.getByTestId('shell-fab-wrap')).toHaveClass(/floating-button--hidden/)

  await page.evaluate(() => window.scrollTo(0, 100))
  await expect(page.getByTestId('shell-fab-wrap')).not.toHaveClass(/floating-button--hidden/)
})
