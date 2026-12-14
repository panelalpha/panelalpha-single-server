import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import { fetchInstanceThumbnailStatus, refreshInstanceThumbnail } from './instance-thumbnail.api'

vi.mock('@/shared/api/client', () => ({
  api: { get: vi.fn(), post: vi.fn() },
}))

describe('instance-thumbnail.api', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('queues the refresh with a bodyless POST and returns its status', async () => {
    vi.mocked(api.post).mockResolvedValueOnce({ data: { status: 'pending', screenshot_time: 1_700_000_000 } })

    expect(await refreshInstanceThumbnail(5)).toEqual({ status: 'pending', screenshot_time: 1_700_000_000 })
    expect(api.post).toHaveBeenCalledWith('/instances/5/refresh-thumbnail')
  })

  it('reads the status from a GET on the same path, with the failure message', async () => {
    vi.mocked(api.get).mockResolvedValueOnce({ data: { status: 'failed', screenshot_time: 0, message: 'The screenshot is currently unavailable.' } })

    expect(await fetchInstanceThumbnailStatus(5)).toEqual({ status: 'failed', screenshot_time: 0, message: 'The screenshot is currently unavailable.' })
    expect(api.get).toHaveBeenCalledWith('/instances/5/refresh-thumbnail')
  })

  it('reads an answer it does not know as a failure, so the polling ends', async () => {
    vi.mocked(api.get).mockResolvedValueOnce({ data: { success: true } })

    expect(await fetchInstanceThumbnailStatus(5)).toEqual({ status: 'failed', screenshot_time: 0 })
  })

  it('rejects when the request fails, so the caller can show the error', async () => {
    const failure = new Error('network')
    vi.mocked(api.post).mockRejectedValueOnce(failure)

    await expect(refreshInstanceThumbnail(5)).rejects.toBe(failure)
  })
})
