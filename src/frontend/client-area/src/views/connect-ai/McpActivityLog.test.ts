import type { McpTokenActivity } from '@/entities/mcp/mcp.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { listTokenActivity, listTokens } from '@/entities/mcp/mcp.api'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { mountKit } from '@/test/mount-kit'
import { LOG_HEADERS } from './mcp-activity-log'
import McpActivityLog from './McpActivityLog.vue'

vi.mock('@/entities/mcp/mcp.api', () => ({
  listTokens: vi.fn(),
  listTokenActivity: vi.fn(),
}))

const width = window.innerWidth

function log (id: number): McpTokenActivity {
  return { id, token_id: 7, token_type: 'mcp_token', token_name: 'Laptop', engine_id: 1, project: null, tool: 'list_sites', status: 'success', error_message: null, duration_ms: 12, created_at: '2026-10-24T10:00:00Z' }
}

function page (data: McpTokenActivity[], total = data.length) {
  return { data, meta: { total, last_page: Math.ceil(total / 10) || 1, current_page: 1, per_page: 10 } }
}

async function mountLog () {
  setActivePinia(createPinia())
  const wrapper = await mountKit(McpActivityLog)
  await flushPromises()
  return { wrapper, alerts: useAlertsStore() }
}

describe('McpActivityLog', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: 1500 })
    vi.mocked(listTokens).mockResolvedValue([
      { id: 7, engine_id: 1, name: 'Laptop', last_used_at: null, revoked_at: null, created_at: '2026-10-01T10:00:00Z' },
      { id: 7, engine_id: 2, name: 'Server', last_used_at: null, revoked_at: null, created_at: '2026-10-02T10:00:00Z' },
    ])
  })

  afterEach(() => {
    Object.defineProperty(window, 'innerWidth', { configurable: true, writable: true, value: width })
  })

  it('lists the calls under a header row on a wide screen', async () => {
    vi.mocked(listTokenActivity).mockResolvedValue(page([log(1), log(2)]))
    const { wrapper } = await mountLog()

    expect(wrapper.findAll('tr.custom-sort td')).toHaveLength(LOG_HEADERS.length)
    expect(wrapper.findAll('tbody tr')).toHaveLength(2)
    expect(wrapper.find('[data-testid="connect-ai-logs-empty"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('alerts a failed read and shows the empty state', async () => {
    vi.mocked(listTokenActivity).mockRejectedValue({ response: { status: 500, data: { message: 'Engine down' } } })
    const { wrapper, alerts } = await mountLog()
    const addAlert = vi.spyOn(alerts, 'addAlert')
    vi.mocked(listTokenActivity).mockRejectedValue({ response: { status: 500, data: { message: 'Engine down' } } })

    wrapper.findComponent({ name: 'VSelect' }).vm.$emit('update:modelValue', '2:7')
    await flushPromises()
    expect(addAlert).toHaveBeenCalledWith({ success: false, errorMessage: 'Engine down' })
    expect(wrapper.find('[data-testid="connect-ai-logs-empty"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('reads another page, and starts over at page 1 of the picked token\'s calls on its Engine', async () => {
    vi.mocked(listTokenActivity).mockResolvedValue(page([log(1)], 25))
    const { wrapper } = await mountLog()

    wrapper.findComponent({ name: 'DataIteratorFooter' }).vm.$emit('update:page', 2)
    await flushPromises()
    expect(listTokenActivity).toHaveBeenLastCalledWith({ page: 2 })

    wrapper.findComponent({ name: 'VSelect' }).vm.$emit('update:modelValue', '2:7')
    await flushPromises()
    expect(listTokenActivity).toHaveBeenLastCalledWith({ page: 1, token_ids: [7], engine_id: 2 })
    expect(listTokenActivity).toHaveBeenCalledTimes(3)
    wrapper.unmount()
  })
})
