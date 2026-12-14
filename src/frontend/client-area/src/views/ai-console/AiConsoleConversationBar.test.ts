import { flushPromises } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import { mountKit } from '@/test/mount-kit'
import AiConsoleConversationBar from './AiConsoleConversationBar.vue'

const context = { tokens: 600, window: 1000, compact_at: 750, percent: 60, compactions: 0, input_tokens: 0, output_tokens: 0 }

describe('AiConsoleConversationBar', () => {
  it('is the Chat tab\'s section row: the title, Auto-approve, the allowed tools and the context', async () => {
    const wrapper = await mountKit(AiConsoleConversationBar, { props: { autoApprove: false, allowedCount: 3, context }, attachTo: document.body })
    await flushPromises()

    expect(wrapper.get('.page-title__title').text()).toBe('heading.aiConsole.conversation.title')
    expect(wrapper.get('[data-testid="ai-console-allowed"]').text()).toBe('heading.aiConsole.allowed.chip')
    expect(wrapper.get('[data-testid="ai-console-context"]').text()).toBe('60%')

    const input = wrapper.get<HTMLInputElement>('[data-testid="ai-console-auto-approve"] input')
    expect(input.element.checked).toBe(false)
    input.element.click()
    await flushPromises()
    expect(wrapper.emitted('update:auto-approve')).toEqual([[true]])

    await wrapper.get('[data-testid="ai-console-allowed"]').trigger('click')
    expect(wrapper.emitted('permissions')).toHaveLength(1)
  })

  it('says so when no tool is allowed, and a new chat shows only the switch', async () => {
    const none = await mountKit(AiConsoleConversationBar, { props: { autoApprove: true, context } })
    expect(none.get('[data-testid="ai-console-allowed"]').text()).toBe('heading.aiConsole.allowed.none')
    expect(none.get<HTMLInputElement>('[data-testid="ai-console-auto-approve"] input').element.checked).toBe(true)

    const fresh = await mountKit(AiConsoleConversationBar, { props: { autoApprove: false, conversation: false, context: null } })
    expect(fresh.find('[data-testid="ai-console-auto-approve"]').exists()).toBe(true)
    expect(fresh.find('[data-testid="ai-console-allowed"]').exists()).toBe(false)
    expect(fresh.find('[data-testid="ai-console-context"]').exists()).toBe(false)
  })
})
