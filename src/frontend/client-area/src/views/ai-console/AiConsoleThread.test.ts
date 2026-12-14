import type { ConversationMessage } from './ai-console.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { describe, expect, it, vi } from 'vitest'
import { startUpgrade } from '@/entities/hub/hub.api'
import { editionApp } from '@/shared/session/capabilities.fixtures'
import { useSessionStore } from '@/shared/session/session.store'
import { mountKit } from '@/test/mount-kit'
import { emptyLive } from './ai-console-live'
import { LIMIT_REACHED } from './ai-console.api'
import AiConsoleThread from './AiConsoleThread.vue'

vi.mock('@/entities/hub/hub.api', () => ({
  startUpgrade: vi.fn(),
}))

function message (overrides: Partial<ConversationMessage>): ConversationMessage {
  return { id: 'm', role: 'assistant', content: '', status: 'completed', error: null, created_at: null, attachments: [], steps: [], usage: {}, ...overrides }
}

function call (id: string, tool: string, overrides = {}) {
  return {
    id, tool, arguments: { name: 'shop' }, result: `${tool} result`, images: [], failed: false, denied: false, pending: false, approval_reason: null, ...overrides,
  }
}

const messages: ConversationMessage[] = [
  message({ id: 'u1', role: 'user', content: 'Is my shop up?' }),
  message({
    id: 'a1',
    steps: [
      { content: 'Let me check.', reasoning: '', tool_calls: [call('t1', 'project_get'), call('t2', 'app_health_check')] },
      { content: 'Your **shop** is up.', reasoning: '', tool_calls: [] },
    ],
  }),
]

describe('AiConsoleThread', () => {
  it('renders the user message, the answer as Markdown and one collapsed line for the tool calls', async () => {
    const wrapper = await mountKit(AiConsoleThread, { props: { messages } })
    await flushPromises()

    expect(wrapper.get('[data-testid="ai-console-user-message"]').text()).toBe('Is my shop up?')
    expect(wrapper.find('.ai-console-markdown strong').text()).toBe('shop')
    const groups = wrapper.findAll('[data-testid="ai-console-tool-group"]')
    expect(groups).toHaveLength(1)
    const summary = wrapper.get('[data-testid="ai-console-tool-summary"]')
    expect(summary.attributes('aria-expanded')).toBe('false')
    expect(summary.text()).toContain('heading.aiConsole.tools.checked')
    expect(wrapper.find('[data-testid="ai-console-tool-calls"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('says where a rejected change stopped the turn', async () => {
    const rejected = [
      message({ id: 'u2', role: 'user', content: 'Restart shop' }),
      message({ id: 'a2', steps: [{ content: '', reasoning: '', tool_calls: [call('t3', 'container_project_action', { denied: true, result: 'The user rejected this tool call.' })] }] }),
    ]
    const wrapper = await mountKit(AiConsoleThread, { props: { messages: rejected } })
    await flushPromises()

    expect(wrapper.get('[data-testid="ai-console-rejected-stop"]').text()).toBe('heading.aiConsole.tools.rejectedStop')
    wrapper.unmount()

    const answered = await mountKit(AiConsoleThread, { props: { messages } })
    await flushPromises()
    expect(answered.find('[data-testid="ai-console-rejected-stop"]').exists()).toBe(false)
    answered.unmount()
  })

  it('offers Continue on the newest answer that ran out of steps, only while nothing runs', async () => {
    const limited = [
      message({ id: 'u3', role: 'user', content: 'Build my site' }),
      message({
        id: 'a3',
        step_limit: true,
        steps: [{ content: '', reasoning: '', tool_calls: [call('t4', 'task_get', { failed: true, result: 'The agent reached its maximum number of steps without running this tool call.' })] }],
      }),
    ]
    const wrapper = await mountKit(AiConsoleThread, { props: { messages: limited, status: 'idle' } })
    await flushPromises()

    expect(wrapper.get('[data-testid="ai-console-step-limit"]').text()).toContain('heading.aiConsole.turn.stepLimit')
    await wrapper.get('[data-testid="ai-console-continue"]').trigger('click')
    expect(wrapper.emitted('continue')).toHaveLength(1)

    await wrapper.setProps({ status: 'running' })
    expect(wrapper.find('[data-testid="ai-console-continue"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('lists the calls of the group on a click, and their details on another', async () => {
    const wrapper = await mountKit(AiConsoleThread, { props: { messages } })
    await flushPromises()

    await wrapper.get('[data-testid="ai-console-tool-summary"]').trigger('click')
    const rows = wrapper.findAll('[data-testid="ai-console-tool-call"]')
    expect(rows).toHaveLength(2)
    expect(rows[0]!.text()).toContain('project_get')
    expect(rows[0]!.text()).toContain('project_get result')
    expect(wrapper.get('[data-testid="ai-console-tool-summary"]').attributes('aria-expanded')).toBe('true')

    await rows[0]!.get('[data-testid="ai-console-tool-call-details"]').trigger('click')
    expect(rows[0]!.get('[data-testid="ai-console-tool-call-result"]').text()).toBe('project_get result')
    expect(rows[0]!.text()).toContain('"name": "shop"')
    wrapper.unmount()
  })

  it('shows a failed call in the error tone and keeps the group closed', async () => {
    const failing = [message({ id: 'a2', steps: [{ content: '', reasoning: '', tool_calls: [call('t3', 'deploy_log_get', { failed: true })] }] })]
    const wrapper = await mountKit(AiConsoleThread, { props: { messages: failing } })
    await flushPromises()

    expect(wrapper.get('[data-testid="ai-console-tool-group"]').classes()).toContain('ai-tool-group--error')
    expect(wrapper.get('[data-testid="ai-console-tool-summary"]').text()).toContain('heading.aiConsole.tools.failed')
    expect(wrapper.find('[data-testid="ai-console-tool-calls"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('shows the live turn under the message just sent, with the working line', async () => {
    const live = { ...emptyLive('inv', 'running'), steps: [{ content: '', reasoning: '', calls: [{ id: 't9', tool: 'project_list', names: ['project_list'], arguments: {}, result: null, images: [], state: 'running' as const, approvalReason: null }] }] }
    const wrapper = await mountKit(AiConsoleThread, {
      props: { messages: [], optimistic: { content: 'List my projects', images: [], afterId: null }, live, status: 'running' },
    })
    await flushPromises()

    expect(wrapper.get('[data-testid="ai-console-user-message"]').text()).toBe('List my projects')
    expect(wrapper.get('[data-testid="ai-console-tool-summary"]').text()).toContain('heading.aiConsole.tools.running')
    expect(wrapper.find('[data-testid="ai-console-working"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('asks for approval and sends the decisions', async () => {
    const approvals = [{ id: 't1', tool: 'domain_create', arguments: { domain: 'a.test' }, reason: 'Adds a domain' }]
    const wrapper = await mountKit(AiConsoleThread, { props: { messages, status: 'awaiting_approval', approvals } })
    await flushPromises()

    expect(wrapper.get('[data-testid="ai-console-approval"]').text()).toContain('Adds a domain')
    await wrapper.get('[data-testid="ai-console-approve-all"]').trigger('click')
    expect(wrapper.emitted('decide')).toEqual([[{ t1: true }, {}, []]])
    wrapper.unmount()
  })

  it('shows a failed turn with Retry', async () => {
    const wrapper = await mountKit(AiConsoleThread, { props: { messages, status: 'failed', error: 'Model unavailable' } })
    await flushPromises()

    expect(wrapper.get('[data-testid="ai-console-turn-failed"]').text()).toContain('Model unavailable')
    await wrapper.get('[data-testid="ai-console-retry"]').trigger('click')
    expect(wrapper.emitted('retry')).toHaveLength(1)
    wrapper.unmount()
  })

  it('puts the compaction divider after the message it ran through', async () => {
    const compactions = [{ id: 1, trigger: 'manual' as const, through_message_id: 'u1', tokens_before: 10, messages_compacted: 1, summary: 'Asked about the shop.', created_at: null }]
    const wrapper = await mountKit(AiConsoleThread, { props: { messages, compactions } })
    await flushPromises()

    const html = wrapper.html()
    expect(html.indexOf('ai-console-compaction')).toBeGreaterThan(html.indexOf('Is my shop up?'))
    expect(html.indexOf('ai-console-compaction')).toBeLessThan(html.indexOf('Let me check.'))
    wrapper.unmount()
  })
  describe('a long conversation', () => {
    const id = (n: number) => `0193a000-0000-7000-8000-${n.toString(16).padStart(12, '0')}`
    const range = (from: number, to: number) => Array.from({ length: to - from + 1 }, (_, index) => {
      const n = from + index
      return n % 2 === 1
        ? message({ id: id(n), role: 'user', content: `question ${n}` })
        : message({ id: id(n), steps: [{ content: `answer ${n}`, reasoning: '', tool_calls: [] }] })
    })

    it('asks for the older messages at the top and keeps what the user looks at in place', async () => {
      const host = document.createElement('div')
      document.body.append(host)
      const wrapper = await mountKit(AiConsoleThread, { props: { messages: range(11, 20), conversationId: 'c1', hasMore: true }, attachTo: host })
      await flushPromises()
      const scroller = wrapper.get('[data-testid="ai-console-thread"]').element as HTMLElement
      // jsdom has no layout: every user message is 100 px high, the box 200 px.
      let top = 0
      Object.defineProperty(scroller, 'scrollHeight', { configurable: true, get: () => scroller.querySelectorAll('[data-testid="ai-console-user-message"]').length * 100 })
      Object.defineProperty(scroller, 'clientHeight', { configurable: true, get: () => 200 })
      Object.defineProperty(scroller, 'scrollTop', { configurable: true, get: () => top, set: (value: number) => {
        top = value
      } })

      top = 300
      await wrapper.get('[data-testid="ai-console-thread"]').trigger('scroll')
      expect(wrapper.emitted('load-older')).toBeUndefined()
      top = 50
      await wrapper.get('[data-testid="ai-console-thread"]').trigger('scroll')
      expect(wrapper.emitted('load-older')).toHaveLength(1)

      await wrapper.setProps({ loadingOlder: true })
      expect(wrapper.get('[data-testid="ai-console-older"]').text()).toBe('heading.aiConsole.thread.loadingOlder')
      await wrapper.get('[data-testid="ai-console-thread"]').trigger('scroll')
      expect(wrapper.emitted('load-older')).toHaveLength(1)

      // Five more user messages above: the view moves down by their 500 px, the message read stays where it was.
      await wrapper.setProps({ messages: range(1, 20), loadingOlder: false, hasMore: false })
      await flushPromises()
      expect(top).toBe(550)
      expect(wrapper.find('[data-testid="ai-console-older"]').exists()).toBe(false)
      expect(wrapper.findAll('[data-testid="ai-console-user-message"]')[0]!.text()).toBe('question 1')
      wrapper.unmount()
      host.remove()
    })

    it('names the stored message of each tool call so its whole result can be read', async () => {
      const wrapper = await mountKit(AiConsoleThread, { props: { messages, conversationId: 'c1' } })
      await flushPromises()

      await wrapper.get('[data-testid="ai-console-tool-summary"]').trigger('click')
      const row = wrapper.findComponent({ name: 'AiConsoleToolCallRow' })
      expect(row.props('call')).toMatchObject({ id: 't1', source: { conversationId: 'c1', messageId: 'a1' } })
      wrapper.unmount()
    })
  })

  describe('the agent\'s questions', () => {
    const SHOWN = 'Shown to the user as clickable choices. End your turn now; their answers arrive as the next message.'
    const ask = (id: string) => message({
      id,
      steps: [{ content: 'Where should the shop go?', reasoning: '', tool_calls: [call('q1', 'ask_user', {
        arguments: { questions: [{ question: 'Which domain?', options: [{ label: 'shop.example.com' }, { label: 'A free subdomain', value: 'Use a free subdomain' }] }] },
        result: SHOWN,
      })] }],
    })

    it('shows the choices under the newest answer and sends the pick, never as a tool line', async () => {
      const wrapper = await mountKit(AiConsoleThread, { props: { messages: [messages[0]!, ask('a9')], status: 'idle', conversationId: 'c1' } })
      await flushPromises()

      expect(wrapper.find('[data-testid="ai-console-tool-group"]').exists()).toBe(false)
      expect(wrapper.text()).toContain('Where should the shop go?')
      const chips = wrapper.findAll('[data-testid="ai-console-choice"]')
      expect(chips.map(chip => chip.text())).toEqual(['shop.example.com', 'A free subdomain'])
      await chips[1]!.trigger('click')
      expect(wrapper.emitted('answer')).toEqual([['Use a free subdomain']])

      await wrapper.setProps({ sending: true })
      expect(wrapper.get('[data-testid="ai-console-choice"]').attributes('disabled')).toBeDefined()
      wrapper.unmount()
    })

    it('hides them once a newer message exists, while a turn runs or a message is on its way', async () => {
      const answered = await mountKit(AiConsoleThread, { props: { messages: [ask('a8'), message({ id: 'u9', role: 'user', content: 'Use a free subdomain' })], status: 'idle' } })
      await flushPromises()
      expect(answered.find('[data-testid="ai-console-choices"]').exists()).toBe(false)
      answered.unmount()

      const older = await mountKit(AiConsoleThread, { props: { messages: [ask('a8'), messages[0]!, messages[1]!], status: 'idle' } })
      await flushPromises()
      expect(older.find('[data-testid="ai-console-choices"]').exists()).toBe(false)
      older.unmount()

      const running = await mountKit(AiConsoleThread, { props: { messages: [ask('a8')], status: 'running' } })
      await flushPromises()
      expect(running.find('[data-testid="ai-console-choices"]').exists()).toBe(false)
      await running.setProps({ status: 'idle', optimistic: { content: 'Use a free subdomain', images: [], afterId: 'a8' } })
      expect(running.find('[data-testid="ai-console-choices"]').exists()).toBe(false)
      await running.setProps({ optimistic: null })
      expect(running.find('[data-testid="ai-console-choices"]').exists()).toBe(true)
      running.unmount()
    })
  })
})

describe('AiConsoleThread spent free limit', () => {
  const limit = 'The free PanelAlpha AI limit for this period is used up. It renews on Dec 1, 2026. Upgrade PanelAlpha for a larger limit, or use your own model provider in AI Console settings.'

  async function failedTurn (app: Record<string, unknown>, props: Record<string, unknown> = {}) {
    setActivePinia(createPinia())
    useSessionStore().hydrateHome({ app, user: { email: 'a@b.c', services: [] } } as never)
    const wrapper = await mountKit(AiConsoleThread, { props: { messages, status: 'failed', error: limit, errorCode: LIMIT_REACHED, upgrade: true, ...props } })
    await flushPromises()
    return wrapper
  }

  it('offers the Upgrade on the Community panel, which goes to the order page', async () => {
    vi.mocked(startUpgrade).mockReturnValue(new Promise(() => {}))
    const wrapper = await failedTurn({ ...editionApp('single-server-community'), community_panel: true })

    const failure = wrapper.get('[data-testid="ai-console-turn-failed"]')
    expect(failure.text()).toContain(limit)
    const upgrade = failure.get('[data-testid="ai-console-limit-upgrade"]')
    expect(upgrade.text()).toBe('upgrade.button')
    await upgrade.trigger('click')
    expect(startUpgrade).toHaveBeenCalledTimes(1)
    // Retry stays: the user may switch to an own model provider first.
    expect(failure.find('[data-testid="ai-console-retry"]').exists()).toBe(true)
    wrapper.unmount()
  })

  it('offers none on a demo panel, whose /home offers no upgrade (it refuses the link)', async () => {
    const wrapper = await failedTurn({ ...editionApp('single-server-community', { upgrade: false }), community_panel: true, demo_mode: true })
    expect(wrapper.get('[data-testid="ai-console-turn-failed"]').text()).toContain(limit)
    expect(wrapper.find('[data-testid="ai-console-limit-upgrade"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('offers none on a paid edition, whose clients ask the administrator', async () => {
    const ask = 'The free PanelAlpha AI limit for this period is used up. It renews on Dec 1, 2026. Ask the panel\'s administrator for another model provider.'
    for (const edition of ['single-server-pro', 'single-server-business', 'multi-server-business']) {
      // The backend offers no upgrade there; even a stray `upgrade` shows none outside Community.
      for (const upgrade of [false, true]) {
        const wrapper = await failedTurn({ edition }, { error: ask, upgrade })
        expect(wrapper.get('[data-testid="ai-console-turn-failed"]').text()).toContain(ask)
        expect(wrapper.find('[data-testid="ai-console-limit-upgrade"]').exists()).toBe(false)
        wrapper.unmount()
      }
    }
  })

  it('offers none where the backend does not (paid plan) or for another error', async () => {
    for (const props of [{ upgrade: false }, { errorCode: null }, { errorCode: 'other' }]) {
      const wrapper = await failedTurn({ ...editionApp('single-server-community'), community_panel: true }, props)
      expect(wrapper.find('[data-testid="ai-console-limit-upgrade"]').exists()).toBe(false)
      wrapper.unmount()
    }
  })
})
