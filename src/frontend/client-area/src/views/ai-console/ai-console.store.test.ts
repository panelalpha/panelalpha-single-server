import type { ConsoleInfo, ConversationDetail } from './ai-console.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { emit, resetAppEvents } from '@/shared/events/app-events'
import { echoClient } from '@/shared/realtime/echo-client'
import { createConversation, getConsole, getConversation, getMessages, listConversations, retryConversation, sendApprovals, sendMessage, updateAllowedTools, updatePreferences } from './ai-console.api'
import { mergeNewestPage, POLL_INTERVAL, useAiConsoleStore } from './ai-console.store'

vi.mock('./ai-console.api', () => ({
  getConsole: vi.fn(),
  listConversations: vi.fn(),
  createConversation: vi.fn(),
  getConversation: vi.fn(),
  getMessages: vi.fn(),
  renameConversation: vi.fn(),
  deleteConversation: vi.fn(),
  sendMessage: vi.fn(),
  sendApprovals: vi.fn(),
  retryConversation: vi.fn(),
  stopConversation: vi.fn(),
  compactConversation: vi.fn(),
  updateAllowedTools: vi.fn(),
  updatePreferences: vi.fn(),
}))

vi.mock('@/shared/realtime/echo-client', () => ({ echoClient: { connection: null as null | { state: string } } }))

function detail (overrides: Partial<ConversationDetail> = {}): ConversationDetail {
  return {
    id: 'c1',
    title: 'Sites',
    status: 'idle',
    created_at: null,
    updated_at: null,
    error: null,
    invocation_id: null,
    context: { tokens: 0, window: 100, compact_at: 80, percent: 0, compactions: 0, input_tokens: 0, output_tokens: 0 },
    messages: [],
    compactions: [],
    pending_approvals: [],
    ...overrides,
  }
}

function info (autoApprove: boolean): ConsoleInfo {
  return {
    enabled: true,
    provider: { driver: 'anthropic', model: 'claude', compaction_model: null, url: null, has_key: true, configured: true },
    drivers: ['anthropic'],
    can_configure: true,
    compaction: { enabled: true, context_window: 100, compact_at: 80 },
    approvals: 'destructive',
    preferences: { auto_approve: autoApprove },
    skills: [],
  }
}

const userMessage = { id: 'u1', role: 'user' as const, content: 'Hi', status: 'completed', error: null, created_at: null, attachments: [], steps: [], usage: {} }

describe('ai-console store', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    resetAppEvents()
    setActivePinia(createPinia())
    vi.mocked(listConversations).mockResolvedValue([])
    ;(echoClient as { connection: unknown }).connection = { state: 'connected' }
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('creates a conversation with the first message and returns its id', async () => {
    vi.mocked(createConversation).mockResolvedValue(detail({ status: 'queued', invocation_id: 'inv1', messages: [userMessage] }))
    const store = useAiConsoleStore()
    await store.open(null)

    await expect(store.send('Hi')).resolves.toBe('c1')
    expect(createConversation).toHaveBeenCalledWith({ message: 'Hi', images: [] })
    expect(store.activeId).toBe('c1')
    expect(store.conversations.map(row => row.id)).toEqual(['c1'])
    expect(store.optimistic).toBeNull()
    expect(store.busy).toBe(true)
  })

  it('routes the stream events of the open conversation by their invocation id', async () => {
    vi.mocked(getConversation).mockResolvedValue(detail())
    vi.mocked(sendMessage).mockResolvedValue('inv2')
    const store = useAiConsoleStore()
    await store.open('c1')

    await expect(store.send('Check my sites')).resolves.toBe(true)
    expect(store.optimistic?.content).toBe('Check my sites')
    expect(store.status).toBe('queued')

    emit('ai-console-event', { name: 'ai_console.turn_started', event: { type: 'turn_started', conversation_id: 'c1', invocation_id: 'inv2' } })
    emit('ai-console-event', { name: 'text_delta', event: { type: 'text_delta', invocation_id: 'inv2', delta: 'All up.' } })
    emit('ai-console-event', { name: 'text_delta', event: { type: 'text_delta', invocation_id: 'unknown', delta: 'ignored' } })
    expect(store.status).toBe('running')
    expect(store.live?.steps[0]?.content).toBe('All up.')

    vi.mocked(getConversation).mockResolvedValue(detail({ messages: [userMessage, { ...userMessage, id: 'a1', role: 'assistant', content: 'All up.' }] }))
    emit('ai-console-event', { name: 'ai_console.turn_finished', event: { type: 'turn_finished', conversation_id: 'c1', invocation_id: 'inv2', status: 'completed' } })
    await flushPromises()

    expect(getConversation).toHaveBeenLastCalledWith('c1')
    expect(store.live).toBeNull()
    expect(store.optimistic).toBeNull()
    expect(store.detail?.messages).toHaveLength(2)
    expect(store.busy).toBe(false)
  })

  it('updates only the sidebar for another conversation', async () => {
    vi.mocked(getConversation).mockResolvedValue(detail())
    vi.mocked(listConversations).mockResolvedValue([
      { id: 'c1', title: 'A', status: 'idle', created_at: null, updated_at: null },
      { id: 'c2', title: 'B', status: 'idle', created_at: null, updated_at: null },
    ])
    const store = useAiConsoleStore()
    await store.loadList()
    await store.open('c1')

    emit('ai-console-event', { name: 'ai_console.turn_started', event: { type: 'turn_started', conversation_id: 'c2', invocation_id: 'other' } })
    emit('ai-console-event', { name: 'text_delta', event: { type: 'text_delta', invocation_id: 'other', delta: 'x' } })

    expect(store.conversations.find(row => row.id === 'c2')?.status).toBe('running')
    expect(store.live).toBeNull()
  })

  it('sends the approvals and waits for the next turn', async () => {
    vi.mocked(getConversation).mockResolvedValue(detail({ status: 'awaiting_approval', pending_approvals: [{ id: 't1', tool: 'domain_create', arguments: {}, reason: null }] }))
    vi.mocked(sendApprovals).mockResolvedValue('inv3')
    const store = useAiConsoleStore()
    await store.open('c1')
    expect(store.pendingApprovals).toHaveLength(1)

    await expect(store.approve({ t1: true })).resolves.toBe(true)
    expect(sendApprovals).toHaveBeenCalledWith('c1', { t1: true }, {}, [])
    expect(store.pendingApprovals).toEqual([])
    expect(store.status).toBe('queued')
  })

  it('passes the reason of a rejected call to the API', async () => {
    vi.mocked(getConversation).mockResolvedValue(detail({ status: 'awaiting_approval', pending_approvals: [{ id: 't1', tool: 'domain_create', arguments: {}, reason: null }] }))
    vi.mocked(sendApprovals).mockResolvedValue('inv5')
    const store = useAiConsoleStore()
    await store.open('c1')

    await expect(store.approve({ t1: false }, { t1: 'Add it to the staging project instead' })).resolves.toBe(true)
    expect(sendApprovals).toHaveBeenCalledWith('c1', { t1: false }, { t1: 'Add it to the staging project instead' }, [])
    expect(store.status).toBe('queued')
  })

  it('approves a call and allows its tool for the conversation, then reads the stored list', async () => {
    vi.mocked(getConversation).mockResolvedValue(detail({ status: 'awaiting_approval', pending_approvals: [{ id: 't1', tool: 'ssh_run', arguments: {}, reason: null, grantable: true }] }))
    vi.mocked(sendApprovals).mockResolvedValue('inv6')
    const store = useAiConsoleStore()
    await store.open('c1')

    vi.mocked(getConversation).mockResolvedValue(detail({ status: 'running', allowed_tools: ['ssh_run'] }))
    await expect(store.approve({ t1: true }, {}, ['t1'])).resolves.toBe(true)
    expect(sendApprovals).toHaveBeenCalledWith('c1', { t1: true }, {}, ['t1'])
    await flushPromises()
    expect(store.detail?.allowed_tools).toEqual(['ssh_run'])
    store.close()
  })

  it('stops allowing a tool with the remaining list', async () => {
    vi.mocked(getConversation).mockResolvedValue(detail({
      allowed_tools: ['ssh_run', 'app_health_check'],
      allowed_tool_grants: [{ tool: 'ssh_run', granted_at: '2026-11-27T10:00:00Z' }, { tool: 'app_health_check', granted_at: null }],
    }))
    vi.mocked(updateAllowedTools).mockResolvedValue({ id: 'c1', title: 'Sites', status: 'idle', created_at: null, updated_at: null, allowed_tools: ['app_health_check'] })
    const store = useAiConsoleStore()
    await store.open('c1')

    await expect(store.revokeTool('ssh_run')).resolves.toBe(true)
    expect(updateAllowedTools).toHaveBeenCalledWith('c1', ['app_health_check'])
    expect(store.detail?.allowed_tools).toEqual(['app_health_check'])
    // An answer without the grant times keeps the remaining ones shown.
    expect(store.detail?.allowed_tool_grants).toEqual([{ tool: 'app_health_check', granted_at: null }])
    expect(store.conversations.find(row => row.id === 'c1')?.allowed_tools).toEqual(['app_health_check'])
    await expect(store.revokeTool('unknown')).resolves.toBe(false)
  })

  it('retries a failed turn from its stored message, which shows once meanwhile', async () => {
    const image = { name: 'upload-1.png', url: '/api/ai-console/conversations/c1/files/upload-1.png' }
    vi.mocked(getConversation).mockResolvedValue(detail({ status: 'failed', error: 'The model could not be reached.', messages: [{ ...userMessage, attachments: [image] }] }))
    vi.mocked(retryConversation).mockResolvedValue('inv4')
    const store = useAiConsoleStore()
    await store.open('c1')

    await expect(store.retry()).resolves.toBe(true)
    expect(retryConversation).toHaveBeenCalledWith('c1')
    expect(sendMessage).not.toHaveBeenCalled()
    expect(store.detail?.messages).toEqual([])
    expect(store.optimistic).toEqual({ content: 'Hi', images: [image.url], afterId: null })
    expect(store.status).toBe('queued')
  })

  it('polls the open conversation every 3 s while it runs and the socket is down', async () => {
    vi.useFakeTimers()
    ;(echoClient as { connection: unknown }).connection = null
    vi.mocked(getConversation).mockResolvedValue(detail({ status: 'running' }))
    const store = useAiConsoleStore()
    await store.open('c1')
    expect(getConversation).toHaveBeenCalledTimes(1)

    await vi.advanceTimersByTimeAsync(POLL_INTERVAL)
    expect(getConversation).toHaveBeenCalledTimes(2)

    vi.mocked(getConversation).mockResolvedValue(detail({ status: 'idle' }))
    await vi.advanceTimersByTimeAsync(POLL_INTERVAL)
    expect(store.busy).toBe(false)
    await vi.advanceTimersByTimeAsync(POLL_INTERVAL * 3)
    expect(getConversation).toHaveBeenCalledTimes(3)
    store.close()
  })

  it('reads auto-approve from the console state and turns it on and off with the preferences call', async () => {
    vi.mocked(getConsole).mockResolvedValue(info(false))
    const store = useAiConsoleStore()
    await store.loadInfo()
    expect(store.autoApprove).toBe(false)

    vi.mocked(updatePreferences).mockResolvedValueOnce({ auto_approve: true })
    await expect(store.setAutoApprove(true)).resolves.toBe(true)
    expect(updatePreferences).toHaveBeenCalledWith({ auto_approve: true })
    expect(store.autoApprove).toBe(true)
    expect(store.info?.provider.model).toBe('claude')

    vi.mocked(updatePreferences).mockResolvedValueOnce({ auto_approve: false })
    await expect(store.setAutoApprove(false)).resolves.toBe(true)
    expect(store.autoApprove).toBe(false)
  })

  it('keeps auto-approve as it was when the preferences call fails', async () => {
    vi.mocked(getConsole).mockResolvedValue(info(true))
    const store = useAiConsoleStore()
    await store.loadInfo()

    vi.mocked(updatePreferences).mockRejectedValueOnce(new Error('nope'))
    await expect(store.setAutoApprove(false)).resolves.toBe(false)
    expect(store.autoApprove).toBe(true)
    expect(store.savingPreferences).toBe(false)
  })
  describe('a long conversation', () => {
    // laravel/ai's ids are uuid7: they sort by time, as these do.
    const id = (n: number) => `0193a000-0000-7000-8000-${n.toString(16).padStart(12, '0')}`
    const msg = (n: number) => ({ ...userMessage, id: id(n), role: (n % 2 === 1 ? 'user' : 'assistant') as 'user' | 'assistant', content: `m${n}` })
    const range = (from: number, to: number) => Array.from({ length: to - from + 1 }, (_, index) => msg(from + index))
    const compaction = (n: number, through: number | null) => ({ id: n, trigger: 'auto' as const, through_message_id: through === null ? null : id(through), tokens_before: 1, messages_compacted: 1, summary: `s${n}`, created_at: null })

    it('puts the older page above the messages shown, with its compactions, until there is none', async () => {
      vi.mocked(getConversation).mockResolvedValue(detail({ messages: range(31, 60), has_more: true, cursor: id(31), compactions: [compaction(2, 40)] }))
      vi.mocked(getMessages).mockResolvedValueOnce({ messages: range(1, 30), has_more: false, cursor: id(1), compactions: [compaction(1, 10)] })
      const store = useAiConsoleStore()
      await store.open('c1')
      expect(store.hasMore).toBe(true)

      const loading = store.loadOlder()
      expect(store.loadingOlder).toBe(true)
      // One read at a time.
      await expect(store.loadOlder()).resolves.toBe(false)
      await expect(loading).resolves.toBe(true)

      expect(getMessages).toHaveBeenCalledWith('c1', id(31))
      expect(store.detail?.messages.map(message => message.content)).toEqual(range(1, 60).map(message => message.content))
      expect(store.detail?.compactions.map(item => item.id)).toEqual([1, 2])
      expect(store.hasMore).toBe(false)
      expect(store.loadingOlder).toBe(false)
      await expect(store.loadOlder()).resolves.toBe(false)
      expect(getMessages).toHaveBeenCalledTimes(1)
    })

    it('keeps the older pages when the newest one is read again after a turn', async () => {
      vi.mocked(getConversation).mockResolvedValueOnce(detail({ messages: range(31, 60), has_more: true, cursor: id(31), compactions: [compaction(2, 40)] }))
      vi.mocked(getMessages).mockResolvedValueOnce({ messages: range(1, 30), has_more: false, cursor: id(1), compactions: [compaction(1, 10)] })
      const store = useAiConsoleStore()
      await store.open('c1')
      await store.loadOlder()

      // A turn added two rows: the newest page now starts two rows later.
      vi.mocked(getConversation).mockResolvedValueOnce(detail({ messages: range(33, 62), has_more: true, cursor: id(33), compactions: [compaction(2, 40), compaction(3, 61)] }))
      await store.refresh('c1')

      expect(store.detail?.messages.map(message => message.content)).toEqual(range(1, 62).map(message => message.content))
      expect(store.detail?.compactions.map(item => item.id)).toEqual([1, 2, 3])
      expect(store.hasMore).toBe(false)
    })

    it('shows only the new page when it no longer meets the loaded ones', () => {
      const current = detail({ messages: range(31, 60), has_more: true, cursor: id(31) })
      const next = detail({ messages: range(91, 120), has_more: true, cursor: id(91) })
      expect(mergeNewestPage(current, next)).toBe(next)
      expect(mergeNewestPage(null, next)).toBe(next)
      expect(mergeNewestPage(detail({ id: 'other', messages: range(1, 10) }), next)).toBe(next)
    })

    it('drops a page read for a conversation that is no longer open', async () => {
      vi.mocked(getConversation).mockResolvedValueOnce(detail({ messages: range(31, 60), has_more: true, cursor: id(31) }))
      let answer: (value: Awaited<ReturnType<typeof getMessages>>) => void = () => {}
      vi.mocked(getMessages).mockReturnValueOnce(new Promise(resolve => {
        answer = resolve
      }))
      const store = useAiConsoleStore()
      await store.open('c1')
      const loading = store.loadOlder()
      vi.mocked(getConversation).mockResolvedValueOnce(detail({ id: 'c2', messages: range(1, 2) }))
      await store.open('c2')

      answer({ messages: range(1, 30), has_more: false, cursor: id(1), compactions: [] })
      await expect(loading).resolves.toBe(false)
      expect(store.detail?.messages.map(message => message.content)).toEqual(['m1', 'm2'])
    })

    it('takes the message just sent off the screen once the stored conversation has a newer user message', async () => {
      vi.mocked(getConversation).mockResolvedValueOnce(detail({ messages: range(1, 2) }))
      vi.mocked(sendMessage).mockResolvedValue('inv9')
      const store = useAiConsoleStore()
      await store.open('c1')
      await store.send('Next question')
      expect(store.optimistic?.afterId).toBe(id(2))

      vi.mocked(getConversation).mockResolvedValueOnce(detail({ status: 'running', messages: range(1, 2) }))
      await store.refresh('c1')
      expect(store.optimistic).not.toBeNull()

      vi.mocked(getConversation).mockResolvedValueOnce(detail({ status: 'running', messages: range(1, 3) }))
      await store.refresh('c1')
      expect(store.optimistic).toBeNull()
      await flushPromises()
    })
  })
})
