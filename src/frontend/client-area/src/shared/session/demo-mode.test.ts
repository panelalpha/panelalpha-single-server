import { describe, expect, it } from 'vitest'
import {
  DEMO_EMAIL,
  DEMO_PASSWORD,
  findLoginErrorMessageKey,
  getDemoCredentials,
  isDemoMode,
} from './demo-mode'

describe('isDemoMode / getDemoCredentials', () => {
  it('is true only when VITE_DEMO_MODE is the string true', () => {
    expect(isDemoMode({ VITE_DEMO_MODE: 'true' })).toBe(true)
    expect(isDemoMode({ VITE_DEMO_MODE: 'false' })).toBe(false)
    expect(isDemoMode({ VITE_DEMO_MODE: '1' })).toBe(false)
    expect(isDemoMode({})).toBe(false)
  })

  it('returns legacy hardcoded demo credentials', () => {
    expect(getDemoCredentials()).toEqual({
      email: DEMO_EMAIL,
      password: DEMO_PASSWORD,
    })
    expect(DEMO_EMAIL).toBe('demo@panelalpha.com')
    expect(DEMO_PASSWORD).toBe('Password123')
  })
})

describe('findLoginErrorMessageKey', () => {
  it('detects a flag even when its value is empty', () => {
    const key = 'heading.loginPage.message.accountAlreadyExists'
    expect(findLoginErrorMessageKey({ account_already_exists: '' })).toBe(key)
    expect(findLoginErrorMessageKey({ account_already_exists: '1' })).toBe(key)
    expect(findLoginErrorMessageKey({ account_already_exists: null })).toBe(key)
  })

  it.each([
    ['account_already_exists', 'heading.loginPage.message.accountAlreadyExists'],
    ['registration_closed', 'heading.loginPage.message.registrationClosed'],
    ['no_email', 'heading.loginPage.message.noEmail'],
    ['two_factor_enabled', 'heading.loginPage.message.twoFactorEnabled'],
    ['sso_link_invalid', 'heading.loginPage.message.ssoLinkInvalid'],
  ])('maps the %s flag to its translation key', (flag, key) => {
    expect(findLoginErrorMessageKey({ [flag]: 'true' })).toBe(key)
    expect(findLoginErrorMessageKey({ [flag]: '' })).toBe(key)
  })

  it('is undefined when no known flag is present', () => {
    expect(findLoginErrorMessageKey({})).toBeUndefined()
    expect(findLoginErrorMessageKey({ email: 'a@b.c', other: 'true' })).toBeUndefined()
  })
})
