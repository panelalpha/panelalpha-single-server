import { describe, expect, it } from 'vitest'
import { buildInstanceKeys, showsVisitors, visitorsColumnShown } from './instance-keys'

const row = (measured: boolean) => ({ info: { visitors: { measured } } })

describe('instance-keys: the Visitors column', () => {
  it('shows when one listed project has a visitors count', () => {
    expect(visitorsColumnShown([row(false), row(true)])).toBe(true)
  })

  it('hides while no listed project has one (the Engine measures visitors per domain only)', () => {
    expect(visitorsColumnShown([row(false), row(false)])).toBe(false)
    expect(visitorsColumnShown([])).toBe(false)
  })

  it('marks the header and lets the cells follow it', () => {
    expect(buildInstanceKeys(false, false).find(key => key.value === 'visitors')?.isShowed).toBe(false)
    expect(showsVisitors(buildInstanceKeys(false, false))).toBe(false)
    expect(showsVisitors(buildInstanceKeys(false, true))).toBe(true)
    // Without the flag the column shows, as before.
    expect(showsVisitors(buildInstanceKeys(false))).toBe(true)
  })
})
