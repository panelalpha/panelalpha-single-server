import { beforeEach, describe, expect, it, vi } from 'vitest'
import { getReportingDomains } from '@/entities/project/instance-reporting.api'
import { useReportDomains } from './use-report-domains'

vi.mock('@/entities/project/instance-reporting.api', () => ({
  getReportingDomains: vi.fn(),
}))

describe('useReportDomains', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('starts on the project\'s own domain, which sends no domain', async () => {
    vi.mocked(getReportingDomains).mockResolvedValue(['example.com', 'shop.example.net'])
    const domains = useReportDomains(() => 7)

    await domains.loadDomains()

    expect(getReportingDomains).toHaveBeenCalledWith(7)
    expect(domains.selected.value).toBe('example.com')
    expect(domains.requestDomain.value).toBeNull()
    expect(domains.showSelect.value).toBe(true)
  })

  it('sends a picked domain and ignores a repeat or a name it does not list', async () => {
    vi.mocked(getReportingDomains).mockResolvedValue(['example.com', 'shop.example.net'])
    const domains = useReportDomains(() => 7)
    await domains.loadDomains()

    expect(domains.pickDomain('shop.example.net')).toBe(true)
    expect(domains.requestDomain.value).toBe('shop.example.net')
    expect(domains.pickDomain('shop.example.net')).toBe(false)
    expect(domains.pickDomain('other.example.org')).toBe(false)
    expect(domains.pickDomain(null)).toBe(false)
    expect(domains.requestDomain.value).toBe('shop.example.net')

    expect(domains.pickDomain('example.com')).toBe(true)
    expect(domains.requestDomain.value).toBeNull()
  })

  it('hides the select with one domain or a list it cannot read', async () => {
    vi.mocked(getReportingDomains).mockResolvedValueOnce(['example.com'])
    const one = useReportDomains(() => 7)
    await one.loadDomains()
    expect(one.showSelect.value).toBe(false)

    vi.mocked(getReportingDomains).mockRejectedValueOnce(new Error('not found'))
    const none = useReportDomains(() => 7)
    await none.loadDomains()
    expect(none.showSelect.value).toBe(false)
    expect(none.selected.value).toBeNull()
    expect(none.requestDomain.value).toBeNull()
    expect(none.pickDomain('example.com')).toBe(false)
  })
})
