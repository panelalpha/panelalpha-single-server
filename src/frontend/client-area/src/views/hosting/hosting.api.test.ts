import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { clearAllCachedGet } from '@/shared/api/cached-get'
import { api } from '@/shared/api/client'
import { getEmailDomains } from './hosting.api'

vi.mock('@/shared/api/client', () => ({
  api: {
    get: vi.fn(),
  },
  apiBaseUrl: () => '/api',
}))

describe('hosting.api (legacy Api.cached(0))', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(new Date('2026-10-08T12:00:00Z'))
    vi.clearAllMocks()
    clearAllCachedGet()
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('getEmailDomains fetches again on the next second (0 TTL) and returns the body', async () => {
    const body = { data: [{ id: 1 }], meta: { is_email_dns_records_showed: true } }
    vi.mocked(api.get).mockResolvedValue({ data: body })

    await expect(getEmailDomains(7)).resolves.toEqual(body)

    vi.setSystemTime(new Date('2026-10-08T12:00:01Z'))
    await getEmailDomains(7)
    expect(api.get).toHaveBeenCalledTimes(2)
    expect(api.get).toHaveBeenCalledWith('/services/7/email/domains', undefined)
  })
})
