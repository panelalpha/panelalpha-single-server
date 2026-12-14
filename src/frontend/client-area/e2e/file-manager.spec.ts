import type { Page } from '@playwright/test'
import { FTP_PROJECT_HOME } from '../parity/states/ftp'
import { hostingService } from '../parity/states/hosting'
import { ADVANCED_PRIVILEGES, ADVANCED_PROJECT_ID, advancedFrameHandlers, advancedInstance } from '../parity/states/instance-advanced-frame'
import { FM_PATH } from './support/fake-file-manager-api'
import { expect, test } from './support/fixtures'
import { holdRoute } from './support/hold-route'

// Browser-level flows of the native File Manager (the Advanced tab of a project, `FM_PATH`), one risk per test. Every test gets its own fake
// backend (`backend` fixture, see `support/fake-file-manager-api.ts`), so tests stay independent and run in any order. Names
// carry a timestamp suffix, so a re-run never collides with a file a previous run left behind (the fake is in memory anyway).
// Locators follow the translations in `parity/fixtures/translation.en.json`.

/** A name unique to this test run. */
const unique = (prefix: string): string => `${prefix}-${Date.now()}`

async function openFileManager (page: Page): Promise<void> {
  await page.goto(FM_PATH)
  await expect(page.getByRole('heading', { name: 'File Manager' })).toBeVisible()
  await expect(page.getByRole('cell', { name: 'readme.txt', exact: true })).toBeVisible()
}

/** The project of the page (`GET /projects/41`) with `overrides`; its server account is the fake's default one. */
function setProject (backend: { frameHandlers?: Record<string, unknown> }, overrides: Record<string, unknown>): void {
  backend.frameHandlers = {
    ...backend.frameHandlers,
    [`GET /projects/${ADVANCED_PROJECT_ID}`]: { json: { data: advancedInstance(ADVANCED_PRIVILEGES, { server_account_id: 11, ...overrides }) } },
  }
}

/** Replaces the services of the fake (the first one is the one the page shows). */
function setServices (backend: { services: unknown[] }, services: unknown[]): void {
  backend.services.splice(0, backend.services.length, ...services)
}

test.describe('navigation', () => {
  test('double-click opens a folder, Up goes up, Back and Forward walk the history', async ({ page, backend }) => {
    const folder = unique('nav-folder')
    backend.addDirectory(folder)
    backend.addFile(`${folder}/inside.txt`)
    await openFileManager(page)

    await page.getByRole('cell', { name: folder, exact: true }).dblclick()
    await expect(page.getByRole('cell', { name: 'inside.txt', exact: true })).toBeVisible()
    await expect(page.getByRole('cell', { name: 'readme.txt', exact: true })).toHaveCount(0)

    await page.getByRole('button', { name: 'Up', exact: true }).click()
    await expect(page.getByRole('cell', { name: 'readme.txt', exact: true })).toBeVisible()

    await page.getByRole('button', { name: 'Back', exact: true }).click()
    await expect(page.getByRole('cell', { name: 'inside.txt', exact: true })).toBeVisible()

    await page.getByRole('button', { name: 'Forward', exact: true }).click()
    await expect(page.getByRole('cell', { name: folder, exact: true })).toBeVisible()
  })

  test('the folder tree and the breadcrumb open the same folder', async ({ page, backend }) => {
    backend.addFile('logs/app.log')
    await openFileManager(page)

    await page.getByRole('treeitem', { name: 'logs', exact: true }).click()
    await expect(page.getByRole('cell', { name: 'app.log', exact: true })).toBeVisible()

    await page.getByLabel('breadcrumb').getByRole('button', { name: 'File Manager', exact: true }).click()
    await expect(page.getByRole('cell', { name: 'readme.txt', exact: true })).toBeVisible()
    await expect(page.getByRole('cell', { name: 'app.log', exact: true })).toHaveCount(0)
  })
})

test.describe('search', () => {
  test('a phrase narrows the list, Clear Filter brings it back, a folder change clears the field', async ({ page, backend }) => {
    const folder = unique('search-folder')
    backend.addDirectory(folder)
    backend.addFile(`${folder}/inside.txt`)
    await openFileManager(page)
    const search = page.getByLabel('Enter search term')

    await search.fill('READ')
    await expect(page.getByRole('cell', { name: 'readme.txt', exact: true })).toBeVisible()
    await expect(page.getByRole('cell', { name: folder, exact: true })).toHaveCount(0)

    await search.fill('no-such-name')
    await expect(page.getByTestId('fm-no-results')).toBeVisible()
    await page.getByRole('button', { name: 'Clear Filter' }).click()
    await expect(search).toHaveValue('')
    await expect(page.getByRole('cell', { name: folder, exact: true })).toBeVisible()

    await search.fill(folder)
    await page.getByRole('cell', { name: folder, exact: true }).dblclick()
    await expect(page.getByRole('cell', { name: 'inside.txt', exact: true })).toBeVisible()
    await expect(search).toHaveValue('')
  })
})

test.describe('views and selection', () => {
  test('the Grid view shows tiles instead of rows, and a click selects one tile', async ({ page }) => {
    await openFileManager(page)

    await page.getByRole('button', { name: 'Grid', exact: true }).click()
    await expect(page.getByRole('cell', { name: 'readme.txt', exact: true })).toHaveCount(0)
    await expect(page.getByText('readme.txt', { exact: true }).first()).toBeVisible()

    await page.getByText('readme.txt', { exact: true }).first().click()
    await expect(page.locator('.fm-grid-item.active')).toHaveCount(1)
  })

  test('a selected row is counted in the footer', async ({ page }) => {
    await openFileManager(page)

    await page.getByRole('cell', { name: 'readme.txt', exact: true }).click()
    await expect(page.getByTestId('fm-info').locator('.fm-info__value').first()).toHaveText('1')
  })

  test('Back and Copy are disabled in the home folder without a selection', async ({ page }) => {
    await openFileManager(page)

    await expect(page.getByRole('button', { name: 'Back', exact: true })).toBeDisabled()
    // The file manager's own Copy: the project's top bar has a Copy Project button too.
    await expect(page.getByTestId('fm-navbar').getByRole('button', { name: 'Copy', exact: true })).toBeDisabled()
  })

  test('an empty folder shows the empty state', async ({ page }) => {
    // `logs` is an empty folder of the default tree.
    await openFileManager(page)

    await page.getByRole('cell', { name: 'logs', exact: true }).dblclick()
    await expect(page.getByRole('button', { name: 'Up', exact: true })).toBeEnabled()
    await expect(page.getByTestId('fm-empty')).toBeVisible()
    await expect(page.getByRole('cell', { name: 'readme.txt', exact: true })).toHaveCount(0)
  })
})

test('a new folder appears in the list and in the tree', async ({ page }) => {
  const name = unique('new-folder')
  await openFileManager(page)

  await page.getByRole('button', { name: 'New folder', exact: true }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Folder name').fill(name)
  await dialog.getByRole('button', { name: 'Submit', exact: true }).click()

  await expect(page.getByRole('cell', { name, exact: true })).toBeVisible()
  await expect(page.getByRole('treeitem', { name, exact: true })).toBeVisible()
})

test.describe('upload', () => {
  test('an uploaded file appears in the folder', async ({ page }) => {
    const name = `${unique('upload')}.txt`
    await openFileManager(page)

    await page.getByRole('button', { name: 'Upload', exact: true }).click()
    const dialog = page.getByRole('dialog')
    const [chooser] = await Promise.all([
      page.waitForEvent('filechooser'),
      dialog.getByRole('button', { name: 'Select files', exact: true }).click(),
    ])
    await chooser.setFiles({ name, mimeType: 'text/plain', buffer: Buffer.from('hello') })
    await expect(dialog.getByText(name, { exact: true })).toBeVisible()
    await dialog.getByRole('button', { name: 'Submit', exact: true }).click()

    await expect(page.getByRole('cell', { name, exact: true })).toBeVisible()
  })

  test('the upload limit counts the whole selection and blocks Submit', async ({ page, backend }) => {
    backend.uploadMaxFilesize = 100
    await openFileManager(page)

    await page.getByRole('button', { name: 'Upload', exact: true }).click()
    const dialog = page.getByRole('dialog')
    const [chooser] = await Promise.all([
      page.waitForEvent('filechooser'),
      dialog.getByRole('button', { name: 'Select files', exact: true }).click(),
    ])
    // Each file is under the limit (60 < 100); together they are 120 bytes, over it.
    await chooser.setFiles([
      { name: 'first.bin', mimeType: 'application/octet-stream', buffer: Buffer.alloc(60) },
      { name: 'second.bin', mimeType: 'application/octet-stream', buffer: Buffer.alloc(60) },
    ])

    await expect(dialog.getByText('File size limit exceeded!', { exact: true })).toBeVisible()
    await expect(dialog.getByRole('button', { name: 'Submit', exact: true })).toBeDisabled()
  })
})

test('rename changes the name in the list', async ({ page, backend }) => {
  const oldName = `${unique('old')}.txt`
  const newName = `${unique('new')}.txt`
  backend.addFile(oldName)
  await openFileManager(page)

  await page.getByRole('cell', { name: oldName, exact: true }).click({ button: 'right' })
  await page.getByRole('menuitem', { name: 'Rename', exact: true }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Enter new name').fill(newName)
  await dialog.getByRole('button', { name: 'Submit', exact: true }).click()

  await expect(page.getByRole('cell', { name: newName, exact: true })).toBeVisible()
  await expect(page.getByRole('cell', { name: oldName, exact: true })).toHaveCount(0)
})

test('ctrl+click selects several items, and Delete removes only them', async ({ page, backend }) => {
  const stamp = unique('batch')
  const first = `${stamp}-a.txt`
  const second = `${stamp}-b.txt`
  const kept = `${stamp}-keep.txt`
  backend.addFile(first)
  backend.addFile(second)
  backend.addFile(kept)
  await openFileManager(page)

  await page.getByRole('cell', { name: first, exact: true }).click()
  await page.getByRole('cell', { name: second, exact: true }).click({ modifiers: ['Control'] })
  await page.getByRole('button', { name: 'Delete', exact: true }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByRole('button', { name: 'Delete', exact: true }).click()

  await expect(page.getByRole('cell', { name: first, exact: true })).toHaveCount(0)
  await expect(page.getByRole('cell', { name: second, exact: true })).toHaveCount(0)
  await expect(page.getByRole('cell', { name: kept, exact: true })).toBeVisible()
})

test('copy and paste put a copy into another folder and keep the source', async ({ page, backend }) => {
  const stamp = unique('copy')
  const file = `${stamp}.txt`
  const target = `${stamp}-target`
  backend.addFile(file)
  backend.addDirectory(target)
  await openFileManager(page)

  await page.getByRole('cell', { name: file, exact: true }).click()
  await page.getByTestId('fm-navbar').getByRole('button', { name: 'Copy', exact: true }).click()
  await expect(page.getByText('Copied to clipboard!', { exact: true })).toBeVisible()

  await page.getByRole('cell', { name: target, exact: true }).dblclick()
  await page.getByRole('button', { name: 'Paste', exact: true }).click()
  await expect(page.getByRole('cell', { name: file, exact: true })).toBeVisible()

  await page.getByRole('button', { name: 'Up', exact: true }).click()
  await expect(page.getByRole('cell', { name: file, exact: true })).toBeVisible()
})

test('zip creates an archive on a cPanel account', async ({ page, backend }) => {
  const stamp = unique('zip')
  const file = `${stamp}.txt`
  const archive = `${stamp}-archive`
  backend.addFile(file)
  await openFileManager(page)

  await page.getByRole('cell', { name: file, exact: true }).click({ button: 'right' })
  await page.getByRole('menuitem', { name: 'Zip', exact: true }).click()
  const dialog = page.getByRole('dialog')
  await dialog.getByLabel('Archive name').fill(archive)
  await dialog.getByRole('button', { name: 'Submit', exact: true }).click()

  await expect(page.getByRole('cell', { name: `${archive}.zip`, exact: true })).toBeVisible()
})

test('a wp-cloud account has no Zip in the context menu', async ({ page, backend }) => {
  const file = unique('wp-file') + '.txt'
  setServices(backend, [hostingService({ hosting_server_type: 'wp-cloud' })])
  setProject(backend, { hosting_server_type: 'wp-cloud' })
  backend.addFile(file)
  await openFileManager(page)

  await expect(page.getByText('Due to server restrictions', { exact: false })).toBeVisible()
  await page.getByRole('cell', { name: file, exact: true }).click({ button: 'right' })
  // The menu is open when Rename shows; only then is the absence of Zip meaningful.
  await expect(page.getByRole('menuitem', { name: 'Rename', exact: true })).toBeVisible()
  await expect(page.getByRole('menuitem', { name: 'Zip', exact: true })).toHaveCount(0)
})

test('a project in diagnostic mode shows the alert and no File Manager card', async ({ page, backend }) => {
  setProject(backend, { diagnostic_mode: true })
  await page.goto(FM_PATH)

  // The project page itself refuses a project in diagnostic mode: the alert, and the list instead of the page.
  await expect(page.getByText('currently not possible (Diagnostic Mode)', { exact: false })).toBeVisible()
  await expect(page.getByTestId('file-manager')).toHaveCount(0)
})

test('a folder changed while the page was elsewhere is listed fresh on the next visit', async ({ page, backend }) => {
  const folder = unique('fresh')
  const late = `${unique('late')}.txt`
  backend.addDirectory(folder)
  await openFileManager(page)

  await page.getByRole('cell', { name: folder, exact: true }).dblclick()
  await expect(page.getByRole('button', { name: 'Up', exact: true })).toBeEnabled()
  await page.getByRole('button', { name: 'Up', exact: true }).click()
  await expect(page.getByRole('cell', { name: folder, exact: true })).toBeVisible()

  // Someone else adds a file to the folder after the first visit.
  backend.addFile(`${folder}/${late}`)

  await page.getByRole('cell', { name: folder, exact: true }).dblclick()
  await expect(page.getByRole('cell', { name: late, exact: true })).toBeVisible()
})

test.describe('loading and errors', () => {
  test('a failed folder request shows the server message in the alert and keeps the page', async ({ page }) => {
    // Registered before the navigation, so it answers the folder request ahead of the fake backend.
    await page.route('**/api/file-manager/content/**', route => route.fulfill({
      status: 500,
      contentType: 'application/json',
      body: JSON.stringify({ message: 'Server Error' }),
    }))
    await page.goto(FM_PATH)

    await expect(page.getByRole('heading', { name: 'File Manager' })).toBeVisible()
    await expect(page.getByTestId('shell-alert-manager')).toContainText('Server Error')
  })

  test('the footer spinner shows while the folder request is pending, and the list follows', async ({ page }) => {
    const release = await holdRoute(page, '**/api/file-manager/content/**')
    await page.goto(FM_PATH)

    await expect(page.getByRole('heading', { name: 'File Manager' })).toBeVisible()
    await expect(page.locator('.fm-info__icons .v-progress-circular').first()).toBeVisible()

    release()
    await expect(page.getByRole('cell', { name: 'readme.txt', exact: true })).toBeVisible()
  })
})

// On a phone (375 px) the folder tree is behind the "Folders" toggle, closed by default.
test.describe('mobile', () => {
  test.use({ viewport: { width: 375, height: 812 } })

  test('the folder tree is closed by default and the toggle opens it', async ({ page }) => {
    await openFileManager(page)
    const toggle = page.getByTestId('fm-tree-toggle')
    await expect(toggle).toHaveAttribute('aria-expanded', 'false')

    await toggle.click()
    await expect(toggle).toHaveAttribute('aria-expanded', 'true')
    await expect(page.getByRole('treeitem', { name: 'logs', exact: true })).toBeVisible()
  })
})

test.describe('project frame', () => {
  test('the File Manager opens in the Advanced tab of a project and lists the home folder', async ({ page, backend }) => {
    backend.home = FTP_PROJECT_HOME
    backend.frameHandlers = advancedFrameHandlers()
    await page.goto(`/projects/${ADVANCED_PROJECT_ID}/advanced/file-manager`)

    await expect(page.getByTestId('advanced-sidebar')).toBeVisible()
    await expect(page.getByRole('cell', { name: 'readme.txt', exact: true })).toBeVisible()
  })
})
