import type { Page, Route } from '@playwright/test'
import { INSTANCE_PAGE_PRIVILEGES, instancePageRaw } from '../parity/states/instance'
import { installedRows, searchRows } from '../parity/states/instance-plugins'
import { searchThemes } from '../parity/states/instance-themes'
import { expect, test } from './support/fixtures'

// The Add New search of Plugins and Themes: the results come from the debounced request, without Enter, and the page shows
// the card skeletons while the request runs instead of the empty "Start Searching" card, which reads as "no results".
// Run: `E2E_PORT=4187 npx playwright test e2e/project-catalogue-search.spec.ts`.

test.use({ viewport: { width: 1440, height: 900 }, timezoneId: 'UTC', locale: 'en-US', colorScheme: 'light' })

/** Answers the WordPress calls of project 1: an empty featured list, and the search held until `release` is called. */
async function fakeCatalogue (page: Page, results: { plugins: unknown[], themes: unknown[] }) {
  let release: () => void = () => {}
  const held = new Promise<void>(resolve => {
    release = resolve
  })
  const searches: string[] = []
  // A WordPress project (the frame fake answers a custom one, which has no Themes page).
  await page.route('**/api/projects/1', route => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify({ data: instancePageRaw(1, { privileges: [...INSTANCE_PAGE_PRIVILEGES, 'wordpress.manage_themes'] }) }),
  }))
  await page.route('**/api/projects/1/wordpress/**', async (route: Route) => {
    const path = new URL(route.request().url()).pathname
    const json = (body: unknown) => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(body) })
    if (path.endsWith('/wordpress/plugins')) {
      return json({ data: installedRows })
    }
    if (path.endsWith('/wordpress/themes')) {
      return json({ data: [] })
    }
    if (path.endsWith('/new/featured')) {
      return json({ data: [] })
    }
    if (path.includes('/new/search/')) {
      searches.push(decodeURIComponent(path.split('/new/search/', 2)[1]!))
      await held
      return json({ data: path.includes('/plugins/') ? results.plugins : results.themes })
    }
    return json({ data: {} })
  })
  return { release: () => release(), searches }
}

async function openAddNew (page: Page, path: string): Promise<void> {
  await page.goto(path)
  // The page's own Add New, not the one of the shell header.
  await page.getByRole('main').getByRole('button', { name: 'Add New' }).first().click()
  await expect(page.getByPlaceholder('Enter search term')).toBeVisible()
}

test('a plugin search shows the skeletons while it runs and its results without Enter', async ({ page }) => {
  const catalogue = await fakeCatalogue(page, { plugins: searchRows, themes: [] })
  await openAddNew(page, '/projects/1/plugins')
  await expect(page.getByText('Start Searching For New Plugins')).toBeVisible()

  await page.getByPlaceholder('Enter search term').pressSequentially('seo helper', { delay: 40 })
  await expect(page.getByTestId('new-plugins-loading')).toBeVisible()
  await expect(page.getByText('Start Searching For New Plugins')).toBeHidden()
  // The field keeps focus and what was typed while the request runs.
  await expect(page.getByPlaceholder('Enter search term')).toBeFocused()
  await expect(page.getByPlaceholder('Enter search term')).toHaveValue('seo helper')

  catalogue.release()
  await expect(page.getByText('SEO Helper')).toBeVisible()
  await expect(page.getByText('Search Boost')).toBeVisible()
  expect(catalogue.searches).toEqual(['seo helper'])
})

test('a theme search shows the skeletons while it runs and its results without Enter', async ({ page }) => {
  const catalogue = await fakeCatalogue(page, { plugins: [], themes: searchThemes })
  await openAddNew(page, '/projects/1/advanced/themes')
  await expect(page.locator('.catalog-card-skeleton')).toHaveCount(0)

  await page.getByPlaceholder('Enter search term').pressSequentially('blog', { delay: 40 })
  await expect(page.locator('.catalog-card-skeleton').first()).toBeVisible()
  await expect(page.getByPlaceholder('Enter search term')).toHaveValue('blog')

  catalogue.release()
  await expect(page.getByText('Blog Theme')).toBeVisible()
  await expect(page.locator('.catalog-card-skeleton')).toHaveCount(0)
  expect(catalogue.searches).toEqual(['blog'])
})
