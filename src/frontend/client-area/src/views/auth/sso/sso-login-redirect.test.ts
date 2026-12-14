import { describe, expect, it } from 'vitest'
import { resolveSsoLoginDestination } from './sso-login-redirect'

describe('resolveSsoLoginDestination', () => {
  it('keeps a safe internal redirect with its query', () => {
    expect(resolveSsoLoginDestination('/instances/5?tab=x')).toEqual({
      path: '/instances/5',
      query: { tab: 'x' },
    })
  })

  it('falls back for unsafe redirects', () => {
    const unsafe = [
      '//evil.com',
      'https://evil.com',
      'javascript:alert(1)',
      String.raw`/\evil.com`,
      '/\t/evil.com',
      '/..//',
    ]
    for (const bad of unsafe) {
      expect(resolveSsoLoginDestination(bad)).toEqual({ path: '/projects' })
    }
  })

  it('falls back to /projects in every edition when redirect is missing or empty', () => {
    expect(resolveSsoLoginDestination(undefined)).toEqual({ path: '/projects' })
    expect(resolveSsoLoginDestination(null)).toEqual({ path: '/projects' })
    expect(resolveSsoLoginDestination('')).toEqual({ path: '/projects' })
  })

  it('uses the first element of an array query', () => {
    expect(resolveSsoLoginDestination(['/my-account', '/other'])).toEqual({ path: '/my-account' })
  })
})
