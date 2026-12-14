import type { HomeResponse } from '@/shared/session/session.api'
import { adminAreaOffered, showUpgrade } from '@/shared/session/home-access'

/**
 * Pure rules of the Admin Area gear (`admin_area`) (`adminAppUrl`, `hasRunningTasks`, `hasUncompletedImports`, `hasBadge`).
 */

/** `adminAppUrl`: only the panel's own administrator gets the link (`admin_area`); otherwise `null`. */
export function adminAppUrl (home: HomeResponse | null | undefined): string | null {
  if (!adminAreaOffered(home)) {
    return null
  }
  const admin = home?.admin as { app_url?: string } | null | undefined
  return admin?.app_url ?? null
}

/**
 * The panel's own user without an admin in the session (`admin.app_url` missing, e.g. right after a Community panel's upgrade):
 * the gear asks the server for the Admin Area's address, which also signs the admin in where it can.
 */
export function adminSignInNeeded (home: HomeResponse | null | undefined): boolean {
  return adminAreaOffered(home) && adminAppUrl(home) === null
}

export function hasRunningTasks (home: HomeResponse | null | undefined): boolean {
  return Boolean(home?.app?.single_server?.has_running_tasks)
}

export function hasUncompletedImports (home: HomeResponse | null | undefined): boolean {
  return Boolean(home?.app?.single_server?.has_uncompleted_imports)
}

/** Red dot on the activator. */
export function adminHasBadge (home: HomeResponse | null | undefined): boolean {
  return hasRunningTasks(home) || hasUncompletedImports(home)
}

/** The gear: a link to the Admin Area, a locked copy that opens the Pro teaser (Community with Upgrade on), or nothing. */
export function adminAreaMode (home: HomeResponse | null | undefined): 'full' | 'locked' | null {
  if (adminAreaOffered(home)) {
    return 'full'
  }
  return showUpgrade(home) ? 'locked' : null
}
