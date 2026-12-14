import type { Page } from '@playwright/test'

/**
 * Holds the requests matching `pattern` until the returned `release` is called; then they go on to the next handler (`route.fallback`,
 * the fake backend). Register it before the navigation that sends the requests.
 */
export async function holdRoute (page: Page, pattern: string | RegExp): Promise<() => void> {
  let release: () => void = () => {}
  const gate = new Promise<void>(resolve => {
    release = resolve
  })
  await page.route(pattern, async route => {
    await gate
    await route.fallback()
  })
  return release
}
