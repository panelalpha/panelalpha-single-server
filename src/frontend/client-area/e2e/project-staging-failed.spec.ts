import type { Page } from '@playwright/test'
import { expect, test } from './support/fixtures'

// Behaviour of a failed staging copy in the sub-instance bar of the live project against its fake: Try again re-creates the copy,
// Cancel deletes it after the delete confirmation.
// Run: `E2E_PORT=4187 npx playwright test e2e/project-staging-failed.spec.ts`.

test.use({ viewport: { width: 1440, height: 900 }, timezoneId: 'UTC', locale: 'en-US', colorScheme: 'light' })

/** Opens the live project and the hover card of its failed copy. */
async function openFailedCopy (page: Page): Promise<void> {
  await page.goto('/projects/1/general')
  const failed = page.locator('.subinstance-bar__item.subinstance-bar__error')
  // The first load of the project frame can take longer than the default 5 s while the whole suite runs in parallel.
  await expect(failed).toBeVisible({ timeout: 15_000 })
  await failed.hover()
  await expect(page.getByTestId('subinstance-retry')).toBeVisible()
}

/** Ticks the three acknowledgements of the delete dialog and confirms it. */
async function confirmDelete (page: Page): Promise<void> {
  const dialog = page.getByTestId('instances-modal')
  for (const box of await dialog.locator('.v-card-text input[type="checkbox"]').all()) {
    await box.check()
  }
  await dialog.locator('.v-card-actions .v-btn').first().click()
}

test.describe('failed staging copy', () => {
  test('Try again puts the create form to retry-staging and the bar shows the new copy running', async ({ page, staging }) => {
    await openFailedCopy(page)
    await page.getByTestId('subinstance-retry').click()
    await expect(page.getByTestId('staging-modal')).toBeVisible()

    await page.getByTestId('staging-submit').click()

    await expect(page.getByTestId('staging-modal')).toBeHidden()
    await expect(page.locator('.subinstance-bar__item.subinstance-bar__error')).toHaveCount(0)
    await expect(page.locator('.subinstance-bar__item.subinstance-bar__in-progress')).toBeVisible()
    expect(staging.writes).toEqual([
      { key: 'PUT /projects/1/retry-staging/41', body: { domain: 'staging.studio.example.com' } },
    ])
  })

  test('Cancel asks first, then deletes the copy with its data and takes it off the bar', async ({ page, staging }) => {
    await openFailedCopy(page)
    await page.getByTestId('subinstance-cancel').click()
    await expect(page.getByTestId('instances-modal')).toBeVisible()
    expect(staging.writes).toEqual([])

    await confirmDelete(page)

    await expect(page.getByText('Staging Deleted')).toBeVisible()
    await expect(page.locator('.subinstance-bar__item')).toHaveCount(1)
    await expect(page).toHaveURL(/\/projects\/1\/general$/)
    expect(staging.writes).toEqual([
      { key: 'DELETE /projects/41', body: { remove_data: true, remove_database: true, confirm: true } },
    ])
  })

  test('a failed Cancel shows the error and keeps the copy', async ({ page, staging }) => {
    staging.deleteStatus = 500
    await openFailedCopy(page)
    await page.getByTestId('subinstance-cancel').click()

    await confirmDelete(page)

    await expect(page.getByText('The Engine did not answer.')).toBeVisible()
    await expect(page.getByTestId('instances-modal')).toBeVisible()
    await expect(page.locator('.subinstance-bar__item.subinstance-bar__error')).toBeVisible()
  })
})
