import type { AiConsoleEventPayload } from '@/shared/events/app-events'
import { defineStore } from 'pinia'
import { computed, ref, shallowRef, watch } from 'vue'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { getErrorMessage } from '@/shared/api/error-message'
import { useAppEvent } from '@/shared/events/app-events'
import { echoClient } from '@/shared/realtime/echo-client'
import { emptyLive, eventType, type LiveTurn, reduceLiveEvent, statusFromOwnEvent } from './ai-console-live'
import { isBusyStatus } from './ai-console-timeline'
import {
  compactConversation,
  type ConsoleInfo,
  type ConversationCompaction,
  type ConversationDetail,
  type ConversationSummary,
  createConversation,
  deleteConversation,
  getConsole,
  getConversation,
  getMessages,
  listConversations,
  type PendingApproval,
  renameConversation,
  retryConversation,
  sendApprovals,
  sendMessage,
  stopConversation,
  updateAllowedTools,
  updatePreferences,
} from './ai-console.api'

/** While a turn runs and the socket is down, the open conversation is read this often. */
export const POLL_INTERVAL = 3000
/** With the socket up a lost event must not leave the page spinning: every this many ticks it is read anyway. */
const HEARTBEAT_TICKS = 5

/** The user's message shown at once, until the stored conversation has it. */
export interface OptimisticMessage {
  content: string
  /** Object URLs of the attached images (revoked when the message goes). */
  images: string[]
  /** The newest stored message when it was sent (`null`: none): a newer user message is this one, stored. */
  afterId: string | null
}

function byId (a: ConversationCompaction, b: ConversationCompaction): number {
  return Number(a.id) - Number(b.id)
}

/** The compactions of both lists, each once (`next` wins), in their order. */
function mergeCompactions (current: ConversationCompaction[], next: ConversationCompaction[]): ConversationCompaction[] {
  const known = new Set(next.map(compaction => String(compaction.id)))
  // eslint-disable-next-line unicorn/no-array-sort -- `toSorted` is not in the app tsconfig lib (es2022); the spread is already a copy
  return [...current.filter(compaction => !known.has(String(compaction.id))), ...next].sort(byId)
}

/**
 * A newer read of the open conversation (its newest page) over the one shown: the older pages the user scrolled back to stay, as long
 * as they meet the new page (the ids are laravel/ai's uuid7: they sort by time). Otherwise the new page alone is shown.
 */
export function mergeNewestPage (current: ConversationDetail | null, next: ConversationDetail): ConversationDetail {
  const cursor = next.cursor
  if (!current || current.id !== next.id || next.has_more !== true || !cursor) {
    return next
  }
  const older = current.messages.filter(message => message.id < cursor)
  const meets = current.messages.some(message => message.id >= cursor)
  if (older.length === 0 || !meets) {
    return next
  }
  return {
    ...next,
    messages: [...older, ...next.messages],
    has_more: current.has_more === true,
    cursor: current.cursor ?? null,
    compactions: mergeCompactions(current.compactions, next.compactions),
  }
}

function objectUrl (file: File): string {
  try {
    return URL.createObjectURL(file)
  } catch {
    return ''
  }
}

function revoke (message: OptimisticMessage | null): void {
  for (const url of message?.images ?? []) {
    try {
      if (url.startsWith('blob:')) {
        URL.revokeObjectURL(url)
      }
    } catch {
      // jsdom and old browsers: nothing to free.
    }
  }
}

/**
 * The AI Console: the console settings, the conversation list, the open conversation as the API stores it, and the live turn the
 * realtime events build on top of it. The stored conversation is the truth: the end of a turn or a compaction reads it again.
 */
export const useAiConsoleStore = defineStore('ai-console', () => {
  const alerts = useAlertsStore()

  const info = ref<ConsoleInfo | null>(null)
  const infoLoading = ref(false)
  const conversations = ref<ConversationSummary[]>([])
  const listLoading = ref(false)
  const listLoaded = ref(false)

  const activeId = ref<string | null>(null)
  const detail = shallowRef<ConversationDetail | null>(null)
  const detailLoading = ref(false)
  const live = shallowRef<LiveTurn | null>(null)
  const optimistic = shallowRef<OptimisticMessage | null>(null)
  const loadingOlder = ref(false)

  const sending = ref(false)
  const stopping = ref(false)
  const approving = ref(false)
  const savingPreferences = ref(false)

  // Which conversation an invocation belongs to: a stream event names only its invocation.
  const invocations = new Map<string, string>()

  function remember (invocationId: string | null | undefined, conversationId: string): void {
    if (invocationId) {
      invocations.set(invocationId, conversationId)
    }
  }

  const status = computed(() => live.value?.status ?? detail.value?.status ?? null)
  const busy = computed(() => sending.value || isBusyStatus(status.value))
  const awaitingApproval = computed(() => status.value === 'awaiting_approval')
  const compacting = computed(() => live.value?.compacting === true || status.value === 'compacting')
  const pendingApprovals = computed<PendingApproval[]>(() => {
    const stored = detail.value?.pending_approvals ?? []
    return stored.length > 0 ? stored : (live.value?.approvals ?? [])
  })
  const configured = computed(() => info.value?.provider.configured === true)
  const autoApprove = computed(() => info.value?.preferences.auto_approve === true)
  const hasMore = computed(() => detail.value?.has_more === true && Boolean(detail.value.cursor))

  function alertError (error: unknown): void {
    alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
  }

  function patchRow (id: string, patch: Partial<ConversationSummary>): void {
    const index = conversations.value.findIndex(row => row.id === id)
    if (index !== -1) {
      conversations.value[index] = { ...conversations.value[index]!, ...patch }
    }
  }

  function upsertRow (row: ConversationSummary): void {
    const summary: ConversationSummary = { id: row.id, title: row.title, status: row.status, created_at: row.created_at, updated_at: row.updated_at }
    if (row.allowed_tools !== undefined) {
      summary.allowed_tools = row.allowed_tools
    }
    if (row.allowed_tool_grants !== undefined) {
      summary.allowed_tool_grants = row.allowed_tool_grants
    }
    const index = conversations.value.findIndex(item => item.id === row.id)
    if (index === -1) {
      conversations.value = [summary, ...conversations.value]
    } else {
      conversations.value[index] = summary
    }
  }

  function setOptimistic (message: OptimisticMessage | null): void {
    if (optimistic.value !== message) {
      revoke(optimistic.value)
    }
    optimistic.value = message
  }

  /** Takes a stored conversation: the live turn stays only while a turn still runs. */
  function applyDetail (read: ConversationDetail): void {
    if (read.id !== activeId.value) {
      return
    }
    const next = mergeNewestPage(detail.value, read)
    detail.value = next
    remember(next.invocation_id, next.id)
    upsertRow(next)
    const sent = optimistic.value
    if (sent && next.messages.some(message => message.role === 'user' && (sent.afterId === null || message.id > sent.afterId))) {
      setOptimistic(null)
    }
    if (isBusyStatus(next.status)) {
      if (live.value) {
        live.value = { ...live.value, status: null }
      }
    } else {
      live.value = null
      if (sent && next.status === 'failed') {
        setOptimistic(null)
      }
    }
  }

  async function loadInfo (): Promise<void> {
    infoLoading.value = true
    try {
      info.value = await getConsole()
    } catch (error) {
      alertError(error)
    } finally {
      infoLoading.value = false
    }
  }

  async function loadList ({ silent = false }: { silent?: boolean } = {}): Promise<void> {
    if (!silent) {
      listLoading.value = true
    }
    try {
      conversations.value = await listConversations()
      listLoaded.value = true
    } catch (error) {
      if (!silent) {
        alertError(error)
      }
    } finally {
      listLoading.value = false
    }
  }

  // Only the latest read of the open conversation may write it (a poll and an event refetch can overlap).
  let latestRead = 0

  async function refresh (id: string): Promise<boolean> {
    const read = ++latestRead
    try {
      const next = await getConversation(id)
      if (read === latestRead) {
        applyDetail(next)
      }
      return true
    } catch {
      return false
    }
  }

  /**
   * Reads the page before the oldest message shown (the user scrolled to the top of the thread) and puts it above. Resolves `false` when
   * there is nothing older, a read already runs, or the conversation changed meanwhile.
   */
  async function loadOlder (): Promise<boolean> {
    const current = detail.value
    const cursor = current?.cursor
    if (!current || current.has_more !== true || !cursor || loadingOlder.value) {
      return false
    }
    loadingOlder.value = true
    try {
      const page = await getMessages(current.id, cursor)
      const now = detail.value
      if (!now || now.id !== current.id || now.cursor !== cursor) {
        return false
      }
      const shown = new Set(now.messages.map(message => message.id))
      detail.value = {
        ...now,
        messages: [...page.messages.filter(message => !shown.has(message.id)), ...now.messages],
        has_more: page.has_more,
        cursor: page.cursor ?? cursor,
        compactions: mergeCompactions(now.compactions, page.compactions),
      }
      return true
    } catch (error) {
      if (activeId.value === current.id) {
        alertError(error)
      }
      return false
    } finally {
      loadingOlder.value = false
    }
  }

  /** Opens a conversation (`null`: the new-conversation screen). Resolves `false` when it cannot be read. */
  async function open (id: string | null): Promise<boolean> {
    if (id !== null && id === activeId.value && detail.value?.id === id) {
      return true
    }
    activeId.value = id
    live.value = null
    setOptimistic(null)
    detail.value = null
    if (id === null) {
      return true
    }
    detailLoading.value = true
    const read = ++latestRead
    try {
      const next = await getConversation(id)
      if (read === latestRead) {
        applyDetail(next)
      }
      return true
    } catch (error) {
      if (read === latestRead && activeId.value === id) {
        alertError(error)
        activeId.value = null
      }
      return false
    } finally {
      if (read === latestRead) {
        detailLoading.value = false
      }
    }
  }

  /**
   * Sends a message (a new conversation when none is open). Resolves the id of a conversation it created (the page navigates to it),
   * `true` when sent into the open one, `false` when the request failed (the composer gives the text back).
   */
  async function send (text: string, images: File[] = []): Promise<string | boolean> {
    const message = text.trim()
    if ((message === '' && images.length === 0) || sending.value) {
      return false
    }
    sending.value = true
    const id = activeId.value
    setOptimistic({ content: message, images: images.map(file => objectUrl(file)).filter(Boolean), afterId: detail.value?.messages.at(-1)?.id ?? null })
    try {
      if (id === null) {
        const created = await createConversation({ message, images })
        activeId.value = created.id
        live.value = emptyLive(created.invocation_id, null)
        applyDetail(created)
        return created.id
      }
      const invocationId = await sendMessage(id, { message, images })
      remember(invocationId, id)
      if (activeId.value === id) {
        live.value = emptyLive(invocationId, 'queued')
        patchRow(id, { status: 'queued' })
      }
      return true
    } catch (error) {
      setOptimistic(null)
      alertError(error)
      return false
    } finally {
      sending.value = false
    }
  }

  /**
   * Runs the failed turn again (Retry): the backend takes its stored message and images back and sends them as a new turn,
   * so the conversation keeps the message once. The message stays on screen meanwhile.
   */
  async function retry (): Promise<boolean> {
    const id = activeId.value
    const messages = detail.value?.messages ?? []
    const last = messages.at(-1)
    if (id === null || sending.value || last?.role !== 'user') {
      return false
    }
    sending.value = true
    try {
      const invocationId = await retryConversation(id)
      // The backend took the message back; it shows as sent until the new turn stores it.
      if (activeId.value === id && detail.value) {
        detail.value = { ...detail.value, status: 'queued', messages: messages.slice(0, -1) }
        setOptimistic({ content: last.content, images: last.attachments.map(file => file.url), afterId: messages.at(-2)?.id ?? null })
      }
      remember(invocationId, id)
      if (activeId.value === id) {
        live.value = emptyLive(invocationId, 'queued')
        patchRow(id, { status: 'queued' })
      }
      return true
    } catch (error) {
      alertError(error)
      return false
    } finally {
      sending.value = false
    }
  }

  async function stop (): Promise<void> {
    const id = activeId.value
    if (!id || stopping.value) {
      return
    }
    stopping.value = true
    try {
      const summary = await stopConversation(id)
      patchRow(id, { status: summary.status })
      if (activeId.value === id && live.value) {
        live.value = { ...live.value, status: summary.status }
      }
      await refresh(id)
    } catch (error) {
      alertError(error)
    } finally {
      stopping.value = false
    }
  }

  async function compact (): Promise<boolean> {
    const id = activeId.value
    if (!id) {
      return false
    }
    try {
      const invocationId = await compactConversation(id)
      remember(invocationId, id)
      if (activeId.value === id) {
        live.value = { ...emptyLive(invocationId, 'compacting'), compacting: true }
        patchRow(id, { status: 'compacting' })
      }
      return true
    } catch (error) {
      alertError(error)
      return false
    }
  }

  /**
   * Sends the decisions on the waiting calls; `reasons` (rejected calls only) tell the agent why or what to do instead; `allow` (approved
   * calls) also allows their tools for the rest of the conversation, which the stored conversation then lists.
   */
  async function approve (decisions: Record<string, boolean>, reasons: Record<string, string> = {}, allow: string[] = []): Promise<boolean> {
    const id = activeId.value
    if (!id || approving.value) {
      return false
    }
    approving.value = true
    try {
      const invocationId = await sendApprovals(id, decisions, reasons, allow)
      remember(invocationId, id)
      if (activeId.value === id) {
        if (detail.value) {
          detail.value = { ...detail.value, pending_approvals: [] }
        }
        live.value = emptyLive(invocationId, 'queued')
        patchRow(id, { status: 'queued' })
        if (allow.length > 0) {
          void refresh(id)
        }
      }
      return true
    } catch (error) {
      alertError(error)
      return false
    } finally {
      approving.value = false
    }
  }

  /** Stops allowing a tool in the open conversation: the agent asks again before it runs it. */
  async function revokeTool (tool: string): Promise<boolean> {
    const id = activeId.value
    const current = detail.value?.allowed_tools ?? []
    if (!id || !current.includes(tool)) {
      return false
    }
    const remaining = current.filter(name => name !== tool)
    try {
      const summary = await updateAllowedTools(id, remaining)
      const allowed = summary.allowed_tools ?? remaining
      const grants = summary.allowed_tool_grants ?? (detail.value?.allowed_tool_grants ?? []).filter(grant => allowed.includes(grant.tool))
      patchRow(id, { allowed_tools: allowed, allowed_tool_grants: grants })
      if (detail.value?.id === id) {
        detail.value = { ...detail.value, allowed_tools: allowed, allowed_tool_grants: grants }
      }
      return true
    } catch (error) {
      alertError(error)
      return false
    }
  }

  async function rename (id: string, title: string): Promise<boolean> {
    try {
      const summary = await renameConversation(id, title)
      patchRow(id, { title: summary.title ?? title.trim() })
      if (detail.value?.id === id) {
        detail.value = { ...detail.value, title: summary.title ?? title.trim() }
      }
      return true
    } catch (error) {
      alertError(error)
      return false
    }
  }

  async function remove (id: string): Promise<boolean> {
    try {
      await deleteConversation(id)
      conversations.value = conversations.value.filter(row => row.id !== id)
      if (activeId.value === id) {
        await open(null)
      }
      return true
    } catch (error) {
      alertError(error)
      return false
    }
  }

  /** Turns the user's auto-approve on or off: every tool call then runs without an approval card (from the agent's next call). */
  async function setAutoApprove (value: boolean): Promise<boolean> {
    const current = info.value
    if (!current || savingPreferences.value) {
      return false
    }
    savingPreferences.value = true
    try {
      const preferences = await updatePreferences({ auto_approve: value })
      info.value = { ...(info.value ?? current), preferences }
      return true
    } catch (error) {
      alertError(error)
      return false
    } finally {
      savingPreferences.value = false
    }
  }

  /** One realtime event: routed to its conversation by the invocation id (console events name both). */
  function onEvent ({ name, event }: AiConsoleEventPayload): void {
    const { own, type } = eventType(name)
    const invocationId = typeof event.invocation_id === 'string' ? event.invocation_id : null
    let conversationId: string | undefined
    if (own && typeof event.conversation_id === 'string') {
      conversationId = event.conversation_id
      remember(invocationId, conversationId)
    } else if (invocationId) {
      conversationId = invocations.get(invocationId)
    }
    if (!conversationId) {
      return
    }

    if (own) {
      const rowStatus = statusFromOwnEvent(type, event)
      if (rowStatus) {
        patchRow(conversationId, { status: rowStatus })
      }
      if (type === 'conversation_updated' && typeof event.title === 'string') {
        patchRow(conversationId, { title: event.title })
      }
    }

    if (conversationId !== activeId.value) {
      if (own && ['turn_finished', 'compaction_finished', 'conversation_updated'].includes(type)) {
        void loadList({ silent: true })
      }
      return
    }

    // A late stream event of an earlier turn of this conversation.
    if (!own && live.value?.invocationId && invocationId && live.value.invocationId !== invocationId) {
      return
    }

    const { live: next, effect } = reduceLiveEvent(live.value ?? emptyLive(invocationId), name, event)
    live.value = next
    if (effect.title !== undefined && detail.value) {
      detail.value = { ...detail.value, title: effect.title }
    }
    if (effect.refetch) {
      void refresh(conversationId)
    }
    if (effect.refetchList) {
      void loadList({ silent: true })
    }
  }

  useAppEvent('ai-console-event', onEvent)

  // Fallback while a turn runs: poll every 3 s when the socket is not connected; with it, a slow heartbeat in case an event was lost.
  let pollTimer: ReturnType<typeof setInterval> | null = null
  let ticks = 0

  function socketConnected (): boolean {
    return echoClient.connection?.state === 'connected'
  }

  function stopPolling (): void {
    if (pollTimer) {
      clearInterval(pollTimer)
      pollTimer = null
    }
  }

  watch([() => isBusyStatus(status.value), activeId], ([running, id]) => {
    stopPolling()
    if (!running || !id) {
      return
    }
    ticks = 0
    pollTimer = setInterval(() => {
      ticks += 1
      if (!socketConnected() || ticks % HEARTBEAT_TICKS === 0) {
        void refresh(id)
      }
    }, POLL_INTERVAL)
  })

  /** The page left: stop polling and forget the open conversation (the list stays for the next visit). */
  function close (): void {
    stopPolling()
    activeId.value = null
    detail.value = null
    live.value = null
    setOptimistic(null)
  }

  return {
    info,
    infoLoading,
    conversations,
    listLoading,
    listLoaded,
    activeId,
    detail,
    detailLoading,
    live,
    optimistic,
    loadingOlder,
    hasMore,
    sending,
    stopping,
    approving,
    savingPreferences,
    status,
    busy,
    awaitingApproval,
    compacting,
    pendingApprovals,
    configured,
    autoApprove,
    loadInfo,
    loadList,
    open,
    refresh,
    loadOlder,
    send,
    retry,
    stop,
    compact,
    approve,
    revokeTool,
    rename,
    remove,
    setAutoApprove,
    onEvent,
    close,
  }
})
