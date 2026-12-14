import { describe, expect, it, vi } from 'vitest'
import { onSessionCleared, renewSessionSignal, runSessionClearedHandlers, sessionSignal } from './session-reset'

describe('session-reset', () => {
  it('runs every registered handler on each call', () => {
    const first = vi.fn()
    const second = vi.fn()
    onSessionCleared(first)
    onSessionCleared(second)

    runSessionClearedHandlers()
    runSessionClearedHandlers()

    expect(first).toHaveBeenCalledTimes(2)
    expect(second).toHaveBeenCalledTimes(2)
  })

  it('keeps one entry when the same handler is registered twice', () => {
    const handler = vi.fn()
    onSessionCleared(handler)
    onSessionCleared(handler)

    runSessionClearedHandlers()

    expect(handler).toHaveBeenCalledTimes(1)
  })

  it('aborts the session signal on a clear and keeps it aborted until the next sign-in', () => {
    renewSessionSignal()
    const signal = sessionSignal()
    expect(signal.aborted).toBe(false)

    runSessionClearedHandlers()
    expect(signal.aborted).toBe(true)
    expect(sessionSignal().aborted).toBe(true)

    renewSessionSignal()
    expect(sessionSignal().aborted).toBe(false)
    expect(sessionSignal()).not.toBe(signal)
  })

  it('keeps the live signal when a sign-in renews it while signed in', () => {
    renewSessionSignal()
    const signal = sessionSignal()

    renewSessionSignal()

    expect(sessionSignal()).toBe(signal)
  })
})
