import type { HomeResponse } from '@/shared/session/session.api'
import { showUpgrade } from '@/shared/session/home-access'
import { type OfferedAreaRouteLike, resolveOfferedAreaRedirect } from './offered-area-guard'
import { resolveSetupGuardRedirect } from './setup-guard'

/**
 * The Admin Area's pages this app has no page of its own for: the panel's users and admins, its plans, servers, reports and settings,
 * plus the 1.x Admin Area's timeline. The Admin Area lives at another address (a different port, or another host), so a bookmark of
 * one lands on this app's catch-all.
 *
 * Every top-level path of the Admin Area's router (`admin-area/src/Routes.js`) is here, in {@see ADMIN_AREA_PATHS_ANSWERED_HERE} or in
 * {@see PAID_CLIENT_AREA_PATHS}; the backend's Free suite checks that against the Admin Area checkout, so a new Admin Area page can't
 * be missed here.
 */
export const ADMIN_AREA_PAGE_PATHS = [
  '/admin-group',
  '/admins',
  '/automatic-ssl',
  '/background-billing',
  '/dashboard',
  '/dns-servers',
  '/dns-zones',
  '/email-servers',
  '/integrations',
  '/licence',
  '/login-as-user',
  '/no-access',
  '/notifications',
  '/plan',
  '/plans',
  '/plugins-and-themes',
  '/remote-backups',
  '/reports',
  '/server',
  '/servers',
  '/theme-categories',
  '/timeline',
  '/users',
] as const

/**
 * The Admin Area's paths this app answers otherwise: the sign-in and setup pages, its own pages under the same address, and the Admin
 * Area shortcuts `/logs`, `/migrations` and `/configuration`, which open the Admin Area teaser (`upgrade.routes.ts`).
 */
export const ADMIN_AREA_PATHS_ANSWERED_HERE = [
  '/configuration',
  '/hub-connected',
  '/hub-login',
  '/instances',
  '/login',
  '/logout',
  '/logs',
  '/migrations',
  '/password-reset',
  '/projects',
  '/tasks',
  '/wizard',
] as const

/**
 * This app's own pages that only the paid editions offer: the Reseller Area, My Plans and an administrator's sign-in as a user. The router test checks this against the routes the Community panel refuses, so a new paid page can't be missed here.
 */
export const PAID_CLIENT_AREA_PATHS = [
  '/reseller-area',
  '/services',
  '/sso-login',
] as const

/** Every address that is a page of the paid editions, with or without a path under it. */
export const PAID_PAGE_PATHS: readonly string[] = [...ADMIN_AREA_PAGE_PATHS, ...PAID_CLIENT_AREA_PATHS]

/** `/timeline/v2` is the timeline: a leading `/` and trailing `/` come off, as the router compares them. */
export function routePath (path: string): string {
  const trimmed = path.length > 1 ? path.replace(/\/+$/, '') : path
  return trimmed.startsWith('/') ? trimmed : `/${trimmed}`
}

function underAny (path: string, pages: readonly string[]): boolean {
  const normalized = routePath(path)
  return pages.some(page => normalized === page || normalized.startsWith(`${page}/`))
}

/** Whether the address is one of the Admin Area's pages ({@see ADMIN_AREA_PAGE_PATHS}), with or without a path under it. */
export function isAdminAreaPagePath (path: string): boolean {
  return underAny(path, ADMIN_AREA_PAGE_PATHS)
}

/** Whether the address is a page of the paid editions ({@see PAID_PAGE_PATHS}), with or without a path under it. */
export function isPaidPagePath (path: string): boolean {
  return underAny(path, PAID_PAGE_PATHS)
}

export interface PaidPageRouteLike extends OfferedAreaRouteLike {
  name?: string | symbol | null
}

/**
 * The Community panel's signed-in user who opens a page of the paid editions: My Projects, with the Upgrade popup over it. The address
 * is a real page of the edition they could upgrade to, so it is answered with the way to get it, not with "Page Not Found". Only where
 * the panel offers the upgrade (`upgrade` in `/home`): a paid edition's Client Area never upsells, and a demo panel has nothing to sell.
 * A guest, an unknown address and a page this panel does offer are left to the other guards. Nothing during the setup.
 */
export function resolvePaidPageUpgrade (
  to: PaidPageRouteLike,
  home: HomeResponse | null | undefined,
): { path: '/', replace: true } | undefined {
  if (!home?.app || home.app.setup_required || !home.user || !showUpgrade(home) || !isPaidPagePath(to.path)) {
    return undefined
  }
  const refused = to.name === 'error'
    || resolveOfferedAreaRedirect(to, home) !== undefined
    || resolveSetupGuardRedirect(to, home, true) !== undefined
  return refused ? { path: '/', replace: true } : undefined
}
