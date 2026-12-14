import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import { activityParams, getApiAccess, getTokenCommandChoice, updateApiAccess } from './api-access.api'

vi.mock('@/shared/api/client', () => ({
  api: { get: vi.fn(), put: vi.fn(), post: vi.fn(), delete: vi.fn() },
}))

describe('api-access.api', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('getApiAccess reads GET /community/api-access and returns the flat body', async () => {
    const body = { mcp: { enabled: true, active_tokens: 0 }, rest: { catalog_available: true, enabled: true, active_tokens: 0 }, catalog: { mcp: [], rest: [] }, rest_base_url: 'https://p.test/api/engine' }
    vi.mocked(api.get).mockResolvedValue({ data: body })

    await expect(getApiAccess()).resolves.toEqual(body)
    expect(api.get).toHaveBeenCalledWith('/community/api-access')
  })

  it('getTokenCommandChoice reads GET /connect-ai/api-access, the address a paid edition serves too', async () => {
    const body = { mcp: { enabled: true, active_tokens: 0 }, rest: { catalog_available: true, enabled: false, active_tokens: 0 }, catalog: { mcp: [], rest: [] }, rest_base_url: 'https://p.test/api' }
    vi.mocked(api.get).mockResolvedValue({ data: body })

    await expect(getTokenCommandChoice()).resolves.toEqual(body)
    expect(api.get).toHaveBeenCalledExactlyOnceWith('/connect-ai/api-access')
  })

  it('updateApiAccess PUTs both switches and never an allowed list', async () => {
    vi.mocked(api.put).mockResolvedValue({ data: {} })

    await updateApiAccess({ rest_enabled: true, mcp_enabled: false, mcp_allowed: null, rest_allowed: ['GET /projects'] } as never)
    expect(api.put).toHaveBeenCalledExactlyOnceWith('/community/api-access', { rest_enabled: true, mcp_enabled: false })
  })

  it('updateApiAccess sends only the fields that change', async () => {
    vi.mocked(api.put).mockResolvedValue({ data: {} })

    await updateApiAccess({ rest_enabled: false })
    expect(api.put).toHaveBeenLastCalledWith('/community/api-access', { rest_enabled: false })

    await updateApiAccess({})
    expect(api.put).toHaveBeenLastCalledWith('/community/api-access', {})

    await updateApiAccess({ mcp_enabled: false })
    expect(api.put).toHaveBeenLastCalledWith('/community/api-access', { mcp_enabled: false })
  })

  it('activityParams leaves an empty id list out', () => {
    expect(activityParams({ page: 3, token_ids: [] })).toEqual({ page: 3 })
  })

  it('activityParams sends the Engine of the token ids, and leaves it out with them', () => {
    expect(activityParams({ page: 1, token_ids: [7], engine_id: 2 })).toEqual({ page: 1, token_ids: [7], engine_id: 2 })
    expect(activityParams({ page: 1, token_ids: [], engine_id: 2 })).toEqual({ page: 1 })
  })
})
