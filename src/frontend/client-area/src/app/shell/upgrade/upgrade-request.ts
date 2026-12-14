import type { ProFeatureKey } from '@/shared/pro-features/pro-features'
import { emit } from '@/shared/events/app-events'

/** The teaser behind every general "Upgrade". */
export const UPGRADE_TEASER: ProFeatureKey = 'admin-area'

// `/upgrade` opened directly (a bookmark, a link in a mail): the route leads to the projects and the shell's `ProFeatureModal` opens.
// The modal is mounted with the navbar, which may come after the navigation, so the request waits here until the modal takes it.
let pending = false

/** Opens the upgrade modal: at once when it is mounted, else when it mounts. */
export function requestUpgradeModal (): void {
  pending = true
  emit('pro-feature-open', UPGRADE_TEASER)
}

/** The modal takes the request (on mount, and when the event opened it); `true` when there was one. */
export function takeUpgradeRequest (): boolean {
  const requested = pending
  pending = false
  return requested
}
