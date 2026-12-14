import type { HomeResponse } from '@/shared/session/session.api'
import { capability } from '@/shared/session/capabilities'
import { isAdminAreaPagePath } from './paid-pages'

/** The Admin Area's pages, from the one list of the paid editions' pages (`paid-pages.ts`). */
export { ADMIN_AREA_PAGE_PATHS as PANEL_PAGE_PATHS } from './paid-pages'

export interface PanelPageRouteLike {
  path: string
  name?: string | symbol | null
}

/** Whether the address is one of the panel's own pages ({@see PANEL_PAGE_PATHS}), with or without a path under it. */
export function isPanelPagePath (path: string): boolean {
  return isAdminAreaPagePath(path)
}

/**
 * A paid panel's client area never offers what the edition does not have: a page of the panel that lives in the Admin Area is not a
 * missing page, so its address leads to My Projects, silently (the product rule: no upsell and no bare "Page Not Found" in
 * the Client Area of a paid edition; 1.x redirected the same way). The Community panel has no Admin Area (`admin_managed` off), but the
 * address is still a page of the other editions, not a mistyped one: a signed-in user goes to My Projects there too (with the
 * Upgrade popup where the panel offers the upgrade, `paid-pages.ts`). A Community guest keeps the not-found page, and so
 * does any address that is no page anywhere (`unknown-address-guard.ts`).
 *
 * Nothing while `/home` is unknown (an offline boot) and nothing for an address this app serves itself: only the navigation that
 * landed on the catch-all is a page the panel has elsewhere.
 */
export function resolvePanelPageRedirect (
  to: PanelPageRouteLike,
  home: HomeResponse | null | undefined,
): { path: '/', replace: true } | undefined {
  if (to.name !== 'error' || !home?.app) {
    return undefined
  }
  const leads = capability(home, 'admin_managed') || Boolean(home.user)
  return leads && isPanelPagePath(to.path) ? { path: '/', replace: true } : undefined
}
