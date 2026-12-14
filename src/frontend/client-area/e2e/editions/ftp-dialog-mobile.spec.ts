import { EDITIONS } from '../support/editions'
import { WORDPRESS_PROJECT } from '../support/fake-editions-api'
import { expect, test } from '../support/fixtures'
import { openAs } from './edition-page'

// The Add FTP Account dialog on a phone: the password field, its show/hide toggle and Generate Password share one row on a wide
// screen, and at 375 px the field was squeezed to 0 px while Generate Password ran out of the dialog.
// Run: `npx playwright test e2e/editions/ftp-dialog-mobile.spec.ts`.

test.use({ viewport: { width: 375, height: 812 }, timezoneId: 'UTC', locale: 'en-US', colorScheme: 'light' })

test('the password field of Add FTP Account keeps its width and Generate Password stays inside the dialog', async ({ page, editions }) => {
  await openAs(page, editions, EDITIONS.multi, `/projects/${WORDPRESS_PROJECT}/advanced/ftp`)
  await page.getByTestId('ftp-add').click()
  const modal = page.locator('.basic-modal')
  await expect(modal).toBeVisible()

  const password = await modal.locator('input[type=password]').boundingBox()
  const generate = await modal.getByRole('button', { name: 'Generate Password' }).boundingBox()
  const card = await modal.boundingBox()
  expect(password).not.toBeNull()
  expect(generate).not.toBeNull()
  expect(card).not.toBeNull()
  expect(password!.width).toBeGreaterThanOrEqual(60)
  expect(generate!.x + generate!.width).toBeLessThanOrEqual(card!.x + card!.width)

  await modal.locator('input[type=password]').fill('Secret-ftp-2026')
  await expect(modal.locator('input[type=password]')).toHaveValue('Secret-ftp-2026')
})
