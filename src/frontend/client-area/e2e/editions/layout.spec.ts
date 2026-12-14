import type { EditionSpec } from '../support/editions'
import type { FakeEditionsBackend } from '../support/fake-editions-api'
import type { Page } from '@playwright/test'
import { editionCapabilities, EDITIONS } from '../support/editions'
import { DOCKER_PROJECT, WORDPRESS_PROJECT } from '../support/fake-editions-api'
import { expect, test } from '../support/fixtures'
import { layoutSignature, openAs, signatureDiff } from './edition-page'

// One layout in every edition: each screen of a paid panel renders the Community panel's structure (the test ids of the visible
// elements in the app bar and the main area, in order), apart from the parts the server's capabilities turn on or off. Data that differs
// between the panels (a second service on Multi, the plan name) never adds or removes a test id here, so any other difference is a
// layout that branched.

test.use({ viewport: { width: 1440, height: 900 }, timezoneId: 'UTC', locale: 'en-US', colorScheme: 'light' })

interface Screen {
  path: string
  /** The element the screen is ready with. */
  ready: (page: Page) => ReturnType<Page['getByTestId']>
  /** The panels that offer the screen at all (default: every one). */
  offeredTo?: (edition: EditionSpec) => boolean
}

const SCREENS: Screen[] = [
  { path: '/projects', ready: page => page.getByTestId('instances-content') },
  ...[WORDPRESS_PROJECT, DOCKER_PROJECT].flatMap(id => [
    { path: `/projects/${id}/general`, ready: (page: Page) => page.getByTestId('instance-page-content') },
    { path: `/projects/${id}/backups`, ready: (page: Page) => page.getByTestId('backups-table') },
    ...['details', 'file-manager', 'domains', 'ftp', 'sftp', 'databases', 'cron', ...(id === DOCKER_PROJECT ? ['containers'] : [])].map(section => ({
      path: `/projects/${id}/advanced/${section}`,
      ready: (page: Page) => page.getByTestId(`advanced-sidebar-${section}`),
    })),
  ]),
  { path: '/tasks', ready: page => page.getByTestId('tasks-row').first() },
  // `connect_ai`: off for a client whose MCP is off.
  { path: '/connect-ai', ready: page => page.getByTestId('connect-ai-oauth'), offeredTo: edition => edition.apiAccess === null || edition.apiAccess.mcp },
  // My Server's Usage: where the panel is one server (`server_metrics`).
  { path: '/my-server', ready: page => page.getByTestId('graphs-card').first(), offeredTo: edition => !edition.multiServer },
]

/** The test ids a capability adds to (or takes from) every signed-in screen: the navbar's tabs and its Hub pill. */
function shellDifference (edition: EditionSpec): { added: string[], missing: string[] } {
  const added: string[] = []
  const missing: string[] = []
  if (edition.paid) {
    // `hub_pairing` and the locked Admin Area gear (Community only).
    missing.push('shell-hub-status', 'shell-admin-activator')
    if (edition.apiAccess?.mcp !== true) {
      // `connect_ai` off for a client whose MCP is off.
      missing.push('shell-tab-connect-ai')
    }
  } else if (edition.demo) {
    missing.push('shell-hub-status', 'shell-admin-activator')
  }
  return { added, missing }
}

/** The differences of a screen's own content, each named by the capability that makes it. */
function screenDifference (edition: EditionSpec, path: string): { added: string[], missing: string[] } {
  const added: string[] = []
  const missing: string[] = []
  if (/\/projects\/\d+\//.test(path) && !editionCapabilities(edition).upgrade) {
    // `upgrade` (Community only): the project has no `general.manage_shared_access`, so the top bar of every project page shows the locked
    // Share with a PRO badge, where a paid client's project has the real Share button.
    added.push('top-bar-share')
    missing.push('top-bar-share-locked', 'pro-badge')
  }
  if (/\/projects\/\d+\/advanced\/[^/]+$/.test(path) && !editionCapabilities(edition).upgrade) {
    // `upgrade` (Community only): the Advanced list has the locked DNS Zone and Email Accounts items, each with a PRO badge.
    missing.push('advanced-sidebar-pro-dns', 'advanced-sidebar-pro-email')
    if (!missing.includes('pro-badge')) {
      missing.push('pro-badge')
    }
  }
  if (path.endsWith('/backups') && edition.paid) {
    // `backups.plan_limits`: the plan's usage chips next to the title.
    added.push('backups-usage-item')
  }
  return { added, missing }
}

async function signatureOf (page: Page, editions: FakeEditionsBackend, edition: EditionSpec, screen: Screen): Promise<string[]> {
  await openAs(page, editions, edition, screen.path)
  await expect(screen.ready(page)).toBeVisible()
  // Wait until the screen stops loading: no skeleton left.
  await expect(page.locator('main .v-skeleton-loader')).toHaveCount(0)
  return layoutSignature(page)
}

const COMPARED = [EDITIONS.pro, EDITIONS.business, EDITIONS.multi, EDITIONS.demo, EDITIONS['pro-no-mcp']]

for (const screen of SCREENS) {
  test(`layout of ${screen.path} matches Community`, async ({ page, editions }) => {
    const reference = await signatureOf(page, editions, EDITIONS.community, screen)
    expect(reference.length).toBeGreaterThan(5)
    for (const edition of COMPARED.filter(candidate => screen.offeredTo?.(candidate) ?? true)) {
      const actual = await signatureOf(page, editions, edition, screen)
      const shell = shellDifference(edition)
      const own = screenDifference(edition, screen.path)
      expect.soft(signatureDiff(reference, actual), `${edition.title} on ${screen.path}`).toEqual({
        added: [...shell.added, ...own.added].toSorted(),
        missing: [...shell.missing, ...own.missing].toSorted(),
      })
    }
  })
}
