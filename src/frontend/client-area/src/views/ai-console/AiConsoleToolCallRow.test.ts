import type { ToolCallView } from './ai-console-timeline'
import { flushPromises } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import { getToolCall } from './ai-console.api'
import AiConsoleToolCallRow from './AiConsoleToolCallRow.vue'

vi.mock('./ai-console.api', () => ({ getToolCall: vi.fn() }))

function view (overrides: Partial<ToolCallView> = {}): ToolCallView {
  return {
    id: 'call_1',
    tool: 'container_service_logs',
    names: ['container_service_logs'],
    arguments: { name: 'shop' },
    result: 'line 1',
    images: [],
    state: 'done',
    approvalReason: null,
    ...overrides,
  }
}

describe('AiConsoleToolCallRow', () => {
  beforeEach(() => {
    vi.clearAllMocks()
  })

  it('reads the whole result once when the details of a clipped one open', async () => {
    let answer: (value: Awaited<ReturnType<typeof getToolCall>>) => void = () => {}
    vi.mocked(getToolCall).mockReturnValue(new Promise(resolve => {
      answer = resolve
    }))
    const wrapper = await mountKit(AiConsoleToolCallRow, {
      props: { call: view({ resultTruncated: true, source: { conversationId: 'c1', messageId: 'm1' } }) },
    })

    await wrapper.get('[data-testid="ai-console-tool-call-details"]').trigger('click')
    expect(getToolCall).toHaveBeenCalledWith('c1', 'm1', 'call_1')
    expect(wrapper.get('[data-testid="ai-console-tool-call-note"]').text()).toBe('heading.aiConsole.tools.loadingFull')
    answer({ id: 'call_1', tool: 'container_service_logs', result: 'line 1\nline 2 [image:tool-0193a000-0000-7000-8000-000000000001.png]', result_truncated: false, images: [] })
    await flushPromises()

    expect(wrapper.get('[data-testid="ai-console-tool-call-result"]').text()).toBe('line 1\nline 2')
    expect(wrapper.find('[data-testid="ai-console-tool-call-note"]').exists()).toBe(false)

    // Closed and opened again: the whole result is kept.
    await wrapper.get('[data-testid="ai-console-tool-call-details"]').trigger('click')
    await wrapper.get('[data-testid="ai-console-tool-call-details"]').trigger('click')
    expect(getToolCall).toHaveBeenCalledTimes(1)
    wrapper.unmount()
  })

  it('says when the whole result could not be read or is longer than the panel answers', async () => {
    vi.mocked(getToolCall).mockRejectedValueOnce(new Error('offline'))
    vi.mocked(getToolCall).mockResolvedValueOnce({ id: 'call_1', tool: 'file_read', result: 'x'.repeat(10), result_truncated: true, images: [] })
    const wrapper = await mountKit(AiConsoleToolCallRow, {
      props: { call: view({ resultTruncated: true, source: { conversationId: 'c1', messageId: 'm1' } }) },
    })
    const toggle = () => wrapper.get('[data-testid="ai-console-tool-call-details"]').trigger('click')

    await toggle()
    await flushPromises()
    expect(wrapper.get('[data-testid="ai-console-tool-call-note"]').text()).toBe('heading.aiConsole.tools.loadFullFailed')
    expect(wrapper.get('[data-testid="ai-console-tool-call-result"]').text()).toBe('line 1')

    await toggle()
    await toggle()
    await flushPromises()
    expect(wrapper.get('[data-testid="ai-console-tool-call-note"]').text()).toBe('heading.aiConsole.tools.resultCut')
    wrapper.unmount()
  })

  it('reads nothing for a result that came whole, or a live call', async () => {
    const whole = await mountKit(AiConsoleToolCallRow, { props: { call: view({ source: { conversationId: 'c1', messageId: 'm1' } }) } })
    await whole.get('[data-testid="ai-console-tool-call-details"]').trigger('click')
    expect(whole.find('[data-testid="ai-console-tool-call-note"]').exists()).toBe(false)
    whole.unmount()

    const live = await mountKit(AiConsoleToolCallRow, { props: { call: view({ truncated: true }) } })
    await live.get('[data-testid="ai-console-tool-call-details"]').trigger('click')
    expect(live.get('[data-testid="ai-console-tool-call-note"]').text()).toBe('heading.aiConsole.tools.truncated')
    live.unmount()

    expect(getToolCall).not.toHaveBeenCalled()
  })
})
