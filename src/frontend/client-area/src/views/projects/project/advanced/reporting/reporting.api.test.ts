import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import { updateReportProviderTag } from './reporting.api'

vi.mock('@/shared/api/client', () => ({
  api: { put: vi.fn() },
}))

describe('reporting.api', () => {
  beforeEach(() => {
    vi.mocked(api.put).mockReset()
  })

  it('puts the tag switch as { report_provider_tag_disabled } on the legacy path', async () => {
    vi.mocked(api.put).mockResolvedValue({ data: { data: { report_provider_tag_disabled: true } } })

    await updateReportProviderTag(7, true)

    expect(api.put).toHaveBeenCalledWith('/instances/7/reporting/tag', { report_provider_tag_disabled: true })
  })

  it('rejects with the request error', async () => {
    vi.mocked(api.put).mockRejectedValue(new Error('403'))

    await expect(updateReportProviderTag(7, false)).rejects.toThrow('403')
  })
})
