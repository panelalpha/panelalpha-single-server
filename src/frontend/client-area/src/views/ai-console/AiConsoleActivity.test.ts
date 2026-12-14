import type { ActivityCall, ActivityPage } from './ai-console.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import { getActivity, getToolCall } from './ai-console.api'
import AiConsoleActivity from './AiConsoleActivity.vue'

vi.mock('./ai-console.api', () => ({ getActivity: vi.fn(), getToolCall: vi.fn() }))

function call (id: string, overrides: Partial<ActivityCall> = {}): ActivityCall {
  return {
    id,
    message_id: 'm1',
    tool: 'ssh_run',
    arguments: { name: 'shop', command: 'ls' },
    status: 'ok',
    decision: 'not_needed',
    reason: null,
    approval_reason: null,
    has_images: false,
    at: '2026-11-27T10:00:00Z',
    ...overrides,
  }
}

function page (data: ActivityCall[], current = 1, last = 1): ActivityPage {
  return { data, meta: { current_page: current, last_page: last, per_page: 25, total: data.length } }
}

describe('AiConsoleActivity', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    setActivePinia(createPinia())
  })

  it('lists the calls with how each ended and how it was let run', async () => {
    vi.mocked(getActivity).mockResolvedValue(page([
      call('c_wait', { tool: 'project_delete', status: 'pending', decision: 'waiting' }),
      call('c_rejected', { tool: 'file_write', status: 'rejected', decision: 'rejected', reason: 'Use staging' }),
      call('c_auto', { status: 'failed', decision: 'auto_approved' }),
      call('c_old', { tool: 'project_rebuild', decision: null, at: null }),
    ]))
    const wrapper = await mountKit(AiConsoleActivity, { props: { conversationId: 'c1' } })
    await flushPromises()

    expect(getActivity).toHaveBeenCalledWith('c1', { page: 1, search: '' })
    const decisions = wrapper.findAll('[data-testid="ai-console-activity-decision"]').map(node => node.text())
    expect(decisions).toEqual([
      'heading.aiConsole.activity.decision.waiting',
      'heading.aiConsole.activity.decision.rejectedReason',
      'heading.aiConsole.activity.decision.auto_approved',
      '–',
    ])
    expect(wrapper.get('[data-testid="ai-console-activity-row-c_auto"]').text()).toContain('Heading.aiConsole.tool.sshRun.label · shop')
    expect(wrapper.get('[data-testid="ai-console-activity-row-c_auto"] [data-testid="ai-console-activity-status"]').attributes('aria-label'))
      .toBe('heading.aiConsole.activity.status.failed')
    expect(wrapper.get('[data-testid="ai-console-activity-row-c_old"] .ai-activity__time').text()).toBe('–')
  })

  it('opens a call\'s details and reads it whole', async () => {
    vi.mocked(getActivity).mockResolvedValue(page([call('c1')]))
    vi.mocked(getToolCall).mockResolvedValue({
      id: 'c1', tool: 'ssh_run', arguments: { name: 'shop', command: 'ls -la' }, result: 'index.html', result_truncated: false, images: ['/img.png'],
    })
    const wrapper = await mountKit(AiConsoleActivity, { props: { conversationId: 'conv' } })
    await flushPromises()

    await wrapper.get('[data-testid="ai-console-activity-toggle"]').trigger('click')
    await flushPromises()
    expect(getToolCall).toHaveBeenCalledWith('conv', 'm1', 'c1')
    expect(wrapper.get('[data-testid="ai-console-tool-call-result"]').text()).toBe('index.html')
    expect(wrapper.get('[data-testid="ai-console-tool-call-arguments"]').text()).toContain('ls -la')
    expect(wrapper.find('.ai-tool-call-details__images img').attributes('src')).toBe('/img.png')
  })

  it('loads more pages, says when nothing matches and reads again on a refresh', async () => {
    vi.mocked(getActivity).mockResolvedValueOnce(page([call('a')], 1, 2)).mockResolvedValueOnce(page([call('b')], 2, 2))
    const wrapper = await mountKit(AiConsoleActivity, { props: { conversationId: 'c1' } })
    await flushPromises()

    await wrapper.get('[data-testid="ai-console-activity-more"]').trigger('click')
    await flushPromises()
    expect(getActivity).toHaveBeenLastCalledWith('c1', { page: 2, search: '' })
    expect(wrapper.findAll('[data-testid^="ai-console-activity-row-"]')).toHaveLength(2)
    expect(wrapper.find('[data-testid="ai-console-activity-more"]').exists()).toBe(false)

    vi.mocked(getActivity).mockResolvedValue(page([]))
    await wrapper.setProps({ refreshKey: 1 })
    await flushPromises()
    expect(getActivity).toHaveBeenLastCalledWith('c1', { page: 1, search: '' })
    expect(wrapper.get('[data-testid="ai-console-activity-empty"]').text()).toBe('heading.aiConsole.activity.empty')
  })
})
