import type { AlertPayload } from '@/shared/alerts/alerts.store'
import type { Translate } from '@/shared/i18n/translate'
import type { HomeUser } from '@/shared/session/session.api'
import { ref } from 'vue'
import { fetchTwoFactorRecoveryCodes } from '@/shared/session/session.api'
import { responseMessage, responseStatus } from './account-modals'
import {
  confirmTwoFactorAuthentication,
  disableTwoFactorAuthentication,
  enableTwoFactorAuthentication,
  fetchTwoFactorQrCode,
  fetchTwoFactorSecretKey,
} from './account.api'

export interface TwoFactorAlerts {
  alert: (payload: AlertPayload) => void
  t: Translate
}

export interface TwoFactorFlowDeps extends TwoFactorAlerts {
  /** Refetches `/home` and refills the form and the switch. */
  reload: () => Promise<void>
  patchUser: (patch: Partial<HomeUser>) => void
  /** A Connect-created admin who never saw the password. */
  passwordGenerated: () => boolean
  /** Opens the set-password modal. */
  onPasswordRequired: () => void
}

/** The enable chain: POST enable, then the QR code, then the secret key. Rejects with the first failing call's error. */
export async function fetchTwoFactorSetup (): Promise<{ svg: string, secretKey: string }> {
  await enableTwoFactorAuthentication()
  const { svg } = await fetchTwoFactorQrCode()
  const { secretKey } = await fetchTwoFactorSecretKey()
  return { svg, secretKey }
}

/**
 * Outcome of `activateTwoFactor`. `confirmed` is false only while the code is rejected (the account still has no 2FA); `codes` stays null when
 * the recovery codes could not be loaded, which leaves 2FA switched on without a recovery code the user has seen.
 */
export interface TwoFactorActivation {
  confirmed: boolean
  codes: string[] | null
}

/**
  * Confirm the code, then load the recovery codes. Resolves with the outcome (step 2 when the codes
  * arrived), after the error alert of a failure. `onChanged` is true once the code was confirmed, false on a failure.
 */
export async function activateTwoFactor (
  code: string,
  { alert, t }: TwoFactorAlerts,
  onChanged: (changed: boolean) => void,
): Promise<TwoFactorActivation> {
  try {
    await confirmTwoFactorAuthentication(code)
  } catch {
    alert({ success: false, errorMessage: t('notification.account.2fa.error') })
    onChanged(false)
    return { confirmed: false, codes: null }
  }

  try {
    const recoveryCodes = await fetchTwoFactorRecoveryCodes()
    alert({ success: true, successMessage: t('notification.account.2fa.success') })
    onChanged(true)
    return { confirmed: true, codes: recoveryCodes }
  } catch (error) {
    alert({ success: false, errorMessage: responseMessage(error) })
    onChanged(false)
    return { confirmed: true, codes: null }
  }
}

/**
 * Resolves true after the success alert, false after an error alert. A 423 (the panel wants the password first) calls
 * `onPasswordRequired` instead of alerting, when given.
 */
export async function deactivateTwoFactor ({ alert, t }: TwoFactorAlerts, onPasswordRequired?: () => void): Promise<boolean> {
  try {
    await disableTwoFactorAuthentication()
  } catch (error) {
    if (onPasswordRequired && responseStatus(error) === 423) {
      onPasswordRequired()
      return false
    }
    alert({ success: false, errorMessage: responseMessage(error) })
    return false
  }
  alert({ success: true, successMessage: t('notification.account.disable2fa.success') })
  return true
}

/** The screen half of the 2FA flow: switch state, the two dialogs and their close rules. */
export function useTwoFactorFlow (deps: TwoFactorFlowDeps) {
  const enabled = ref(false)
  const loading = ref(false)
  const isOpenTwoFactorAuthModal = ref(false)
  const isOpenTwoFactorDisableConfirmationModal = ref(false)
  // The `password.confirm` prompt: the panel's 2FA routes answer 423 until the session has confirmed the password.
  const isOpenPasswordConfirmModal = ref(false)
  const codeQr = ref('')
  const secretKey = ref('')
  // In legacy this flag is set by the modal's `enable-2fa` emit and never reset.
  let faChanged = false
  // `AppDialog` clears the v-model before it emits `close` (Esc, a click outside), so the open flag cannot tell a closed
  // dialog from one the shell just closed: these do, and go back to false when the dialog opens.
  let authDialogClosed = true
  let disableDialogClosed = true
  // The password prompt was opened by the disable, so a confirmed password disables instead of running the enable chain.
  let disableAfterPassword = false

  async function enableTwoFactorAuth (): Promise<void> {
    loading.value = true
    try {
      const setup = await fetchTwoFactorSetup()
      codeQr.value = setup.svg
      secretKey.value = setup.secretKey
      authDialogClosed = false
      isOpenTwoFactorAuthModal.value = true
    } catch (error) {
      // 423 means the 2FA routes want a password: the set-password modal for a generated one, else the password prompt
      // that retries this chain once the panel confirmed it (the API's own text says "sign in again", which it no longer has to).
      if (responseStatus(error) === 423) {
        if (deps.passwordGenerated()) {
          deps.alert({ success: false, errorMessage: deps.t('notification.account.2fa.setPasswordFirst') })
          deps.onPasswordRequired()
        } else {
          isOpenPasswordConfirmModal.value = true
        }
      } else {
        deps.alert({ success: false, errorMessage: responseMessage(error) })
      }
    } finally {
      // Legacy leaves `loading` true after an error (the switch stays stuck); resetting it is a deviation.
      loading.value = false
    }
  }

  /** The prompt was cancelled (or closed): the switch stays as it was before the click. */
  function closePasswordConfirmModal (): void {
    isOpenPasswordConfirmModal.value = false
    disableAfterPassword = false
  }

  /**
   * The password is confirmed for the panel's window: the disable that asked for it is sent again, else the enable
   * chain runs again and opens the QR/secret dialog.
   */
  async function onPasswordConfirmed (): Promise<void> {
    isOpenPasswordConfirmModal.value = false
    if (disableAfterPassword) {
      disableAfterPassword = false
      if (await deactivateTwoFactor(deps)) {
        enabled.value = false
        deps.patchUser({ two_factor_auth_enabled: false })
        await reloadAndSync()
      }
      return
    }
    await enableTwoFactorAuth()
  }

  /**
   * The disable answered 423: the confirmation closes and the password is asked for (the set-password modal for a
   * generated one), as for the enable.
   */
  function requirePasswordToDisable (): void {
    disableDialogClosed = true
    isOpenTwoFactorDisableConfirmationModal.value = false
    if (deps.passwordGenerated()) {
      deps.alert({ success: false, errorMessage: deps.t('notification.account.2fa.setPasswordFirst') })
      deps.onPasswordRequired()
      return
    }
    disableAfterPassword = true
    isOpenPasswordConfirmModal.value = true
  }

  function toggleTwoFactorAuth (): void {
    if (enabled.value) {
      disableDialogClosed = false
      isOpenTwoFactorDisableConfirmationModal.value = true
    } else {
      void enableTwoFactorAuth()
    }
  }

  /** The account has 2FA from the confirmed code on: the switch says so before the reload answers. */
  function change2fa (changed: boolean): void {
    faChanged = changed
    if (changed) {
      enabled.value = true
    }
  }

  async function reloadAndSync (): Promise<void> {
    try {
      await deps.reload()
      deps.patchUser({ two_factor_auth_enabled: enabled.value })
    } catch {
      // Legacy lets a failed reload reject unhandled; the screen keeps what it shows.
    }
  }

  /** X, Back, "Back to My Account", and (deviation) outside click and Esc. */
  async function closeTwoFactorAuthModal (): Promise<void> {
    if (authDialogClosed) {
      return
    }
    authDialogClosed = true
    if (!faChanged) {
      enabled.value = false
    }
    isOpenTwoFactorAuthModal.value = false
    await reloadAndSync()
  }

  async function closeTwoFactorAuthConfirmDisableModal (): Promise<void> {
    if (disableDialogClosed) {
      return
    }
    disableDialogClosed = true
    isOpenTwoFactorDisableConfirmationModal.value = false
    await reloadAndSync()
  }

  /** Disable confirmed: the cached user turns OFF at once, then both buttons' shared close runs (close + reload). */
  async function onTwoFactorDisabled (): Promise<void> {
    enabled.value = false
    deps.patchUser({ two_factor_auth_enabled: false })
    await closeTwoFactorAuthConfirmDisableModal()
  }

  return {
    enabled,
    loading,
    isOpenTwoFactorAuthModal,
    isOpenTwoFactorDisableConfirmationModal,
    isOpenPasswordConfirmModal,
    codeQr,
    secretKey,
    enableTwoFactorAuth,
    toggleTwoFactorAuth,
    change2fa,
    closeTwoFactorAuthModal,
    closeTwoFactorAuthConfirmDisableModal,
    closePasswordConfirmModal,
    onPasswordConfirmed,
    onTwoFactorDisabled,
    requirePasswordToDisable,
  }
}
