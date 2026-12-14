import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import { listContainerMetrics } from './project-metrics.api'

vi.mock('@/shared/api/client', () => ({ api: { delete: vi.fn(), get: vi.fn(), post: vi.fn(), put: vi.fn() } }))

const metric = { name: 'shop-app-1', service: 'app', cpu_percent: 12.5, memory_bytes: 1024, memory_limit_bytes: 4096 }

describe('project-metrics.api', () => {
  beforeEach(() => {
    vi.mocked(api.get).mockReset()
  })

  it('reads the container list from data.data or from a bare list', async () => {
    vi.mocked(api.get).mockResolvedValueOnce({ data: { data: [metric] } })
    await expect(listContainerMetrics(9)).resolves.toEqual([metric])
    expect(api.get).toHaveBeenCalledWith('/instances/9/containers/metrics')

    vi.mocked(api.get).mockResolvedValueOnce({ data: [metric] })
    await expect(listContainerMetrics(9)).resolves.toEqual([metric])

    vi.mocked(api.get).mockResolvedValueOnce({ data: {} })
    await expect(listContainerMetrics(9)).resolves.toEqual([])
  })
})
