import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import { getBlobDownload } from './blob-download'

vi.mock('@/shared/api/client', () => ({
  api: {
    get: vi.fn(),
  },
}))

describe('getBlobDownload', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('asks for a Blob with the params and gives the file back without JSON text', async () => {
    const blob = new Blob(['-- dump'], { type: 'application/sql' })
    vi.mocked(api.get).mockResolvedValue({ data: blob, headers: { 'content-type': 'application/octet-stream' } } as never)

    const result = await getBlobDownload('/file-manager/download/7', { disk: 'local', path: 'a.sql' })

    expect(api.get).toHaveBeenCalledWith('/file-manager/download/7', { params: { disk: 'local', path: 'a.sql' }, responseType: 'blob' })
    expect(result.blob).toBe(blob)
    expect(result.jsonText).toBeNull()
  })

  it('reads the body text out of a JSON answer', async () => {
    const body = '{"result":{"status":"danger","message":"Not found"}}'
    vi.mocked(api.get).mockResolvedValue({ data: new Blob([body]), headers: { 'content-type': 'application/json; charset=utf-8' } } as never)

    const result = await getBlobDownload('/file-manager/download/7', { disk: 'local', path: 'a.sql' })

    expect(result.jsonText).toBe(body)
  })
})
