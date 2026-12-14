import type { HomeResponse } from '@/shared/session/session.api'
import type { LocationQuery, RouteLocationRaw } from 'vue-router'
import { hasResellerAreaAccess } from '@/app/shell/navbar/navbar-rules'
import { capability } from '@/shared/session/capabilities'
import { hasUserRestApiAccess } from '@/shared/session/home-access'

/** The areas only some panels have; every panel's Client Area registers their pages. */
export type OfferedArea = 'reseller-area' | 'admin-area' | 'api-access-rest'

/**
 * Who is offered an area: the capability `/home` sends, and the user's data where the navbar's tab reads it. A guest has no `user`
 * to read the reseller settings from, so the panel's capability decides and the auth guard sends them to sign in.
 */
const AREA_OFFERED: Record<OfferedArea, (home: HomeResponse) => boolean> = {
  'reseller-area': home => home.user ? hasResellerAreaAccess(home) : capability(home, 'reseller_area'),
  // `/sso-login`: an administrator signs in as a user (`sso_login`).
  'admin-area': home => capability(home, 'sso_login'),
  // The REST reference of My Account's API tab (`account_api` and `api_reference`).
  'api-access-rest': home => hasUserRestApiAccess(home),
}

export interface OfferedAreaRouteLike {
  path: string
  query?: LocationQuery
  hash?: string
  matched: ReadonlyArray<{ meta: Record<string, unknown> }>
}

function isOfferedArea (value: unknown): value is OfferedArea {
  return typeof value === 'string' && value in AREA_OFFERED
}

/** The catch-all not-found record under the same path, where an unknown address lands. */
function notFoundLocation (to: OfferedAreaRouteLike): RouteLocationRaw {
  return {
    name: 'error',
    params: { pathMatch: to.path.split('/').filter(segment => segment !== '') },
    query: to.query,
    hash: to.hash,
    replace: true,
  }
}

/** Where a page of an area the panel does not offer leads: My Projects for a signed-in user, else the not-found page; nothing while `/home` is unknown. */
export function resolveOfferedAreaRedirect (
  to: OfferedAreaRouteLike,
  home: HomeResponse | null | undefined,
): RouteLocationRaw | undefined {
  const areas = to.matched
    .map(record => record.meta.offeredArea)
    .filter(isOfferedArea)

  if (areas.length === 0 || !home?.app) {
    return undefined
  }

  if (areas.some(area => AREA_OFFERED[area](home))) {
    return undefined
  }
  // A signed-in user's bookmark of the Reseller Area on a panel (or an account) without it goes to the projects, not the not-found
  // page: the address is a real page of other panels, and nothing is missing.
  if (areas.includes('reseller-area') && home.user) {
    return { path: '/', replace: true }
  }
  // Every other area too (the REST reference, `/sso-login`): the edition does not have it, and its Client Area says nothing about that (the
  // product rule). On the Community panel as well: the address is a real page of the other editions, not a mistyped one, so it leads
  // where `/logs` or `/configuration` do. A guest keeps the not-found page.
  if (home.user) {
    return { path: '/', replace: true }
  }

  return notFoundLocation(to)
}
