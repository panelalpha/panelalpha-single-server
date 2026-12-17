import type SelectDropdown from '@/shared/ui/form/SelectDropdown.vue'
import type { InstanceResource } from '@/entities/project/instance-resource'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { getBandwidthReport, getReportingDomains, getVisitorsReport } from '@/entities/project/instance-reporting.api'
import { mountKit } from '@/test/mount-kit'
import GeneralView from './GeneralView.vue'

vi.mock('@/entities/project/instance-reporting.api', () => ({
  getBandwidthReport: vi.fn(),
  getReportingDomains: vi.fn(),
  getVisitorsReport: vi.fn(),
}))

// jsdom has no SVG layout, so ApexCharts cannot render here; the chart options are tested in `analytics.test.ts`.
vi.mock('@/shared/ui/charts/ApexChart.vue', () => ({ default: { render: () => null } }))

const INSTANCE_ID = 7

function instance (viewReports = true) {
  return {
    id: INSTANCE_ID,
    hasInstallationDetails: () => false,
    hasGitSource: () => false,
    hasFilesSource: () => false,
    hasViewReportsPrivilege: () => viewReports,
  } as unknown as InstanceResource
}

// `fetching` keeps the grid on its skeletons, so only the analytics part of the page is under test.
async function mountGeneral (viewReports = true) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = await mountKit(GeneralView, { props: { instance: instance(viewReports), fetching: true }, global: { plugins: [pinia] } })
  await flushPromises()
  return wrapper
}

function domainSelect (wrapper: Awaited<ReturnType<typeof mountGeneral>>) {
  return wrapper.findComponent<typeof SelectDropdown>('[data-testid="report-domain-select"]')
}

function periodSelect (wrapper: Awaited<ReturnType<typeof mountGeneral>>) {
  return wrapper.findComponent<typeof SelectDropdown>('[data-testid="report-period-select"]')
}

describe('GeneralView analytics domain', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    vi.mocked(getVisitorsReport).mockResolvedValue({})
    vi.mocked(getBandwidthReport).mockResolvedValue({})
    vi.mocked(getReportingDomains).mockResolvedValue(['example.com'])
  })

  it('hides the domain select when the project has one domain and asks for the project\'s own reports', async () => {
    const wrapper = await mountGeneral()

    expect(domainSelect(wrapper).exists()).toBe(false)
    expect(periodSelect(wrapper).exists()).toBe(true)
    expect(getVisitorsReport).toHaveBeenCalledWith(INSTANCE_ID, 'last-week', null)
    expect(getBandwidthReport).toHaveBeenCalledWith(INSTANCE_ID, 'last-week', null)
    wrapper.unmount()
  })

  it('asks for no domains and no reports without the reports privilege', async () => {
    const wrapper = await mountGeneral(false)

    expect(getReportingDomains).not.toHaveBeenCalled()
    expect(getVisitorsReport).not.toHaveBeenCalled()
    expect(domainSelect(wrapper).exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows the domains of a project with several and reports on the picked one', async () => {
    vi.mocked(getReportingDomains).mockResolvedValue(['example.com', 'shop.example.net'])
    const wrapper = await mountGeneral()

    expect(domainSelect(wrapper).props('items')).toEqual([
      { text: 'example.com', value: 'example.com' },
      { text: 'shop.example.net', value: 'shop.example.net' },
    ])
    expect(domainSelect(wrapper).props('modelValue')).toBe('example.com')
    vi.mocked(getVisitorsReport).mockClear()
    vi.mocked(getBandwidthReport).mockClear()

    domainSelect(wrapper).vm.$emit('update:modelValue', 'shop.example.net')
    domainSelect(wrapper).vm.$emit('update:modelValue', 'shop.example.net')
    await flushPromises()

    expect(getVisitorsReport).toHaveBeenCalledTimes(1)
    expect(getVisitorsReport).toHaveBeenCalledWith(INSTANCE_ID, 'last-week', 'shop.example.net')
    expect(getBandwidthReport).toHaveBeenCalledTimes(1)
    expect(getBandwidthReport).toHaveBeenCalledWith(INSTANCE_ID, 'last-week', 'shop.example.net')

    periodSelect(wrapper).vm.$emit('update:modelValue', 'last-year')
    await flushPromises()
    expect(getBandwidthReport).toHaveBeenLastCalledWith(INSTANCE_ID, 'last-year', 'shop.example.net')
    wrapper.unmount()
  })
})
