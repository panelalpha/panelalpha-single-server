import type { ConversationSummary } from './ai-console.api'
import { flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { mountKit } from '@/test/mount-kit'
import AiConsoleSwitcher from './AiConsoleSwitcher.vue'

const NOW = new Date('2026-11-27T12:00:00Z')

function row (id: string, title: string, updated: string, status: ConversationSummary['status'] = 'idle'): ConversationSummary {
  return { id, title, status, created_at: updated, updated_at: updated }
}

const rows = [
  row('a', 'Bean There Coffee Shop Website', '2026-11-27T10:00:00Z', 'running'),
  row('b', 'Healthy Sites Check', '2026-11-27T09:00:00Z'),
  row('c', 'Old domain move', '2026-10-01T09:00:00Z'),
]

async function mountSwitcher (props: Record<string, unknown>) {
  const router = createRouter({ history: createMemoryHistory(), routes: [{ path: '/ai-console/:id?', component: { template: '<div />' } }] })
  await router.push('/ai-console/b')
  const wrapper = await mountKit(AiConsoleSwitcher, { props: { conversations: rows, activeId: 'b', loading: false, ...props }, global: { plugins: [router] } })
  await flushPromises()
  return wrapper
}

describe('AiConsoleSwitcher', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(NOW)
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('groups the chats in Today and Earlier, marks a running one and ticks the open one', async () => {
    const wrapper = await mountSwitcher({})

    expect(wrapper.findAll('.ai-switcher__group-title').map(title => title.text()))
      .toEqual(['heading.aiConsole.switcher.today', 'heading.aiConsole.switcher.earlier'])
    expect(wrapper.get('[data-testid="ai-console-switcher-row-a"]').find('[data-testid="ai-console-switcher-working"]').text())
      .toContain('heading.aiConsole.status.running')
    expect(wrapper.get('[data-testid="ai-console-switcher-row-a"]').find('.v-progress-circular').exists()).toBe(true)
    expect(wrapper.get('[data-testid="ai-console-switcher-row-b"]').attributes('aria-current')).toBe('page')
    expect(wrapper.get('[data-testid="ai-console-switcher-row-b"]').find('[data-testid="ai-console-switcher-current"]').exists()).toBe(true)
    expect(wrapper.findAll('[data-testid="ai-console-switcher-current"]')).toHaveLength(1)
  })

  it('searches the titles, opens a chat and links to all of them', async () => {
    const wrapper = await mountSwitcher({})

    await wrapper.get('[data-testid="ai-console-switcher-search"] input').setValue('domain')
    expect(wrapper.findAll('[data-testid^="ai-console-switcher-row-"]').map(link => link.attributes('data-testid')))
      .toEqual(['ai-console-switcher-row-c'])

    await wrapper.get('[data-testid="ai-console-switcher-search"] input').setValue('nothing like it')
    expect(wrapper.get('[data-testid="ai-console-switcher-empty"]').text()).toBe('heading.aiConsole.search.empty')

    await wrapper.get('[data-testid="ai-console-switcher-search"] input').setValue('')
    await wrapper.get('[data-testid="ai-console-switcher-row-c"]').trigger('click')
    expect(wrapper.emitted('open')).toEqual([['c']])

    await wrapper.get('[data-testid="ai-console-switcher-all"]').trigger('click')
    expect(wrapper.emitted('all')).toHaveLength(1)
  })
})
