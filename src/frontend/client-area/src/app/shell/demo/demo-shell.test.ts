import { describe, expect, it } from 'vitest'
import { demoCopyright, isDemoPanel } from './demo-shell'

describe('demo shell', () => {
  it('is a demo panel when the backend says so or the build is a demo build', () => {
    expect(isDemoPanel({ app: { demo_mode: true } } as never, false)).toBe(true)
    expect(isDemoPanel({ app: {} } as never, true)).toBe(true)
    expect(isDemoPanel({ app: { demo_mode: false } } as never, false)).toBe(false)
    expect(isDemoPanel(null, false)).toBe(false)
  })

  it('runs the copyright to the current year', () => {
    expect(demoCopyright(new Date('2027-03-01T00:00:00Z'))).toBe('© 2021 - 2027 PanelAlpha. All rights reserved.')
  })
})
