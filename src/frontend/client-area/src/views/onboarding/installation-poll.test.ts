import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  INSTALLATION_POLL_CONNECTED_GRACE_MS,
  INSTALLATION_POLL_INTERVAL_MS,
  INSTALLATION_POLL_MAX_MS,
  installationOutcome,
  startInstallationPoll,
} from './installation-poll'

describe('installationOutcome', () => {
  it('reads the final state of the installation and nothing else', () => {
    expect(installationOutcome({ async_status: { installation: 'finished' } })).toBe('finished')
    expect(installationOutcome({ async_status: { installation: 'failed' } })).toBe('failed')
    expect(installationOutcome({ async_status: { installation: 'in_progress' } })).toBeNull()
    expect(installationOutcome({ async_status: { installation: 'pending' } })).toBeNull()
    expect(installationOutcome({ async_status: null })).toBeNull()
    expect(installationOutcome({})).toBeNull()
    expect(installationOutcome(null)).toBeNull()
  })
})

describe('startInstallationPoll', () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  function deps (patch: Partial<Parameters<typeof startInstallationPoll>[1]> = {}) {
    return {
      readInstance: vi.fn(async () => ({ id: 7, async_status: { installation: 'in_progress' } }) as Record<string, unknown>),
      realtimeConnected: vi.fn(() => false),
      stillWaiting: vi.fn(() => true),
      onOutcome: vi.fn(),
      ...patch,
    }
  }

  it('ends the progress once the project reports its installation finished', async () => {
    const d = deps()
    d.readInstance
      .mockResolvedValueOnce({ id: 7, async_status: { installation: 'in_progress' } })
      .mockResolvedValueOnce({ id: 7, async_status: { installation: 'finished' }, domain: 'shop.pl' })
    startInstallationPoll(7, d)

    await vi.advanceTimersByTimeAsync(INSTALLATION_POLL_INTERVAL_MS)
    expect(d.onOutcome).not.toHaveBeenCalled()
    await vi.advanceTimersByTimeAsync(INSTALLATION_POLL_INTERVAL_MS)

    expect(d.readInstance).toHaveBeenCalledWith(7)
    expect(d.onOutcome).toHaveBeenCalledWith(false, { id: 7, async_status: { installation: 'finished' }, domain: 'shop.pl' })
    await vi.advanceTimersByTimeAsync(INSTALLATION_POLL_INTERVAL_MS * 3)
    expect(d.readInstance).toHaveBeenCalledTimes(2)
  })

  it('reports a failed installation as a failure', async () => {
    const d = deps({ readInstance: vi.fn(async () => ({ id: 7, async_status: { installation: 'failed' } })) })
    startInstallationPoll(7, d)

    await vi.advanceTimersByTimeAsync(INSTALLATION_POLL_INTERVAL_MS)

    expect(d.onOutcome).toHaveBeenCalledWith(true, { id: 7, async_status: { installation: 'failed' } })
  })

  it('keeps going after a failed read', async () => {
    const d = deps()
    d.readInstance
      .mockRejectedValueOnce(new Error('offline'))
      .mockResolvedValueOnce({ id: 7, async_status: { installation: 'finished' } })
    startInstallationPoll(7, d)

    await vi.advanceTimersByTimeAsync(INSTALLATION_POLL_INTERVAL_MS * 2)

    expect(d.onOutcome).toHaveBeenCalledWith(false, { id: 7, async_status: { installation: 'finished' } })
  })

  it('does not read the project while the websocket is connected, until the grace period ran out', async () => {
    const d = deps({ realtimeConnected: vi.fn(() => true) })
    startInstallationPoll(7, d)

    await vi.advanceTimersByTimeAsync(INSTALLATION_POLL_CONNECTED_GRACE_MS - INSTALLATION_POLL_INTERVAL_MS)
    expect(d.readInstance).not.toHaveBeenCalled()

    await vi.advanceTimersByTimeAsync(INSTALLATION_POLL_INTERVAL_MS * 2)
    expect(d.readInstance).toHaveBeenCalled()
  })

  it('stops when the progress no longer waits, and when stopped', async () => {
    const waiting = deps({ stillWaiting: vi.fn(() => false) })
    startInstallationPoll(7, waiting)
    await vi.advanceTimersByTimeAsync(INSTALLATION_POLL_INTERVAL_MS * 3)
    expect(waiting.readInstance).not.toHaveBeenCalled()

    const stopped = deps()
    startInstallationPoll(7, stopped).stop()
    await vi.advanceTimersByTimeAsync(INSTALLATION_POLL_INTERVAL_MS * 3)
    expect(stopped.readInstance).not.toHaveBeenCalled()
  })

  it('gives up after the maximum time', async () => {
    const d = deps()
    startInstallationPoll(7, d)

    await vi.advanceTimersByTimeAsync(INSTALLATION_POLL_MAX_MS + INSTALLATION_POLL_INTERVAL_MS * 4)
    const reads = d.readInstance.mock.calls.length
    await vi.advanceTimersByTimeAsync(INSTALLATION_POLL_INTERVAL_MS * 10)

    expect(d.readInstance.mock.calls.length).toBe(reads)
    expect(reads).toBeLessThanOrEqual(INSTALLATION_POLL_MAX_MS / INSTALLATION_POLL_INTERVAL_MS)
  })
})
