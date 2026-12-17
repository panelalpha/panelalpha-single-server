import type { OnboardingService } from './onboarding-service'
import type { OnboardingSource } from './onboarding-steps'
import { clearControlPanelUpgradeToken } from '@/shared/session/control-panel-upgrade-token'
import { redirectStorageKey } from '@/shared/session/login-storage-keys'
import { hasLimitReached } from './onboarding-service'

export type AfterLoginRedirect = 'new-site' | 'new-import' | 'control-panel-upgrade'

export type AfterLoginResult = AfterLoginRedirect

export interface AfterLoginDeps {
  /** `window.location.origin`: the `-redirect` and `-token` keys are prefixed with it. */
  origin: string
  /** `null` when the browser blocks storage; the handler then does nothing. */
  storage: Pick<Storage, 'getItem' | 'removeItem'> | null
  services: readonly OnboardingService[]
  /** Sent before the flow picks its step. */
  startInstallation: () => void
  /** 0 = Create, 1 = Import. */
  creationTypeSelected: (creationType: 0 | 1, options?: { source?: OnboardingSource }) => void
  /** The sync progress for `control-panel-upgrade`. */
  startSync: () => void
}

/**
 * The `after-login` listener. A `-redirect` key left by the register or
 * quick-register page opens the onboarding on its path: a new site or an import only while an active service still has room,
 * the control-panel upgrade's sync always (it brings an existing hosting account in and creates no project; the account may fill
 * the plan's last slot, or the client may have no service yet when the administrator adds the account). The key is removed on
 * every path, also when the storage throws. Returns the redirect that was acted on, or null.
 *
 * Without a `-redirect` key (null or empty) nothing opens: a sign-in never starts a project on its own. The legacy forced install (an active
 * service with `force_install` and no instance opened Create, which on a plan that asks nothing created a project with a generated domain) is
 * gone; a client without projects sees the empty state and creates the first one through the create flow.
 */
export function handleAfterLogin (deps: AfterLoginDeps): AfterLoginResult | null {
  const { storage } = deps
  if (!storage) {
    return null
  }

  const redirectKey = redirectStorageKey(deps.origin)
  try {
    const redirect = storage.getItem(redirectKey)
    if (!redirect) {
      return null
    }

    if (!isAfterLoginRedirect(redirect) || (redirect !== 'control-panel-upgrade' && hasLimitReached(deps.services))) {
      return null
    }

    if (redirect === 'new-site') {
      deps.startInstallation()
      deps.creationTypeSelected(0, { source: 'after-login' })
    } else if (redirect === 'new-import') {
      deps.startInstallation()
      deps.creationTypeSelected(1)
    } else {
      deps.startInstallation()
      // The token of the upgrade lives in `sessionStorage`; the hand-over is done, so it goes now (also a legacy `localStorage` copy).
      clearControlPanelUpgradeToken({ legacy: deps.storage, origin: deps.origin })
      deps.startSync()
    }
    return redirect
  } finally {
    storage.removeItem(redirectKey)
  }
}

const AFTER_LOGIN_REDIRECTS = new Set<string>(['new-site', 'new-import', 'control-panel-upgrade'])

function isAfterLoginRedirect (value: string | null): value is AfterLoginRedirect {
  return value !== null && AFTER_LOGIN_REDIRECTS.has(value)
}
