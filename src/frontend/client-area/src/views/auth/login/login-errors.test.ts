import { describe, expect, it } from 'vitest'
import { lockoutSeconds, loginSubmitErrors, twoFactorErrors } from './login-errors'

function responseError (status: number, data: unknown) {
  return { response: { status, data } }
}

describe('loginSubmitErrors', () => {
  it('uses the message for 429 and strips only the first dot', () => {
    expect(loginSubmitErrors(responseError(429, { message: 'Too many. Try in 5.5 seconds.' }))).toEqual([
      'Too many Try in 5.5 seconds.',
    ])
  })

  it('flattens the error bag and strips only the first dot of each message', () => {
    const error = responseError(422, { errors: { email: ['Bad. creds.'], password: ['Wrong.'] } })
    expect(loginSubmitErrors(error)).toEqual(['Bad creds.', 'Wrong'])
  })

  it('falls back to getErrorMessages when the bag yields no list', () => {
    expect(loginSubmitErrors(responseError(422, { errors: { email: 'Bad.' } }))).toEqual(['Bad.'])
  })

  it('falls back to the generic message without a response', () => {
    expect(loginSubmitErrors(new Error('x'))).toEqual(['Something went wrong. Please try again.'])
  })
})

describe('twoFactorErrors', () => {
  it('uses errors.code for codes up to 6 chars', () => {
    const error = responseError(422, { errors: { code: ['Invalid. code.'] } })
    expect(twoFactorErrors(error, '123456')).toEqual(['Invalid code.'])
  })

  it('uses errors.recovery_code for longer codes', () => {
    const error = responseError(422, { errors: { recovery_code: ['Bad. recovery.'], code: ['no'] } })
    expect(twoFactorErrors(error, 'abcdefg-hijkl')).toEqual(['Bad recovery.'])
  })

  it('uses the message for 429', () => {
    expect(twoFactorErrors(responseError(429, { message: 'Slow. down.' }), '123')).toEqual(['Slow down.'])
  })
})

describe('lockoutSeconds', () => {
  function throttled (status: number, retryAfter: unknown) {
    return { response: { status, headers: { 'retry-after': retryAfter }, data: { message: 'Too Many Attempts.' } } }
  }

  it('reads the Retry-After seconds of a 429', () => {
    expect(lockoutSeconds(throttled(429, '45'))).toBe(45)
    expect(lockoutSeconds(throttled(429, 45))).toBe(45)
    expect(lockoutSeconds(throttled(429, ' 7 '))).toBe(7)
  })

  it('is null for a 429 without a usable wait', () => {
    expect(lockoutSeconds({ response: { status: 429, data: { message: 'Too Many Attempts.' } } })).toBeNull()
    expect(lockoutSeconds(throttled(429, 'abc'))).toBeNull()
    expect(lockoutSeconds(throttled(429, '0'))).toBeNull()
    expect(lockoutSeconds(throttled(429, '-5'))).toBeNull()
    expect(lockoutSeconds(throttled(429, '1.5'))).toBeNull()
    expect(lockoutSeconds(throttled(429, 'Wed, 21 Oct 2026 07:28:00 GMT'))).toBeNull()
  })

  it('is null for any other answer', () => {
    expect(lockoutSeconds(throttled(422, '45'))).toBeNull()
    expect(lockoutSeconds(new Error('network'))).toBeNull()
    expect(lockoutSeconds(null)).toBeNull()
  })
})
