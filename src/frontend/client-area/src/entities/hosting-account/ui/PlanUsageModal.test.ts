import type { UsageService } from '@/entities/hosting-account/hosting-account.types'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { h, nextTick } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import * as hostingApi from '@/entities/hosting-account/plan-usage.api'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import PlanUsageModal from './PlanUsageModal.vue'

vi.mock('@/entities/hosting-account/plan-usage.api', () => ({
  getServerAccountUsage: vi.fn(),
}))

const GB = 1024 ** 3
const MB = 1024 ** 2

function usageResponse (supported: Record<string, boolean> = {}, data: Record<string, { usage: number, maximum: number | null }> = {}) {
  return {
    data: {
      disk_usage: { usage: 1.5 * GB, maximum: 5 * GB },
      bandwidth: { usage: 2 * GB, maximum: null },
      ftp_accounts: { usage: 1, maximum: 10 },
      mysql_databases: { usage: 2, maximum: 20 },
      email_accounts: { usage: 4, maximum: 50 },
      email_storage: { usage: 600 * MB, maximum: GB },
      ...data,
    },
    supported_metrics: { bandwidth: true, ftp_accounts: true, mysql_databases: true, email_accounts: true, email_storage: true, ...supported },
  }
}

const allPrivileges = ['hosting.manage_ftp', 'hosting.manage_mysql', 'hosting.manage_email']

function service (overrides: Partial<UsageService> = {}): UsageService {
  return {
    id: 1,
    plan_settings: {},
    privileges: allPrivileges,
    email_server_enabled: true,
    plan_upgrade_link: 'https://billing.example.com/upgrade',
    server_accounts: [{ id: 11, domain: 'example.com', diagnostic_mode: false }],
    ...overrides,
  }
}

async function mountModal (hostingService = service(), pages = ['containers', 'email-addresses', 'email-forwarders'], props: Record<string, unknown> = {}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  useSessionStore().hydrateHome({ app: {}, user: { hosting: { pages } } } as never)
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: { render: () => h('div') } },
      { path: '/hosting/email-addresses', component: { render: () => h('div') } },
    ],
  })
  await router.push('/')
  await router.isReady()
  const wrapper = await mountKit(PlanUsageModal, {
    props: { service: hostingService, title: 'Business Plan', openService: true, ...props },
    global: { plugins: [pinia, router] },
  })
  await flushPromises()
  return { wrapper, router, alerts: useAlertsStore() }
}

type Wrapper = Awaited<ReturnType<typeof mountModal>>['wrapper']

function rowNames (wrapper: Wrapper) {
  return wrapper.findAll('.plan-usage-modal__limit[data-testid]')
    .map(row => row.attributes('data-testid')!.replace('plan-usage-row-', ''))
}

function tileNames (wrapper: Wrapper) {
  return wrapper.findAll('.plan-usage-modal__tile[data-testid]')
    .map(tile => tile.attributes('data-testid')!.replace('plan-usage-tile-', ''))
}

describe('PlanUsageModal', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    vi.mocked(hostingApi.getServerAccountUsage).mockResolvedValue(usageResponse())
  })

  it('is titled with the plan and names the single hosting account under it, without a selector', async () => {
    const { wrapper } = await mountModal()

    expect(wrapper.get('[data-testid="plan-usage-title"]').text()).toBe('Business Plan')
    expect(wrapper.get('[data-testid="plan-usage-domain"]').text()).toBe('example.com')
    expect(wrapper.find('[data-testid="plan-usage-account-selector"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('heading.hosting.summary.planCard.title')
  })

  it('fetches the first hosting account once and shows disk and e-mail storage as tiles, every other limit once', async () => {
    const { wrapper } = await mountModal()

    expect(hostingApi.getServerAccountUsage).toHaveBeenCalledTimes(1)
    expect(hostingApi.getServerAccountUsage).toHaveBeenCalledWith(11)
    expect(tileNames(wrapper)).toEqual(['disk', 'email'])
    expect(rowNames(wrapper)).toEqual(['bandwidth', 'ftp', 'mysql', 'email'])
    expect(wrapper.get('[data-testid="plan-usage-tile-disk-used"]').text()).toMatch(/1\.5 GB\s*\/\s*5 GB/)
    expect(wrapper.get('[data-testid="plan-usage-tile-disk"]').text()).toContain('30%')
    expect(wrapper.get('[data-testid="plan-usage-tile-email"]').text()).toContain('heading.hosting.summary.planCard.usage.email_storage')
    expect(wrapper.get('[data-testid="plan-usage-tile-email-used"]').text()).toMatch(/600 MB\s*\/\s*1 GB/)
  })

  it('shows the project\'s RAM and CPU limits with their use before the disk when the server sends them', async () => {
    vi.mocked(hostingApi.getServerAccountUsage).mockResolvedValue({
      ...usageResponse({ email_storage: false }),
      resources: {
        usage: { cpu_percent: 150, memory_bytes: 6 * GB, memory_limit_bytes: null, sampled_at: '2026-12-08T10:00:00Z' },
        disk: null,
        limits: { memory_limit: 8192, cpu_limit: 2, disk_space_limit: 5120, inodes_limit: -1, device_read_bps: -1, device_write_bps: -1 },
        ceilings: { memory_limit: null, cpu_limit: null, disk_space_limit: null, inodes_limit: null, device_read_bps: null, device_write_bps: null },
      },
    })
    const { wrapper } = await mountModal()

    expect(tileNames(wrapper)).toEqual(['ram', 'cpu', 'disk'])
    expect(wrapper.get('[data-testid="plan-usage-tile-ram"]').text()).toContain('heading.instance.advanced.projectUsage.card.ram')
    expect(wrapper.get('[data-testid="plan-usage-tile-ram-used"]').text()).toMatch(/6 GB\s*\/\s*8 GB/)
    expect(wrapper.get('[data-testid="plan-usage-tile-ram"]').text()).toContain('75%')
    expect(wrapper.get('[data-testid="plan-usage-tile-cpu-used"]').text()).toMatch(/1\.5 cores\s*\/\s*2 cores/)
    expect(wrapper.get('[data-testid="plan-usage-tile-cpu"]').text()).toContain('75%')
    expect(rowNames(wrapper)).toEqual(['bandwidth', 'ftp', 'mysql', 'email'])
  })

  it('shows a dash for the use of a container limit without a recent sample, and infinity for no limit', async () => {
    vi.mocked(hostingApi.getServerAccountUsage).mockResolvedValue({
      ...usageResponse(),
      resources: {
        usage: null,
        disk: null,
        limits: { memory_limit: 8192, cpu_limit: -1, disk_space_limit: null, inodes_limit: null, device_read_bps: null, device_write_bps: null },
        ceilings: { memory_limit: null, cpu_limit: null, disk_space_limit: null, inodes_limit: null, device_read_bps: null, device_write_bps: null },
      },
    })
    const { wrapper } = await mountModal()

    expect(wrapper.get('[data-testid="plan-usage-tile-ram-used"]').text()).toMatch(/-\s*\/\s*8 GB/)
    expect(wrapper.get('[data-testid="plan-usage-tile-ram"]').text()).not.toContain('%')
    expect(wrapper.get('[data-testid="plan-usage-tile-cpu"]').find('[data-testid="plan-usage-infinite"]').exists()).toBe(true)
  })

  it('has no container tiles when the server sends no project resources', async () => {
    vi.mocked(hostingApi.getServerAccountUsage).mockResolvedValue({ ...usageResponse(), resources: null })
    const { wrapper } = await mountModal()

    expect(tileNames(wrapper)).toEqual(['disk', 'email'])
  })

  it('keeps the e-mail account count as a row, not a tile, when storage is not supported', async () => {
    vi.mocked(hostingApi.getServerAccountUsage).mockResolvedValue(usageResponse({ email_storage: false }))
    const { wrapper } = await mountModal()

    expect(tileNames(wrapper)).toEqual(['disk'])
    expect(rowNames(wrapper)).toEqual(['bandwidth', 'ftp', 'mysql', 'email'])
  })

  it('leaves out the limits whose metric is not supported', async () => {
    vi.mocked(hostingApi.getServerAccountUsage).mockResolvedValue(usageResponse({ ftp_accounts: false, email_accounts: false }))
    const { wrapper } = await mountModal()

    expect(rowNames(wrapper)).toEqual(['bandwidth', 'mysql'])
  })

  it('shows a limit only with its privilege on the service, bandwidth always', async () => {
    const { wrapper } = await mountModal(service({ privileges: ['hosting.manage_email'] }))

    expect(rowNames(wrapper)).toEqual(['bandwidth', 'email'])
  })

  it('shows used / limit, with the infinity icon for no limit', async () => {
    const { wrapper } = await mountModal()

    const bandwidth = wrapper.get('[data-testid="plan-usage-row-bandwidth-value"]')
    expect(bandwidth.text()).toContain('2 GB')
    expect(bandwidth.find('[data-testid="plan-usage-infinite"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="plan-usage-row-ftp-value"]').text()).toMatch(/1\s*\/\s*10/)
  })

  it('fills each bar by its share of the limit and colours it by level', async () => {
    vi.mocked(hostingApi.getServerAccountUsage).mockResolvedValue(usageResponse({}, {
      ftp_accounts: { usage: 9, maximum: 10 },
      mysql_databases: { usage: 20, maximum: 20 },
    }))
    const { wrapper } = await mountModal()

    const bar = (name: string) => wrapper.getComponent(`[data-testid="plan-usage-row-${name}-bar"]`)
    expect(bar('email').props('modelValue')).toBe(8)
    expect(bar('email').props('color')).toBe('success')
    expect(bar('ftp').props('color')).toBe('warning')
    expect(bar('mysql').props('modelValue')).toBe(100)
    expect(bar('mysql').props('color')).toBe('error')
    expect(bar('bandwidth').props('modelValue')).toBe(0)
    expect(wrapper.get('[data-testid="plan-usage-row-mysql-value"] b').classes()).toContain('text-error')
    expect(wrapper.get('[data-testid="plan-usage-row-ftp-value"] b').classes()).toContain('text-warning')
  })

  it('reads a zero limit as nothing left: 0 % with nothing used, 100 % with anything used', async () => {
    vi.mocked(hostingApi.getServerAccountUsage).mockResolvedValue(usageResponse({}, {
      ftp_accounts: { usage: 0, maximum: 0 },
      mysql_databases: { usage: 1, maximum: 0 },
    }))
    const { wrapper } = await mountModal()

    const bar = (name: string) => wrapper.getComponent(`[data-testid="plan-usage-row-${name}-bar"]`)
    expect(bar('ftp').props('modelValue')).toBe(0)
    expect(bar('ftp').props('color')).toBe('success')
    expect(bar('mysql').props('modelValue')).toBe(100)
    expect(bar('mysql').props('color')).toBe('error')
  })

  it('links the e-mail accounts to E-mail Addresses, opening the frame on this service', async () => {
    const { wrapper, router } = await mountModal()

    expect(wrapper.find('[data-testid="plan-usage-row-ftp-manage"]').exists()).toBe(false)
    await wrapper.get('[data-testid="plan-usage-row-email-manage"]').trigger('click')
    await flushPromises()

    expect(router.currentRoute.value.path).toBe('/hosting/email-addresses')
    expect(router.options.history.state).toMatchObject({ instance: { service_id: 1 } })
  })

  it('has no e-mail link when the panel does not offer the E-mail Addresses page', async () => {
    const { wrapper } = await mountModal(service(), ['containers'])

    expect(wrapper.find('[data-testid="plan-usage-row-email"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="plan-usage-row-email-manage"]').exists()).toBe(false)
  })

  it('offers the upgrade link of the plan in the footer, next to Close', async () => {
    const { wrapper } = await mountModal()

    expect(wrapper.get('[data-testid="plan-usage-upgrade"]').attributes('href')).toBe('https://billing.example.com/upgrade?paupgradeserviceid=1')
    expect(wrapper.get('[data-testid="plan-usage-close"]').text()).toBe('button.close')
  })

  it('has no upgrade link without one on the plan', async () => {
    const { wrapper } = await mountModal(service({ plan_upgrade_link: null }))

    expect(wrapper.find('[data-testid="plan-usage-upgrade"]').exists()).toBe(false)
  })

  it.each(['plan-usage-x', 'plan-usage-close'])('asks to close from %s', async testid => {
    const { wrapper } = await mountModal()

    await wrapper.get(`[data-testid="${testid}"]`).trigger('click')

    expect(wrapper.emitted('close')).toHaveLength(1)
  })

  it('loads nothing for an account in diagnostic mode: the alert, and the same message in the body', async () => {
    const { wrapper, alerts } = await mountModal(service({ server_accounts: [{ id: 11, domain: 'example.com', diagnostic_mode: true }] }))

    expect(hostingApi.getServerAccountUsage).not.toHaveBeenCalled()
    expect(wrapper.get('[data-testid="plan-usage-diagnostic"]').text()).toContain('message.hostingAccountInDiagnosticMode')
    expect(wrapper.find('[data-testid="plan-usage-card"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="plan-usage-skeleton"]').exists()).toBe(false)
    expect(alerts.activeAlerts.map(alert => alert.errorMessage)).toEqual(['message.hostingAccountInDiagnosticMode'])
  })

  it('shows the skeleton until the usage arrives', async () => {
    vi.mocked(hostingApi.getServerAccountUsage).mockReturnValue(new Promise(() => {}))
    const { wrapper } = await mountModal()

    expect(wrapper.find('[data-testid="plan-usage-skeleton"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="plan-usage-card"]').exists()).toBe(false)
  })

  it('raises an alert and shows the error in the body when the first load fails', async () => {
    vi.mocked(hostingApi.getServerAccountUsage).mockRejectedValue({ response: { status: 500, data: { message: 'Server Error' } } })
    const { wrapper, alerts } = await mountModal()

    expect(alerts.activeAlerts.map(alert => alert.errorMessage)).toEqual(['Server Error'])
    expect(wrapper.get('[data-testid="plan-usage-error"]').text()).toContain('Server Error')
    expect(wrapper.find('[data-testid="plan-usage-skeleton"]').exists()).toBe(false)
  })

  it('keeps the last usage when a later load fails', async () => {
    const accounts = [{ id: 11, domain: 'a.test' }, { id: 12, domain: 'b.test' }]
    vi.mocked(hostingApi.getServerAccountUsage).mockImplementation(async id => {
      if (id === 12) {
        throw { response: { status: 500, data: { message: 'Server Error' } } }
      }
      return usageResponse()
    })
    const { wrapper } = await mountModal(service({ server_accounts: accounts }))

    wrapper.getComponent('[data-testid="plan-usage-account-selector"]').vm.$emit('update:modelValue', accounts[1])
    await flushPromises()

    expect(wrapper.find('[data-testid="plan-usage-error"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="plan-usage-card"]').exists()).toBe(true)
  })

  it('switches between several hosting accounts in the header and re-fetches', async () => {
    vi.mocked(hostingApi.getServerAccountUsage).mockImplementation(async id => usageResponse(id === 12 ? { ftp_accounts: false } : {}))
    const accounts = [{ id: 11, domain: 'a.test' }, { id: 12, domain: 'b.test' }]
    const { wrapper } = await mountModal(service({ server_accounts: accounts }))
    expect(wrapper.find('[data-testid="plan-usage-domain"]').exists()).toBe(false)

    wrapper.getComponent('[data-testid="plan-usage-account-selector"]').vm.$emit('update:modelValue', accounts[1])
    await flushPromises()

    expect(hostingApi.getServerAccountUsage).toHaveBeenCalledTimes(2)
    expect(hostingApi.getServerAccountUsage).toHaveBeenLastCalledWith(12)
    expect(rowNames(wrapper)).toEqual(['bandwidth', 'mysql', 'email'])
  })

  it('re-fetches for the first account of a newly given service', async () => {
    const { wrapper } = await mountModal()

    await wrapper.setProps({ service: service({ id: 2, server_accounts: [{ id: 21, domain: 'other.test' }] }) })
    await nextTick()
    await flushPromises()

    expect(hostingApi.getServerAccountUsage).toHaveBeenLastCalledWith(21)
    expect(wrapper.get('[data-testid="plan-usage-domain"]').text()).toBe('other.test')
  })
})
