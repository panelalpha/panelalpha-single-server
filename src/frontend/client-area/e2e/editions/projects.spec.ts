import type { Page } from '@playwright/test'
import { editionCapabilities, editionServices, MAIN_EDITIONS } from '../support/editions'
import { DOCKER_PROJECT, WORDPRESS_PROJECT } from '../support/fake-editions-api'
import { expect, test } from '../support/fixtures'
import { advancedItems, missingTranslationKeys, openAs, projectTabs } from './edition-page'

// My Projects and a project's page in every edition: the list, the project tabs, the Advanced tab with its hosting sections (File
// manager, Domains, FTP, SFTP, Databases, Cron; Containers for a Docker project), the Backups tab and the copy dialog. The projects and
// their privileges are the same on every panel, so everything but the capability-driven parts must be the same too.

test.use({ viewport: { width: 1440, height: 900 }, timezoneId: 'UTC', locale: 'en-US', colorScheme: 'light' })

const SECTIONS = ['file-manager', 'domains', 'ftp', 'sftp', 'databases', 'cron'] as const

const PROJECTS = [
  { id: WORDPRESS_PROJECT, kind: 'WordPress', name: 'Studio Blog', tabs: ['general', 'statistics', 'backups', 'plugins', 'advanced'], sections: [...SECTIONS] },
  { id: DOCKER_PROJECT, kind: 'Docker', name: 'Shop API', tabs: ['general', 'statistics', 'backups', 'advanced'], sections: [...SECTIONS, 'containers'] },
] as const

/** The Advanced sidebar items of a project, without the hosting sections: the project's own pages. */
const isSection = (key: string): boolean => (SECTIONS as readonly string[]).includes(key) || key === 'containers'

async function projectFrameReady (page: Page): Promise<void> {
  await expect(page.locator('[data-testid^="instance-tab-"]').first()).toBeVisible()
}

for (const edition of MAIN_EDITIONS) {
  const capabilities = editionCapabilities(edition)

  test.describe(`projects: ${edition.title}`, () => {
    test('the list shows the WordPress and the Docker project', async ({ page, editions }) => {
      await openAs(page, editions, edition, '/projects')
      await expect(page.getByRole('link', { name: 'Studio Blog', exact: true })).toBeVisible()
      await expect(page.getByRole('link', { name: 'Shop API', exact: true })).toBeVisible()
      // Open Project on each card (`open_project`, on in every edition).
      await expect(page.getByRole('button', { name: 'Open Project' })).toBeVisible()
    })

    for (const project of PROJECTS) {
      test(`${project.kind} project: tabs, Advanced sections`, async ({ page, editions }) => {
        await openAs(page, editions, edition, `/projects/${project.id}/advanced/details`)
        await projectFrameReady(page)
        expect(await projectTabs(page)).toEqual(project.tabs)
        const items = await advancedItems(page)
        // Every hosting section the panel offers (`hosting_sections`, all of them in every edition), in the Community order.
        expect(items.filter(item => isSection(item))).toEqual(project.sections.filter(section => capabilities.hosting_sections.includes(section)))
        expect(items[0]).toBe('details')
      })

      for (const section of project.sections) {
        test(`${project.kind} project: ${section} opens in Advanced`, async ({ page, editions }) => {
          await openAs(page, editions, edition, `/projects/${project.id}/advanced/${section}`)
          await expect(page.getByTestId(`advanced-sidebar-${section}`)).toHaveClass(/v-list-item--active/)
          await expect(page).toHaveURL(new RegExp(`/projects/${project.id}/advanced/${section}$`))
          await expect(page.locator('.page-title__title').first()).toBeVisible()
          expect(await missingTranslationKeys(page)).toEqual([])
        })
      }
    }

    // `upgrade` (Community only): the Advanced list has the locked DNS Zone and Email Accounts pages, before Logs; other panels have neither
    // and send a direct URL to Details.
    if (capabilities.upgrade) {
      test('Advanced lists the locked DNS Zone and Email Accounts pages with a PRO badge', async ({ page, editions }) => {
        await openAs(page, editions, edition, `/projects/${WORDPRESS_PROJECT}/advanced/details`)
        await projectFrameReady(page)
        const items = await advancedItems(page)
        expect(items.indexOf('pro-email')).toBe(items.indexOf('pro-dns') + 1)
        for (const section of items.filter(item => isSection(item))) {
          expect(items.indexOf(section)).toBeLessThan(items.indexOf('pro-dns'))
        }
        if (items.includes('logs')) {
          expect(items.indexOf('pro-email')).toBeLessThan(items.indexOf('logs'))
        }
        for (const key of ['pro-dns', 'pro-email']) {
          await expect(page.getByTestId(`advanced-sidebar-${key}`).getByTestId('pro-badge')).toBeVisible()
        }
      })

      for (const [segment, headers] of [
        ['pro-dns', ['Name', 'TTL', 'Type', 'Value', 'Actions']],
        ['pro-email', ['Email', 'Usage / Quota', 'Updated', 'Actions']],
      ] as const) {
        test(`${segment} opens the locked page, and its button asks for the order link`, async ({ page, editions }) => {
          await openAs(page, editions, edition, `/projects/${WORDPRESS_PROJECT}/advanced/${segment}`)
          await expect(page.getByTestId('pro-locked-page')).toBeVisible()
          await expect(page.getByTestId(`advanced-sidebar-${segment}`)).toHaveClass(/v-list-item--active/)
          for (const header of headers) {
            await expect(page.getByTestId('pro-locked-page').getByText(header, { exact: true }).first()).toBeAttached()
          }
          expect(await missingTranslationKeys(page)).toEqual([])
          const order = page.waitForRequest('**/community/upgrade/start')
          await page.getByTestId('pro-locked-upgrade').click()
          await order
        })
      }
    } else {
      test('Advanced has no locked pages, and a direct URL goes to Details', async ({ page, editions }) => {
        await openAs(page, editions, edition, `/projects/${WORDPRESS_PROJECT}/advanced/details`)
        await projectFrameReady(page)
        const items = await advancedItems(page)
        expect(items).not.toContain('pro-dns')
        expect(items).not.toContain('pro-email')
        for (const segment of ['pro-dns', 'pro-email']) {
          await openAs(page, editions, edition, `/projects/${WORDPRESS_PROJECT}/advanced/${segment}`)
          await expect(page).toHaveURL(new RegExp(`/projects/${WORDPRESS_PROJECT}/advanced/details$`))
          await expect(page.getByTestId('pro-locked-page')).toHaveCount(0)
        }
      })
    }

    // `upgrade` (Community only): its project has no `general.manage_shared_access`, so Share is a Pro teaser; other panels keep the button.
    if (capabilities.upgrade) {
      test('Share is a Pro teaser that opens the sharing modal, then asks for the order link', async ({ page, editions }) => {
        await openAs(page, editions, edition, `/projects/${WORDPRESS_PROJECT}/general`)
        const share = page.getByTestId('top-bar-share-locked')
        await expect(share).toBeVisible()
        await expect(share.locator('xpath=..').getByTestId('pro-badge')).toBeVisible()
        await expect(page.getByTestId('top-bar-share')).toHaveCount(0)
        await share.click()
        const modal = page.getByTestId('pro-feature-modal')
        await expect(modal).toBeVisible()
        await expect(modal).toContainText('Share This Project')
        expect(await missingTranslationKeys(page)).toEqual([])
        const order = page.waitForRequest('**/community/upgrade/start')
        await page.getByTestId('pro-feature-upgrade').click()
        await order
      })
    } else {
      test('Share is the real button, with no Pro badge in the top bar', async ({ page, editions }) => {
        await openAs(page, editions, edition, `/projects/${WORDPRESS_PROJECT}/general`)
        await expect(page.getByTestId('top-bar-share')).toBeVisible()
        await expect(page.getByTestId('top-bar-share-locked')).toHaveCount(0)
        await expect(page.getByTestId('pro-badge')).toHaveCount(0)
      })
    }

    test('Backups: the plan\'s usage where a plan limits backups', async ({ page, editions }) => {
      await openAs(page, editions, edition, `/projects/${WORDPRESS_PROJECT}/backups`)
      await expect(page.getByTestId('backups-table')).toBeVisible()
      await expect(page.getByTestId('backups-add-new')).toBeVisible()
      await expect(page.getByTestId('backups-usage-item')).toHaveCount(capabilities.backups.plan_limits ? 3 : 0)
      await expect(page.getByTestId('backup-store-missing-notice')).toHaveCount(0)
    })

    test('Backups without a store: the link to Settings for the one who sets it up', async ({ page, editions }) => {
      editions.backups = { store: false }
      await openAs(page, editions, edition, `/projects/${WORDPRESS_PROJECT}/backups`)
      const notice = page.getByTestId('backup-store-missing-notice')
      await expect(notice).toBeVisible()
      const link = notice.getByRole('link')
      // `backups.store_setup`: only the Community owner sets the store up (in Settings); a client is told to ask the provider.
      await (capabilities.backups.store_setup ? expect(link).toHaveAttribute('href', '/settings?tab=backups') : expect(link).toHaveCount(0))
    })

    test('the copy dialog offers the user\'s own services', async ({ page, editions }) => {
      await openAs(page, editions, edition, `/projects/${WORDPRESS_PROJECT}/advanced/copy-instance`)
      await page.getByTestId('copy-instance-open').click()
      const modal = page.getByTestId('copy-instance-modal')
      await expect(modal).toBeVisible()
      await modal.locator('.v-select').first().click()
      const options = page.locator('.v-overlay--active .v-list-item')
      const services = editionServices(edition)
      await expect(options).toHaveCount(services.length)
      for (const [index, service] of services.entries()) {
        await expect(options.nth(index)).toContainText(service.name)
      }
    })
  })
}
