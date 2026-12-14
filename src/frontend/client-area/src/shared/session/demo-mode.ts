/** Replaces legacy VUE_APP_DEMO_MODE / Vuex demoMode for login autofill. */
export const DEMO_EMAIL = 'demo@panelalpha.com'
export const DEMO_PASSWORD = 'Password123'

export function isDemoMode (
  env: { VITE_DEMO_MODE?: string } = import.meta.env,
): boolean {
  return env.VITE_DEMO_MODE === 'true'
}

export function getDemoCredentials (): { email: string, password: string } {
  return { email: DEMO_EMAIL, password: DEMO_PASSWORD }
}

/** Login query flag (set by the social callback redirect and `/sso-login`) → translation key of the banner. */
export const LOGIN_ERROR_FLAG_MESSAGES: Record<string, string> = {
  account_already_exists: 'heading.loginPage.message.accountAlreadyExists',
  registration_closed: 'heading.loginPage.message.registrationClosed',
  no_email: 'heading.loginPage.message.noEmail',
  two_factor_enabled: 'heading.loginPage.message.twoFactorEnabled',
  // `/sso-login` opened without its token (a copied or cut link): `SsoLoginView` sends the visitor here.
  sso_link_invalid: 'heading.loginPage.message.ssoLinkInvalid',
}

/** Translation key of the first known error flag in the query (its value may be empty), or undefined when there is none. */
export function findLoginErrorMessageKey (
  query: Record<string, unknown> | { [key: string]: unknown },
): string | undefined {
  const flag = Object.keys(LOGIN_ERROR_FLAG_MESSAGES)
    .find(key => Object.prototype.hasOwnProperty.call(query, key))
  return flag === undefined ? undefined : LOGIN_ERROR_FLAG_MESSAGES[flag]
}
