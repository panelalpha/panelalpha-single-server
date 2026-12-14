import { describe, expect, it } from 'vitest'
import { isLiveTunnelsRefusal, tokenFieldErrors } from './cloudflare-token'

function refusal (status: number, errors?: Record<string, unknown>) {
  return { isAxiosError: true, response: { status, data: { message: 'x', errors } } }
}

describe('cloudflare-token', () => {
  it('reads the messages of a 422 on value', () => {
    expect(tokenFieldErrors(refusal(422, { value: ['The token is not valid.'] }))).toEqual(['The token is not valid.'])
    expect(tokenFieldErrors(refusal(422, { value: 'One message' }))).toEqual(['One message'])
  })

  it('gives no field message for another status, another field or a plain error', () => {
    expect(tokenFieldErrors(refusal(500, { value: ['x'] }))).toEqual([])
    expect(tokenFieldErrors(refusal(422, { key: ['x'] }))).toEqual([])
    expect(tokenFieldErrors(new Error('network'))).toEqual([])
  })

  it('knows the refusal because of live Cloudflare tunnels: a 422 on key', () => {
    expect(isLiveTunnelsRefusal(refusal(422, { key: ['Project still has Cloudflare tunnel hostname(s).'] }))).toBe(true)
    expect(isLiveTunnelsRefusal(refusal(422, { value: ['x'] }))).toBe(false)
    expect(isLiveTunnelsRefusal(refusal(503))).toBe(false)
    expect(isLiveTunnelsRefusal(new Error('network'))).toBe(false)
  })
})
