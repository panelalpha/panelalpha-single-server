import type { ConversationSummary } from './ai-console.api'
import { flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { mountKit } from '@/test/mount-kit'
import AiConsoleHistory from './AiConsoleHistory.vue'

const NOW = new Date('2026-11-25T12:00:00Z')

function row (id: string, title: string, updated: string, status: ConversationSummary['status'] = 'idle'): ConversationSummary {
  return { id, title, status, created_at: updated, updated_at: updated }
}

const rows = [
  row('a', 'Bean There Coffee Shop Website', '2026-11-25T10:00:00Z', 'awaiting_approval'),
  row('b', 'Healthy Sites Check', '2026-11-25T09:00:00Z', 'running'),
  row('c', 'Old domain move', '2026-10-01T09:00:00Z', 'failed'),
]

async function mountHistory (props: Record<string, unknown>) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/ai-console/:id?', component: { template: '<div />' } }] })
  await router.push('/ai-console')
  return mountKit(AiConsoleHistory, { props, global: { plugins: [router] } })
}

describe('AiConsoleHistory', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(NOW)
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('groups the conversations by date with their status marks and marks the open one', async () => {
    const wrapper = await mountHistory({ conversations: rows, activeId: 'a', loading: false })

    const groups = wrapper.findAll('.ai-history__group-title').map(title => title.text())
    expect(groups).toEqual(['heading.aiConsole.groups.today', 'heading.aiConsole.groups.older'])
    expect(wrapper.get('[data-testid="ai-console-row-a"]').classes()).toContain('ai-history__row--active')
    expect(wrapper.get('[data-testid="ai-console-row-a"] .ai-history__dot--awaiting_approval').exists()).toBe(true)
    expect(wrapper.get('[data-testid="ai-console-row-b"] .v-progress-circular').exists()).toBe(true)
    expect(wrapper.get('[data-testid="ai-console-row-c"] .ai-history__dot--failed').exists()).toBe(true)
    wrapper.unmount()
  })

  it('filters with the search and says when nothing matches', async () => {
    const wrapper = await mountHistory({ conversations: rows, activeId: null, loading: false })

    await wrapper.get('[data-testid="ai-console-search"]').setValue('coffee')
    expect(wrapper.findAll('.ai-history__row').map(item => item.attributes('data-testid'))).toEqual(['ai-console-row-a'])

    await wrapper.get('[data-testid="ai-console-search"]').setValue('nothing like it')
    expect(wrapper.find('[data-testid="ai-console-search-empty"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('opens a conversation from its row', async () => {
    const wrapper = await mountHistory({ conversations: rows, activeId: null, loading: false })

    await wrapper.get('[data-testid="ai-console-row-b"] a').trigger('click')
    await flushPromises()
    expect(wrapper.emitted('open')).toEqual([['b']])
    wrapper.unmount()
  })

  it('shows the loading rows, then the empty text', async () => {
    const loading = await mountHistory({ conversations: [], activeId: null, loading: true })
    expect(loading.find('.ai-history__loading').exists()).toBe(true)
    loading.unmount()

    const empty = await mountHistory({ conversations: [], activeId: null, loading: false })
    expect(empty.text()).toContain('heading.aiConsole.noConversations')
    expect(empty.find('[data-testid="ai-console-search"]').exists()).toBe(false)
    empty.unmount()
  })
})
