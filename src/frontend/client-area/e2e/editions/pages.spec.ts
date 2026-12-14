import { ALL_EDITIONS, editionCapabilities, editionHome } from '../support/editions'
import { expect, test } from '../support/fixtures'
import { openAs } from './edition-page'

// The account-level pages in every edition: My Server, Tasks, Connect AI (and its One-click connect), the Community panel's Settings,
// the API page of a paid client, and the old My Hosting addresses, which lead to My Projects everywhere.

test.use({ viewport: { width: 1440, height: 900 }, timezoneId: 'UTC', locale: 'en-US', colorScheme: 'light' })

/** The old My Hosting pages: files, domains, FTP, SFTP, databases and cron are a project's Advanced sections now. */
const OLD_HOSTING_PATHS = ['/hosting/summary', '/hosting/file-manager', '/hosting/domains?service=1', '/hosting/ftp', '/hosting/sftp', '/hosting/databases', '/hosting/cron#top']

for (const edition of ALL_EDITIONS) {
  const capabilities = editionCapabilities(edition)
  const hostingPages: string[] = editionHome(edition).user.hosting.pages

  test.describe(`pages: ${edition.title}`, () => {
    test('My Server', async ({ page, editions }) => {
      await openAs(page, editions, edition, '/hosting/')
      // A paid client's plan usage is on My Plans (`service_limits`), so the server's Usage page is the Community panel's alone.
      if (hostingPages.includes('usage') && !capabilities.service_limits) {
        // One server: My Server is its Usage page with the server's graphs (`server_metrics`).
        await expect(page).toHaveURL(/\/my-server$/)
        await expect(page.getByTestId('graphs-card').first()).toBeVisible()
        expect(capabilities.server_metrics).toBe(true)
      } else {
        // No Usage (a paid client, or Multi, which has no one server) and no My Server item; the address goes on to the
        // all-projects Containers page.
        await expect(page).toHaveURL(/\/hosting\/containers$/)
        expect(capabilities.server_metrics).toBe(!edition.multiServer)
      }
    })

    test('Tasks', async ({ page, editions }) => {
      await openAs(page, editions, edition, '/tasks')
      await expect(page).toHaveURL(/\/tasks$/)
      await expect(page.getByTestId('tasks-row').first()).toBeVisible()
      await expect(page.getByTestId('tasks-row').first()).toContainText('Shop API')
    })

    test('Connect AI and One-click connect', async ({ page, editions }) => {
      await openAs(page, editions, edition, '/connect-ai')
      if (capabilities.connect_ai === false) {
        // MCP off for this client: no tab, and the address leads home.
        await expect(page).toHaveURL(/\/projects\/?$/)
        await expect(page.getByTestId('shell-tab-connect-ai')).toHaveCount(0)
        return
      }
      await expect(page).toHaveURL(/\/connect-ai$/)
      await expect(page.getByTestId('shell-tab-connect-ai')).toHaveAttribute('aria-selected', 'true')
      // One-click connect (OAuth) wherever Connect AI is on: the Community owner and every paid client whose MCP is on.
      expect(capabilities.connect_ai.oauth).toBe(true)
      await expect(page.getByTestId('connect-ai-oauth')).toBeVisible()
      await expect(page.getByTestId('ai-tile-claude')).toBeVisible()
      await expect(page.getByTestId('connect-ai-connect-link')).toBeVisible()
      await expect(page.getByTestId('connect-ai-quick')).toHaveCount(0)
    })

    test('Settings', async ({ page, editions }) => {
      await openAs(page, editions, edition, '/settings')
      if (capabilities.settings.length > 0) {
        await expect(page).toHaveURL(/\/settings$/)
        await expect(page.getByTestId('settings-card')).toBeVisible()
      } else {
        // A paid panel is set up in its Admin Area: the Client Area has no Settings page.
        await expect(page).toHaveURL(/\/projects\/?$/)
      }
    })

    test('API tab of My Account', async ({ page, editions }) => {
      // The old API page is My Account's API tab on every panel; no API item in the top menu.
      await openAs(page, editions, edition, '/developer')
      await expect(page).toHaveURL(/\/my-account\?tab=api$/)
      await expect(page.getByTestId('shell-tab-api-access')).toHaveCount(0)
      if (capabilities.account_api) {
        await expect(page.getByTestId('account-tab-api')).toHaveAttribute('aria-selected', 'true')
        await expect(page.getByTestId(capabilities.account_api === 'owner' ? 'api-settings' : 'api-access')).toBeVisible()
        await expect(page.getByTestId('account-api-docs')).toHaveCount(capabilities.api_reference ? 1 : 0)
      } else {
        await expect(page.getByTestId('account-tab-api')).toHaveCount(0)
      }
    })

    test('setup wizard steps', async ({ page, editions }) => {
      await openAs(page, editions, edition, '/wizard/summary', { shell: false })
      // The Community owner may come back to the wizard's summary; the demo and every paid panel have no first-run wizard here.
      const landing = capabilities.setup_wizard ? /\/wizard\/summary$/ : /\/projects\/?$/
      await expect(page).toHaveURL(landing)
    })

    // A paid panel leads these to My Projects instead of the bare not-found page; the Community panel keeps the page (1.x).
    for (const path of ['/users', '/timeline/v2', '/notifications', '/support', '/projects/abc']) {
      test(`address ${path} with no page`, async ({ page, editions }) => {
        await openAs(page, editions, edition, path, { shell: capabilities.admin_managed })
        if (capabilities.admin_managed) {
          await expect(page).toHaveURL(/\/projects\/?$/)
          await expect(page.getByTestId('instances-title')).toBeVisible()
        } else {
          await expect(page.getByTestId('not-found-card')).toBeVisible()
          expect(new URL(page.url()).pathname).toBe(path)
        }
      })
    }

    for (const path of ['/account', '/profile']) {
      test(`old address ${path} leads to My Account`, async ({ page, editions }) => {
        await openAs(page, editions, edition, path)
        await expect(page).toHaveURL(/\/my-account$/)
      })
    }

    test('/projects/new opens the create flow over My Projects', async ({ page, editions }) => {
      await openAs(page, editions, edition, '/projects/new')
      await expect(page).toHaveURL(/\/projects\/?$/)
      await expect(page.getByTestId('onboarding-installation-type-modal')).toBeVisible()
    })

    for (const path of OLD_HOSTING_PATHS) {
      test(`old address ${path} leads to My Projects`, async ({ page, editions }) => {
        await openAs(page, editions, edition, path)
        await expect(page).toHaveURL(/\/projects\/?$/)
        await expect(page.getByTestId('instances-title')).toBeVisible()
      })
    }
  })
}
