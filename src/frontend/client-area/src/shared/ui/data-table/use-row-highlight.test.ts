import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope } from 'vue'
import { ROW_HIGHLIGHT_MS, useRowHighlight } from './use-row-highlight'

describe('useRowHighlight', () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('marks the row and clears it after the highlight time', () => {
    const scope = effectScope()
    const { highlighted, highlight } = scope.run(() => useRowHighlight(''))!
    highlight('example.com')
    expect(highlighted.value).toBe('example.com')
    vi.advanceTimersByTime(ROW_HIGHLIGHT_MS - 1)
    expect(highlighted.value).toBe('example.com')
    vi.advanceTimersByTime(1)
    expect(highlighted.value).toBe('')
    scope.stop()
  })

  it('restarts the time on a second save', () => {
    const scope = effectScope()
    const { highlighted, highlight } = scope.run(() => useRowHighlight<string | null>(null))!
    highlight('a')
    vi.advanceTimersByTime(600)
    highlight('b')
    vi.advanceTimersByTime(600)
    expect(highlighted.value).toBe('b')
    vi.advanceTimersByTime(400)
    expect(highlighted.value).toBeNull()
    scope.stop()
  })

  it('stops the timer with its scope', () => {
    const scope = effectScope()
    const { highlighted, highlight } = scope.run(() => useRowHighlight(''))!
    highlight('a')
    scope.stop()
    vi.advanceTimersByTime(ROW_HIGHLIGHT_MS)
    expect(highlighted.value).toBe('a')
  })
})
