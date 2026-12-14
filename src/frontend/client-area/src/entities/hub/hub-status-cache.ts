import type { HubStatus } from './hub.api'

/**
 * `sessionStorage` copy of the last `GET /community/hub` answer. The header's Hub pill is on every page; read on every page load, a few
 * tabs browsing would go past the endpoint's limit and the pill would fail with 429. The pill reads it once per tab session and again
 * only when the user opens it or `/home` `app.hub_paired` says something else.
 */
export const HUB_STATUS_KEY = 'panelalpha.hub-status'

type ReadStorage = Pick<Storage, 'getItem'>
type WriteStorage = Pick<Storage, 'setItem' | 'removeItem'>

/** A browser that refuses storage (private mode, some embeds) reads the status on every page load, as before. */
function browserStorage (): Storage | null {
  try {
    return window.sessionStorage
  } catch {
    return null
  }
}

function isHubStatus (value: unknown): value is HubStatus {
  return typeof value === 'object' && value !== null && typeof (value as { paired?: unknown }).paired === 'boolean'
}

export function cachedHubStatus (storage: ReadStorage | null = browserStorage()): HubStatus | null {
  try {
    const raw = storage?.getItem(HUB_STATUS_KEY)
    if (!raw) {
      return null
    }
    const value: unknown = JSON.parse(raw)
    return isHubStatus(value) ? value : null
  } catch {
    return null
  }
}

export function rememberHubStatus (status: HubStatus, storage: WriteStorage | null = browserStorage()): void {
  try {
    storage?.setItem(HUB_STATUS_KEY, JSON.stringify(status))
  } catch {
    // No storage: the next page load reads the status again.
  }
}

export function forgetHubStatus (storage: WriteStorage | null = browserStorage()): void {
  try {
    storage?.removeItem(HUB_STATUS_KEY)
  } catch {
    // No storage: nothing was kept.
  }
}

/** The kept status when it still agrees with `/home` (`hubPaired`, unknown while `/home` has not said), else null. */
export function usableHubStatus (hubPaired: boolean | undefined, storage: ReadStorage | null = browserStorage()): HubStatus | null {
  const status = cachedHubStatus(storage)
  if (status === null || (hubPaired !== undefined && status.paired !== hubPaired)) {
    return null
  }
  return status
}
