import type { HomeResponse } from '@/shared/session/session.api'
import { capability } from '@/shared/session/capabilities'

export interface UnknownAddressRouteLike {
  name?: string | symbol | null
}

/**
 * Any other address the router caught, on a paid panel, for a signed-in user: My Projects, silently (the product rule: the Client
 * Area of a paid edition has no bare "Page Not Found", e.g. at `/support`, `/notifications`, `/account`, ...). The panel's
 * own pages are `panel-page-guard.ts`'s; this one takes what is left: an old bookmark, a guessed address, a project id that is no number.
 *
 * 1.x showed its not-found page for an unknown address in every edition (`client-area` router, `path: '/*'`); the Community panel keeps it,
 * and so does a guest anywhere (no `user` in `/home`): the sign-in page is not the answer to a mistyped address.
 */
export function resolveUnknownAddressRedirect (
  to: UnknownAddressRouteLike,
  home: HomeResponse | null | undefined,
): { path: '/', replace: true } | undefined {
  if (to.name !== 'error' || !home?.app || !home.user) {
    return undefined
  }
  return capability(home, 'admin_managed') ? { path: '/', replace: true } : undefined
}
