import { describe, expect, it } from 'vitest'
import { FAB_SCROLL_THRESHOLD, fabHiddenAfterScroll } from './floating-button'

describe('fabHiddenAfterScroll (pitest13-120 F5)', () => {
  it('hides while the page scrolls down and shows on the way up', () => {
    expect(fabHiddenAfterScroll(0, 200, false)).toBe(true)
    expect(fabHiddenAfterScroll(400, 300, true)).toBe(false)
  })

  it('always shows at the top of the page', () => {
    expect(fabHiddenAfterScroll(200, FAB_SCROLL_THRESHOLD, true)).toBe(false)
    expect(fabHiddenAfterScroll(200, 0, true)).toBe(false)
  })

  it('keeps its state for a move under the threshold', () => {
    expect(fabHiddenAfterScroll(300, 303, true)).toBe(true)
    expect(fabHiddenAfterScroll(300, 297, false)).toBe(false)
  })
})
