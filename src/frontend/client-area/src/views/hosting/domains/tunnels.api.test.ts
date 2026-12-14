import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import { createTunnel, deleteTunnel, listTunnels } from './tunnels.api'

vi.mock('@/shared/api/client', () => ({ api: { delete: vi.fn(), get: vi.fn(), post: vi.fn(), put: vi.fn() } }))

const tunnel = { hostname: 'shop.panelalpha.online', provider: 'panelalpha', purpose: 'default', valid_until: null }

describe('tunnels.api', () => {
  beforeEach(() => {
    vi.mocked(api.get).mockReset()
    vi.mocked(api.post).mockReset()
    vi.mocked(api.delete).mockReset()
  })

  it('lists the tunnels of the domain from data.data or from a bare list', async () => {
    vi.mocked(api.get).mockResolvedValueOnce({ data: { data: [tunnel] } })
    await expect(listTunnels(9, 'a.test')).resolves.toEqual([tunnel])
    expect(api.get).toHaveBeenCalledWith('/instances/9/domains/a.test/tunnels')

    vi.mocked(api.get).mockResolvedValueOnce({ data: [tunnel] })
    await expect(listTunnels(9, 'a.test')).resolves.toEqual([tunnel])

    vi.mocked(api.get).mockResolvedValueOnce({ data: {} })
    await expect(listTunnels(9, 'a.test')).resolves.toEqual([])
  })

  it('posts the new address to the same path', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: {} })
    const body = { provider: 'panelalpha', purpose: 'default', ttl_minutes: 1440 } as const

    await createTunnel(9, 'a.test', body)

    expect(api.post).toHaveBeenCalledWith('/instances/9/domains/a.test/tunnels', body)
  })

  it('deletes one hostname', async () => {
    vi.mocked(api.delete).mockResolvedValue({ data: {} })

    await deleteTunnel(9, 'a.test', 'shop.panelalpha.online')

    expect(api.delete).toHaveBeenCalledWith('/instances/9/domains/a.test/tunnels/shop.panelalpha.online')
  })
})
