import type { ConversationSummary } from './ai-console.api'
import { flushPromises } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createMemoryHistory, createRouter, type Router } from 'vue-router'
import { mountKit } from '@/test/mount-kit'
import AiConsoleTopBar from './AiConsoleTopBar.vue'

const NOW = new Date('2026-11-27T12:00:00Z')

const rows: ConversationSummary[] = [
  { id: 'a', title: 'Bean There Coffee Shop Website', status: 'running', created_at: '2026-11-27T10:00:00Z', updated_at: '2026-11-27T11:00:00Z' },
  { id: 'b', title: 'Old domain move', status: 'idle', created_at: '2026-11-01T10:00:00Z', updated_at: '2026-11-01T10:00:00Z' },
]

let router: Router

async function mountBar (props: Record<string, unknown>) {
  const host = document.createElement('div')
  document.body.append(host)
  router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/ai-console/:id?', component: { template: '<div />' } },
      { path: '/settings', component: { template: '<div />' } },
    ],
  })
  await router.push('/ai-console/a')
  const wrapper = await mountKit(AiConsoleTopBar, {
    props: { title: 'Bean There Coffee Shop Website', conversation: true, tab: 'chat', conversations: rows, activeId: 'a', ...props },
    attachTo: host,
    global: { plugins: [router] },
  })
  await flushPromises()
  return wrapper
}

function switcher (): HTMLElement | null {
  return document.body.querySelector<HTMLElement>('[data-testid="ai-console-switcher"]')
}

describe('AiConsoleTopBar', () => {
  beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'] })
    vi.setSystemTime(NOW)
  })

  afterEach(() => {
    vi.useRealTimers()
    for (const node of document.body.querySelectorAll('.v-overlay-container')) {
      node.remove()
    }
  })

  it('shows the conversation as a project shows itself: back, title, when it started, Rename and the labelled actions', async () => {
    const wrapper = await mountBar({ createdAt: '2026-11-27T10:00:00Z', messageCount: 12, canConfigure: true })

    expect(wrapper.get('[data-testid="ai-console-title"]').text()).toBe('Bean There Coffee Shop Website')
    expect(wrapper.get('[data-testid="ai-console-back"]').attributes('href')).toBe('/ai-console')
    expect(wrapper.get('[data-testid="ai-console-subtitle"]').text())
      .toBe('heading.aiConsole.header.started · heading.aiConsole.header.messages')
    expect(wrapper.findAll('.v-btn--vertical .v-btn__text').map(label => label.text())).toEqual([
      'button.aiConsole.newChat',
      'button.aiConsole.history',
      'button.aiConsole.settings',
      'button.aiConsole.deleteChat',
    ])
    expect(wrapper.get('[data-testid="ai-console-delete"]').find('.v-icon').attributes('style')).toContain('--v-theme-error')

    await wrapper.get('[data-testid="ai-console-rename"]').trigger('click')
    await wrapper.get('[data-testid="ai-console-delete"]').trigger('click')
    await wrapper.get('[data-testid="ai-console-new"]').trigger('click')
    expect(wrapper.emitted('rename')).toHaveLength(1)
    expect(wrapper.emitted('delete')).toHaveLength(1)
    expect(wrapper.emitted('new')).toHaveLength(1)

    expect(wrapper.get('[data-testid="ai-console-model-settings"]').attributes('href')).toBe('/settings?tab=ai-console')
  })

  it('a new chat shows only its title, History and (where the model may be set here) Settings', async () => {
    const wrapper = await mountBar({ title: 'New Chat', conversation: false, activeId: null })

    expect(wrapper.find('[data-testid="ai-console-back"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ai-console-subtitle"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ai-console-rename"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ai-console-new"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ai-console-delete"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ai-console-model-settings"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ai-console-tabs"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ai-console-history-toggle"]').exists()).toBe(true)
  })

  it('opens the chat switcher from the title and from History', async () => {
    const wrapper = await mountBar({})

    expect(switcher()).toBeNull()
    await wrapper.get('[data-testid="ai-console-title"]').trigger('click')
    await flushPromises()
    expect(switcher()).not.toBeNull()

    switcher()!.querySelector<HTMLElement>('[data-testid="ai-console-switcher-row-b"]')!.click()
    await flushPromises()
    expect(wrapper.emitted('open')).toEqual([['b']])

    await wrapper.get('[data-testid="ai-console-history-toggle"]').trigger('click')
    await flushPromises()
    expect(switcher()).not.toBeNull()
    switcher()!.querySelector<HTMLElement>('[data-testid="ai-console-switcher-all"]')!.click()
    expect(wrapper.emitted('all')).toHaveLength(1)
  })

  it('switches the tabs and shows their counts', async () => {
    const wrapper = await mountBar({ tabs: [{ key: 'chat' }, { key: 'permissions', badge: 3 }] })

    expect(wrapper.get('[data-testid="ai-console-tab-chat"]').classes()).toContain('v-tab--selected')
    expect(wrapper.get('[data-testid="ai-console-tab-permissions-badge"]').text()).toBe('3')
    expect(wrapper.find('[data-testid="ai-console-tab-chat-badge"]').exists()).toBe(false)

    await wrapper.get('[data-testid="ai-console-tab-permissions"]').trigger('click')
    expect(wrapper.emitted('update:tab')).toEqual([['permissions']])
  })
})
