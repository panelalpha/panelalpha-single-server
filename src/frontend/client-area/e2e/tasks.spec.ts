import type { Page } from '@playwright/test'
import { FIXED } from './support/fake-tasks-api'
import { expect, test } from './support/fixtures'

// Behaviour of the Tasks screen (`/tasks`) against its fake.
// Run: `E2E_PORT=4187 npx playwright test e2e/tasks.spec.ts`.
//
// The clock: `page.clock.install({ time: FIXED })` before `goto` (time runs from FIXED, so the Vue handlers work; `setFixedTime` before `goto`
// would make Vue 3 skip them), the dates of the fake are counted from FIXED, and after the first render `pauseAt` stops the timers. The pause
// jumps the clock one minute ahead and fires the 5 s poll of the queued / running tasks on the way; its answer is stamped with the paused
// clock, so every relative time is the same on every run. Elements mounted after the pause take no click.

/** How far the pause moves the clock past FIXED. */
const PAUSE_AFTER_MS = 60_000

test.use({ viewport: { width: 1440, height: 900 }, timezoneId: 'UTC', locale: 'en-US', colorScheme: 'light' })

/** Opens the screen, waits for the rows, then pauses the clock after the poll has refreshed the times. */
async function openTasks (page: Page, tasks: { taskQueries: URLSearchParams[] }): Promise<void> {
  await page.clock.install({ time: FIXED })
  await page.goto('/tasks')
  await expect(page.getByTestId('tasks-row').first()).toBeVisible()
  const before = tasks.taskQueries.length
  await page.clock.pauseAt(FIXED + PAUSE_AFTER_MS)
  // The poll fired by the pause asks again; its answer carries the paused `now`.
  await expect.poll(() => tasks.taskQueries.length).toBeGreaterThan(before)
}

test.describe('tasks', () => {
  test.beforeEach(async ({ page }) => {
    // The avatar of the user menu comes from gravatar (outside `/api`): blocked, so the run does not depend on the network.
    await page.route('**/www.gravatar.com/**', route => route.abort())
  })

  test('lists the tasks grouped by day', async ({ page, tasks }) => {
    await openTasks(page, tasks)
    await expect(page.getByTestId('tasks-row')).toHaveCount(8)
  })

  test('a failed task opened with the keyboard shows its error', async ({ page, tasks }) => {
    await openTasks(page, tasks)
    const failed = page.getByTestId('tasks-row').nth(3)
    await failed.focus()
    await page.keyboard.press('Enter')
    await expect(failed).toHaveAttribute('aria-expanded', 'true')
    // The details have no role or name of their own (a table row), so the container stays a test id; the error is found by its text.
    const details = page.getByTestId('tasks-details')
    await expect(details).toBeVisible()
    await expect(details.getByText(/Could not resolve host/)).toBeVisible()
  })
})
