import type { HomeResponse } from '@/shared/session/session.api'
import { isReseller, syncStyleManagerFlag } from '@/shared/session/style-manager-flag'
import { resolveSsoLoginDestination } from './sso-login-redirect'

/** Pending copy on /sso-login: the English default of `message.sso.redirecting`, shown while the translation file is not loaded yet. */
export const SSO_PENDING_TEXT = 'Redirecting... Please wait.'

export type SsoLoginFlowResult = 'navigated' | 'no-user' | 'failed'

type SsoLoginDestination = { path: string, query?: Record<string, string> }

export interface SsoLoginFlowDeps {
  exchange: () => Promise<HomeResponse>
  navigate: (to: SsoLoginDestination) => Promise<unknown>
  /** Whether the tab still shows /sso-login once the navigation has settled. */
  onSsoPage: () => boolean
  /** A full page load of `to`. */
  loadPage: (to: SsoLoginDestination) => void
  storage: Pick<Storage, 'getItem' | 'setItem' | 'removeItem'>
  origin: string
  query: { redirect?: unknown, branding?: unknown }
}

/**
 * Flow after the token exchange: sync the style-manager flag for non-resellers,
 * then navigate once. A missing `user` navigates nowhere ('no-user'); the page shows its error.
 */
export async function runSsoLoginFlow (deps: SsoLoginFlowDeps): Promise<SsoLoginFlowResult> {
  let home: HomeResponse
  try {
    home = await deps.exchange()
  } catch {
    return 'failed'
  }

  if (home.user == null) {
    return 'no-user'
  }

  let destination = resolveSsoLoginDestination(deps.query.redirect)
  if (!isReseller(home.user)) {
    try {
      syncStyleManagerFlag(deps.storage, deps.origin, deps.query.branding)
    } catch {
      // The flag is best-effort (blocked storage, quota): a valid session must still reach its destination.
    }
    // The Style Manager opens from `?branding` on the page it lands on; the stored flag alone only shows its tab.
    if (deps.query.branding) {
      destination = { ...destination, query: { ...destination.query, branding: 'true' } }
    }
  }

  try {
    await deps.navigate(destination)
  } catch {
    // Handled below with any other navigation that did not leave the page.
  }
  if (deps.onSsoPage()) {
    // The session already exists: a full page load reaches the destination instead of "Redirecting..." for good.
    deps.loadPage(destination)
  }
  return 'navigated'
}
