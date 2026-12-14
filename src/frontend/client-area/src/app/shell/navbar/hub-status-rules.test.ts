import type { HomeResponse } from '@/shared/session/session.api'
import type { HubStatus } from '@/entities/hub/hub.api'
import { describe, expect, it } from 'vitest'
import { DEMO_CAPABILITIES, editionApp } from '@/shared/session/capabilities.fixtures'
import { hubClockSkew, hubPillOffered, hubPillState } from './hub-status-rules'

const home = (app: Record<string, unknown>) => ({ app, user: { email: 'a@b.c' } }) as unknown as HomeResponse
const status = (paired: boolean): HubStatus => ({ paired })
const base = { status: null, homePaired: undefined, fetching: false, failed: false }

describe('hubPillOffered', () => {
  it('is on for Community only (hub_pairing), off for demo and the paid editions', () => {
    expect(hubPillOffered(home(editionApp('single-server-community')))).toBe(true)
    expect(hubPillOffered(home({ edition: 'single-server-community', capabilities: DEMO_CAPABILITIES }))).toBe(false)
    expect(hubPillOffered(home(editionApp('single-server-pro')))).toBe(false)
    expect(hubPillOffered(home(editionApp('multi-server-business')))).toBe(false)
    expect(hubPillOffered(null)).toBe(false)
  })
})

describe('hubPillState', () => {
  it('is error when the last fetch failed and no fetch ever answered, even with /home data', () => {
    expect(hubPillState({ ...base, failed: true })).toBe('error')
    expect(hubPillState({ ...base, failed: true, homePaired: true })).toBe('error')
  })

  it('keeps a known state when a refetch fails: /home first, else the last fetched status', () => {
    expect(hubPillState({ ...base, failed: true, status: status(true), homePaired: true })).toBe('connected')
    expect(hubPillState({ ...base, failed: true, status: status(true), homePaired: false })).toBe('off')
    expect(hubPillState({ ...base, failed: true, status: status(false) })).toBe('off')
    expect(hubPillState({ ...base, failed: true, status: status(true), fetching: true })).toBe('connected')
  })

  it('is loading during the first fetch, or when nothing says whether Hub is paired', () => {
    expect(hubPillState({ ...base, fetching: true, homePaired: true })).toBe('loading')
    expect(hubPillState(base)).toBe('loading')
  })

  it('is connected or off from the fetched status', () => {
    expect(hubPillState({ ...base, status: status(true) })).toBe('connected')
    expect(hubPillState({ ...base, status: status(false) })).toBe('off')
    expect(hubPillState({ ...base, status: status(false), fetching: true })).toBe('off')
  })

  it('falls back to /home app.hub_paired without a status', () => {
    expect(hubPillState({ ...base, homePaired: true })).toBe('connected')
    expect(hubPillState({ ...base, homePaired: false })).toBe('off')
  })

  it('prefers the fetched status over /home', () => {
    expect(hubPillState({ ...base, status: status(false), homePaired: true })).toBe('off')
  })
})

describe('hubClockSkew', () => {
  const skewed = (clock_skew_seconds: number | null | undefined, paired = true): HubStatus => ({ paired, clock_skew_seconds })

  it('is null while the Hub accepts the server, or when it is not paired', () => {
    expect(hubClockSkew(null)).toBeNull()
    expect(hubClockSkew(skewed(null))).toBeNull()
    expect(hubClockSkew(skewed(undefined))).toBeNull()
    expect(hubClockSkew(skewed(259_200, false))).toBeNull()
  })

  it('names the largest whole unit and the direction', () => {
    expect(hubClockSkew(skewed(259_200))).toEqual({ amount: 3, unit: 'days', ahead: true })
    expect(hubClockSkew(skewed(-7300))).toEqual({ amount: 2, unit: 'hours', ahead: false })
    expect(hubClockSkew(skewed(-600))).toEqual({ amount: 10, unit: 'minutes', ahead: false })
    expect(hubClockSkew(skewed(20))).toEqual({ amount: 1, unit: 'minutes', ahead: true })
  })
})
