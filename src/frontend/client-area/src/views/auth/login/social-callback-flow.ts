import type { SocialCallbackDestination } from './social-callback-redirect'
import type { HomeResponse } from '@/shared/session/session.api'
import {
  resolveSocialCallbackDestination,
  resolveSocialCallbackFailure,
} from './social-callback-redirect'

export type SocialCallbackFlowDeps = {
  provider: string
  socialLogin: (provider: string) => Promise<HomeResponse>
  /** Fires on success only, before the redirect. */
  emitAfterLogin: () => void
  navigate: (destination: SocialCallbackDestination) => unknown
}

/**
 * socialLogin → after-login (success only) → success destination / failure destination. Navigation happens exactly
 * once; its own errors are swallowed and never trigger a second navigation.
 *
 * The callback's query (the provider's `code` and `state`) goes only to this panel's own API, never to a
 * `reseller_domain` named in `?state`: `state` comes from the link, so anyone could have the browser carry the
 * code to a host of theirs, and the panel never puts that field in its `state`.
 */
export async function runSocialCallback (deps: SocialCallbackFlowDeps): Promise<void> {
  let destination: SocialCallbackDestination
  let loggedIn = false
  try {
    const data = await deps.socialLogin(deps.provider)
    destination = resolveSocialCallbackDestination(data)
    loggedIn = true
  } catch (error) {
    destination = resolveSocialCallbackFailure(error)
  }

  if (loggedIn) {
    deps.emitAfterLogin()
  }

  try {
    await deps.navigate(destination)
  } catch {
    // Navigation failure must not cause a second navigation.
  }
}
