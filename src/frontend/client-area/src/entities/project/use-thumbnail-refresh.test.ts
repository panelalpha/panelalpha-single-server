import type { ThumbnailRefreshState } from './instance-thumbnail.api'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { effectScope } from 'vue'
import { fetchInstanceThumbnailStatus, refreshInstanceThumbnail } from './instance-thumbnail.api'
import { THUMBNAIL_POLL_ATTEMPTS, THUMBNAIL_POLL_INTERVAL_MS, useThumbnailRefresh } from './use-thumbnail-refresh'

vi.mock('./instance-thumbnail.api', () => ({
  refreshInstanceThumbnail: vi.fn(),
  fetchInstanceThumbnailStatus: vi.fn(),
}))

const pending: ThumbnailRefreshState = { status: 'pending', screenshot_time: 100 }

function inScope () {
  const scope = effectScope()
  const refresh = scope.run(() => useThumbnailRefresh())!
  return { scope, ...refresh }
}

describe('useThumbnailRefresh', () => {
  beforeEach(() => {
    vi.useFakeTimers()
    vi.clearAllMocks()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('polls every 3 s while pending and answers done with the new picture time', async () => {
    vi.mocked(refreshInstanceThumbnail).mockResolvedValueOnce(pending)
    vi.mocked(fetchInstanceThumbnailStatus)
      .mockResolvedValueOnce(pending)
      .mockResolvedValueOnce({ status: 'done', screenshot_time: 200 })
    const { loading, refresh, scope } = inScope()

    const result = refresh(7)
    expect(loading.value).toBe(true)
    await vi.advanceTimersByTimeAsync(THUMBNAIL_POLL_INTERVAL_MS - 1)
    expect(fetchInstanceThumbnailStatus).not.toHaveBeenCalled()
    await vi.advanceTimersByTimeAsync(1)
    expect(fetchInstanceThumbnailStatus).toHaveBeenCalledTimes(1)
    expect(fetchInstanceThumbnailStatus).toHaveBeenCalledWith(7)
    await vi.advanceTimersByTimeAsync(THUMBNAIL_POLL_INTERVAL_MS)

    expect(await result).toEqual({ outcome: 'done', screenshotTime: 200 })
    expect(fetchInstanceThumbnailStatus).toHaveBeenCalledTimes(2)
    expect(loading.value).toBe(false)
    scope.stop()
  })

  it('answers failed with the backend message', async () => {
    vi.mocked(refreshInstanceThumbnail).mockResolvedValueOnce(pending)
    vi.mocked(fetchInstanceThumbnailStatus).mockResolvedValueOnce({ status: 'failed', screenshot_time: 100, message: 'The screenshot is currently unavailable.' })
    const { refresh, scope } = inScope()

    const result = refresh(7)
    await vi.advanceTimersByTimeAsync(THUMBNAIL_POLL_INTERVAL_MS)

    expect(await result).toEqual({ outcome: 'failed', message: 'The screenshot is currently unavailable.' })
    scope.stop()
  })

  it('needs no poll when the refresh already ended', async () => {
    vi.mocked(refreshInstanceThumbnail).mockResolvedValueOnce({ status: 'done', screenshot_time: 300 })
    const { refresh, scope } = inScope()

    expect(await refresh(7)).toEqual({ outcome: 'done', screenshotTime: 300 })
    expect(fetchInstanceThumbnailStatus).not.toHaveBeenCalled()
    scope.stop()
  })

  it('gives up after 3 minutes of polls and says the picture comes later', async () => {
    vi.mocked(refreshInstanceThumbnail).mockResolvedValueOnce(pending)
    vi.mocked(fetchInstanceThumbnailStatus).mockResolvedValue(pending)
    const { loading, refresh, scope } = inScope()

    const result = refresh(7)
    await vi.advanceTimersByTimeAsync(THUMBNAIL_POLL_ATTEMPTS * THUMBNAIL_POLL_INTERVAL_MS)

    expect(await result).toEqual({ outcome: 'later' })
    expect(fetchInstanceThumbnailStatus).toHaveBeenCalledTimes(THUMBNAIL_POLL_ATTEMPTS)
    expect(THUMBNAIL_POLL_ATTEMPTS * THUMBNAIL_POLL_INTERVAL_MS).toBe(180_000)
    expect(loading.value).toBe(false)
    scope.stop()
  })

  it('stops polling when the component goes away', async () => {
    vi.mocked(refreshInstanceThumbnail).mockResolvedValueOnce(pending)
    vi.mocked(fetchInstanceThumbnailStatus).mockResolvedValue(pending)
    const { refresh, scope } = inScope()

    const result = refresh(7)
    await vi.advanceTimersByTimeAsync(THUMBNAIL_POLL_INTERVAL_MS)
    scope.stop()

    expect(await result).toEqual({ outcome: 'stopped' })
    await vi.advanceTimersByTimeAsync(10 * THUMBNAIL_POLL_INTERVAL_MS)
    expect(fetchInstanceThumbnailStatus).toHaveBeenCalledTimes(1)
  })

  it('rejects a failed request so the caller shows its error', async () => {
    const failure = new Error('network')
    vi.mocked(refreshInstanceThumbnail).mockRejectedValueOnce(failure)
    const { loading, refresh, scope } = inScope()

    await expect(refresh(7)).rejects.toBe(failure)
    expect(loading.value).toBe(false)
    scope.stop()
  })
})
