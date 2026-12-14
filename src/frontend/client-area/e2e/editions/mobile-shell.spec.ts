import { EDITIONS } from '../support/editions'
import { expect, test } from '../support/fixtures'
import { openAs } from './edition-page'

// The Community panel's shell at 375 px: the logo keeps clear of the Hub pill, and Settings has no floating Add Project
// button over its controls (Settings > API "Create token" would sit under it until the page was scrolled).
// Run: `E2E_PORT=4193 npx playwright test e2e/editions/mobile-shell.spec.ts`.

test.use({ viewport: { width: 375, height: 812 }, timezoneId: 'UTC', locale: 'en-US', colorScheme: 'light' })

const community = EDITIONS.community

test('the logo keeps clear of the Hub pill', async ({ page, editions }) => {
  await openAs(page, editions, community, '/projects')
  const logo = await page.getByTestId('shell-logo').boundingBox()
  const pill = await page.getByTestId('shell-hub-status').boundingBox()
  expect(logo).not.toBeNull()
  expect(pill).not.toBeNull()
  expect(pill!.x - (logo!.x + logo!.width)).toBeGreaterThanOrEqual(8)
})

test('Settings has no floating Add Project button, the Tasks page keeps it', async ({ page, editions }) => {
  await openAs(page, editions, community, '/settings')
  await expect(page.getByTestId('settings-card')).toBeVisible()
  await expect(page.getByTestId('shell-fab')).toHaveCount(0)

  await openAs(page, editions, community, '/tasks')
  await expect(page.getByTestId('tasks-row').first()).toBeVisible()
  await expect(page.getByTestId('shell-fab')).toBeVisible()
})
