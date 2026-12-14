import type { Page } from '@playwright/test'
import { ALL_EDITIONS, editionCapabilities, editionServices } from '../support/editions'
import { expect, test } from '../support/fixtures'
import { openAs } from './edition-page'

// Create project in every edition: the same onboarding dialogs, with the PanelAlpha GO! card where the panel pairs with the Hub, the
// service choice for a user with several services, and the plan's standard form, whose "Create From Template" tab has templates only
// where the edition offers them (Business, Multi: the server lists none on Pro).

test.use({ viewport: { width: 1440, height: 900 }, timezoneId: 'UTC', locale: 'en-US', colorScheme: 'light' })

async function pressContinue (page: Page, name = /Continue/): Promise<void> {
  await page.locator('.v-overlay--active').getByRole('button', { name }).last().click()
}

for (const edition of ALL_EDITIONS) {
  const capabilities = editionCapabilities(edition)
  const services = editionServices(edition)

  test.describe(`onboarding: ${edition.title}`, () => {
    test('create project: the source, the service and the plan\'s form', async ({ page, editions }) => {
      await openAs(page, editions, edition, '/projects')
      await page.getByTestId('shell-add-new').click()

      const source = page.getByTestId('onboarding-installation-type-modal')
      await expect(source).toBeVisible()
      // The GO! card: locked behind the Hub where the Client Area pairs with it (`hub_pairing`), absent elsewhere (no GO! catalog).
      await expect(source.getByTestId('onboarding-installation-type-go-locked')).toHaveCount(capabilities.hub_pairing ? 1 : 0)
      if (!capabilities.hub_pairing) {
        await expect(source.getByTestId('onboarding-installation-type-go')).toHaveCount(0)
      }
      await pressContinue(page)

      await expect(page.getByTestId('onboarding-creation-type-modal')).toBeVisible()
      await pressContinue(page)

      const chooseService = page.getByTestId('onboarding-choose-service-modal')
      if (services.length > 1) {
        // Several services (Multi): the user picks the one the project goes to, from their own.
        await expect(chooseService).toBeVisible()
        await chooseService.locator('.v-select').first().click()
        const options = page.locator('.v-overlay--active .v-list-item')
        await expect(options).toHaveCount(services.length)
        for (const [index, service] of services.entries()) {
          await expect(options.nth(index)).toContainText(service.name)
        }
        await options.first().click()
        await pressContinue(page, /Choose Theme|Continue/)
      } else {
        await expect(chooseService).toHaveCount(0)
      }

      if (!edition.paid) {
        // The Community panel's simple onboarding: the domain step comes next.
        await expect(page.getByTestId('onboarding-domain-modal')).toBeVisible()
        return
      }

      // A paid plan's standard onboarding: the theme, then the form.
      await expect(page.getByTestId('onboarding-choose-template-modal')).toBeVisible()
      await page.locator('.template-card .v-btn').first().evaluate((element: HTMLElement) => element.click())
      const form = page.getByTestId('onboarding-standard-form-modal')
      await expect(form).toBeVisible()
      const templateTab = form.getByRole('tab', { name: /Create From Template/ })
      await expect(form.getByRole('tab', { name: /New Clean Installation/ })).toBeEnabled()
      if (edition.templates) {
        await expect(templateTab).toBeEnabled()
        await templateTab.click()
        await expect(form.getByText('Agency starter')).toBeVisible()
      } else {
        await expect(templateTab).toBeDisabled()
      }
    })
  })
}
