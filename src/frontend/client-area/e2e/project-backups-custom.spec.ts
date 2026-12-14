import type { Page } from '@playwright/test'
import { expect, test } from './support/fixtures'

// Behaviour of the Backups page of a `custom` project against its fake.
// Run: `E2E_PORT=4187 npx playwright test e2e/project-backups-custom.spec.ts`.

test.use({ viewport: { width: 1440, height: 900 }, timezoneId: 'UTC', locale: 'en-US', colorScheme: 'light' })

/** Opens the page and waits for the Code and Data columns. */
async function openBackups (page: Page): Promise<void> {
  await page.goto('/projects/1/backups')
  await expect(page.getByTestId('backups-table').getByText('Code', { exact: true })).toBeVisible()
  await expect(page.getByTestId('backups-table').getByText('Data', { exact: true })).toBeVisible()
}

/** An action button of the first row (full backup): 0 Download, 1 Restore, 2 Delete. The icon buttons have a tooltip but no accessible name, so the row scopes them. */
function rowButton (page: Page, index: number) {
  return page.getByRole('row').filter({ hasText: '2026-10-24' }).getByRole('button').nth(index)
}

test.describe('custom backups', () => {
  test('the tooltip of the Data check names the parts', async ({ page }) => {
    await openBackups(page)
    await page.getByRole('img', { name: /uploads/ }).hover()
    await expect(page.getByRole('tooltip').filter({ hasText: 'uploads' })).toBeVisible()
  })

  test('restore offers code and data', async ({ page }) => {
    await openBackups(page)
    await rowButton(page, 1).click()
    await expect(page.getByRole('dialog')).toBeVisible()
    await expect(page.getByLabel('Restore code')).toBeVisible()
  })

  test('download lists the parts of the backup', async ({ page }) => {
    await openBackups(page)
    await rowButton(page, 0).click()
    await expect(page.getByRole('dialog')).toBeVisible()
    await page.getByRole('dialog').getByRole('combobox').first().click()
    await expect(page.getByRole('option').first()).toBeVisible()
  })
})
