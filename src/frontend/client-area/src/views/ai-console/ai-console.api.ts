import type { ConsoleSettingsState, ConsoleSkill } from '@/entities/ai-console/ai-console-settings.api'
import { api } from '@/shared/api/client'

export type { ConsoleSkill } from '@/entities/ai-console/ai-console-settings.api'

// The AI Console API (package `panelalpha/ai-console`, `/api/ai-console/*`, session auth). Every answer is `{ data }`; the calls unwrap it.

export type ConversationStatus = 'idle' | 'queued' | 'running' | 'compacting' | 'awaiting_approval' | 'failed'

export type ApprovalMode = 'destructive' | 'always' | 'never'

/** The signed-in user's own console preferences (`PUT /preferences`). */
export interface ConsolePreferences {
  /** Every tool call runs without an approval card, deletes and restores too. */
  auto_approve: boolean
}

/** `GET /ai-console`. */
export interface ConsoleInfo extends ConsoleSettingsState {
  enabled: boolean
  approvals: ApprovalMode
  preferences: ConsolePreferences
  skills: ConsoleSkill[]
}

/** A tool allowed for a conversation and when (`null`: allowed before the time was kept). */
export interface ToolGrant {
  tool: string
  granted_at: string | null
}

/** A row of `GET /conversations` (newest first). */
export interface ConversationSummary {
  id: string
  title: string
  status: ConversationStatus
  created_at: string | null
  updated_at: string | null
  /** Tools the user allowed for this conversation: the agent runs them without asking (absent: none). */
  allowed_tools?: string[]
  /** The same tools with when each was allowed (the Permissions tab). */
  allowed_tool_grants?: ToolGrant[]
}

export interface ToolCall {
  id: string
  tool: string
  arguments: Record<string, unknown>
  result: string | null
  /** `result` is the start of a longer one: the whole one comes from `getToolCall()`. */
  result_truncated?: boolean
  /** URLs of the images the result names (`[image:tool-<uuid>.png]`). */
  images: string[]
  failed: boolean
  denied: boolean
  pending: boolean
  approval_reason: string | null
}

/** One model round trip of a turn: its text, then its tool calls. */
export interface MessageStep {
  content: string
  reasoning: string
  tool_calls: ToolCall[]
}

export interface MessageAttachment {
  name: string
  url: string
}

export interface ConversationMessage {
  id: string
  role: 'user' | 'assistant'
  content: string
  status: 'completed' | 'paused' | 'failed' | string
  error: string | null
  created_at: string | null
  attachments: MessageAttachment[]
  steps: MessageStep[]
  usage: Record<string, unknown>
  /** The turn used every step it had: the user may tell it to go on. */
  step_limit?: boolean
}

export interface ConversationCompaction {
  id: number | string
  trigger: 'auto' | 'in_run' | 'manual'
  through_message_id: string | null
  tokens_before: number
  messages_compacted: number
  summary: string
  created_at: string | null
}

export interface PendingApproval {
  id: string
  tool: string
  arguments: Record<string, unknown>
  reason: string | null
  /** The tool may be allowed for the whole conversation ("Allow … for this chat"); never for deletes and restores. */
  grantable?: boolean
}

export interface ConversationContext {
  tokens: number
  window: number
  compact_at: number
  percent: number
  compactions: number
  input_tokens: number
  output_tokens: number
}

/** A page of the thread, oldest first: it starts at a user message; `cursor` (its oldest message) reads the page before it. */
export interface MessagesPage {
  messages: ConversationMessage[]
  /** Older messages exist before `cursor`. */
  has_more: boolean
  cursor: string | null
  /** The compactions that place in this page (each comes with one page only). */
  compactions: ConversationCompaction[]
}

/** A failed turn's `error_code` when the free PanelAlpha AI's limit for the period is used up. */
export const LIMIT_REACHED = 'panelalpha_ai_limit_reached'

/** `GET /conversations/{id}`: the newest page of the thread with the conversation's state. */
export interface ConversationDetail extends ConversationSummary {
  error: string | null
  /** What the page acts on next to `error` (`LIMIT_REACHED`); absent from an older backend. */
  error_code?: string | null
  /** The failed turn's message offers the upgrade (Community on PanelAlpha's free plan, no demo). */
  upgrade?: boolean
  invocation_id: string | null
  /** Every stored message of the conversation (`messages` is a page of them). */
  message_count?: number
  context: ConversationContext
  messages: ConversationMessage[]
  /** Absent in an answer that carries every message. */
  has_more?: boolean
  cursor?: string | null
  compactions: ConversationCompaction[]
  pending_approvals: PendingApproval[]
}

/** `GET …/messages/{message}/tool-calls/{call}`: one tool call with its whole result (`result_truncated`: cut at 200 KB). */
export interface ToolCallResult {
  id: string
  tool: string
  /** Its whole arguments (the Activity tab carries them cut). */
  arguments?: Record<string, unknown>
  result: string | null
  result_truncated: boolean
  images: string[]
}

/** How a call of the Activity tab ended. */
export type ActivityStatus = 'ok' | 'failed' | 'rejected' | 'pending' | 'skipped'

/**
 * How it was let run: the user approved or rejected it on its card (or it waits), or it ran without asking by the user's auto-approve,
 * a grant of the chat, or because the policy does not ask; `null`: not known (a call from before the console kept it).
 */
export type ActivityDecision = 'approved' | 'rejected' | 'waiting' | 'auto_approved' | 'allowed' | 'not_needed'

/** One tool call of `GET …/activity` (newest first). */
export interface ActivityCall {
  id: string
  message_id: string
  tool: string
  /** Long values come cut; the call's details read them whole. */
  arguments: Record<string, unknown>
  status: ActivityStatus
  decision: ActivityDecision | null
  /** What the user told the agent when they rejected it. */
  reason: string | null
  approval_reason: string | null
  has_images: boolean
  at: string | null
}

export interface ActivityPage {
  data: ActivityCall[]
  meta: { current_page: number, last_page: number, per_page: number, total: number }
}

/** One image of `GET …/files` (newest first): an upload of the user's or an image a tool answered with. */
export interface ConversationFile {
  name: string
  url: string
  source: 'upload' | 'tool'
  /** The tool that answered with it (`panel_site_preview`); `null` for an upload. */
  tool: string | null
  message_id: string
  tool_call_id: string | null
  created_at: string | null
}

/** The text and the images of a message the user sends. */
export interface MessageInput {
  message: string
  images?: File[]
}

const BASE = '/ai-console'

function conversationUrl (id: string): string {
  return `${BASE}/conversations/${encodeURIComponent(id)}`
}

/** `message` and `images[]` as multipart: the backend reads uploaded images only from a form. */
function messageForm (input: MessageInput): FormData {
  const form = new FormData()
  form.append('message', input.message)
  for (const image of input.images ?? []) {
    form.append('images[]', image, image.name)
  }
  return form
}

export async function getConsole (): Promise<ConsoleInfo> {
  const { data } = await api.get<{ data: ConsoleInfo }>(BASE)
  return data.data
}

export async function updatePreferences (input: ConsolePreferences): Promise<ConsolePreferences> {
  const { data } = await api.put<{ data: ConsolePreferences }>(`${BASE}/preferences`, input)
  return data.data
}

export async function listConversations (): Promise<ConversationSummary[]> {
  const { data } = await api.get<{ data: ConversationSummary[] }>(`${BASE}/conversations`)
  return data.data ?? []
}

/** Creates a conversation; with a message it also queues the first turn. */
export async function createConversation (input?: MessageInput): Promise<ConversationDetail> {
  const { data } = input
    ? await api.post<{ data: ConversationDetail }>(`${BASE}/conversations`, messageForm(input))
    : await api.post<{ data: ConversationDetail }>(`${BASE}/conversations`)
  return data.data
}

export async function getConversation (id: string): Promise<ConversationDetail> {
  const { data } = await api.get<{ data: ConversationDetail }>(conversationUrl(id))
  return data.data
}

/** The page of the thread before the message `before` (a page's `cursor`). */
export async function getMessages (id: string, before: string, limit?: number): Promise<MessagesPage> {
  const params: Record<string, string | number> = { before }
  if (limit !== undefined) {
    params.limit = limit
  }
  const { data } = await api.get<{ data: MessagesPage }>(`${conversationUrl(id)}/messages`, { params })
  return data.data
}

/** One stored tool call with its whole result (the thread carries its start only). */
export async function getToolCall (id: string, messageId: string, callId: string): Promise<ToolCallResult> {
  const { data } = await api.get<{ data: ToolCallResult }>(
    `${conversationUrl(id)}/messages/${encodeURIComponent(messageId)}/tool-calls/${encodeURIComponent(callId)}`,
  )
  return data.data
}

export async function renameConversation (id: string, title: string): Promise<ConversationSummary> {
  const { data } = await api.patch<{ data: ConversationSummary }>(conversationUrl(id), { title: title.trim() })
  return data.data
}

/** Sets the tools allowed for the conversation (`PATCH`, the rename endpoint): the remaining ones after a removal. */
export async function updateAllowedTools (id: string, tools: string[]): Promise<ConversationSummary> {
  const { data } = await api.patch<{ data: ConversationSummary }>(conversationUrl(id), { allowed_tools: tools })
  return data.data
}

export async function deleteConversation (id: string): Promise<void> {
  await api.delete(conversationUrl(id))
}

/** Queues a turn (202). 409 while a turn runs, approvals wait or no model is set up. */
export async function sendMessage (id: string, input: MessageInput): Promise<string | null> {
  const { data } = await api.post(`${conversationUrl(id)}/messages`, messageForm(input))
  return invocationOf(data)
}

/** The invocation a 202 answer queued (`{ data: { invocation_id } }`), `null` when the answer names none. */
function invocationOf (body: unknown): string | null {
  const id = (body as { data?: { invocation_id?: unknown } } | null | undefined)?.data?.invocation_id
  return typeof id === 'string' && id !== '' ? id : null
}

/** Runs a failed turn again from its stored message and images (202); answers with its invocation. */
export async function retryConversation (id: string): Promise<string | null> {
  const { data } = await api.post(`${conversationUrl(id)}/retry`)
  return invocationOf(data)
}

/** The longest reason the backend takes for one rejected call. */
export const MAX_REJECT_REASON = 2000

/**
 * `decisions`: tool call id to approve (`true`) or reject (`false`). `reasons`: what the user told the agent about a rejected call (sent
 * only for rejected calls, trimmed, empty ones left out): with a reason the model reads it and continues the turn, without one the turn
 * stops. `allow`: approved calls whose tool is also allowed for the rest of the conversation. Answers with the invocation that
 * continues the turn.
 */
export async function sendApprovals (
  id: string,
  decisions: Record<string, boolean>,
  reasons: Record<string, string> = {},
  allow: string[] = [],
): Promise<string | null> {
  const kept = Object.fromEntries(Object.entries(reasons)
    .filter(([callId]) => decisions[callId] === false)
    .map(([callId, reason]) => [callId, reason.trim().slice(0, MAX_REJECT_REASON)])
    .filter(([, reason]) => reason !== ''))
  const allowed = [...new Set(allow)].filter(callId => decisions[callId] === true)
  const body: { decisions: Record<string, boolean>, reasons?: Record<string, string>, allow?: string[] } = { decisions }
  if (Object.keys(kept).length > 0) {
    body.reasons = kept
  }
  if (allowed.length > 0) {
    body.allow = allowed
  }
  const { data } = await api.post(`${conversationUrl(id)}/approvals`, body)
  return invocationOf(data)
}

export async function stopConversation (id: string): Promise<ConversationSummary> {
  const { data } = await api.post<{ data: ConversationSummary }>(`${conversationUrl(id)}/stop`)
  return data.data
}

/** Manual compaction (202); answers with its invocation. */
export async function compactConversation (id: string): Promise<string | null> {
  const { data } = await api.post(`${conversationUrl(id)}/compact`)
  return invocationOf(data)
}

/** A page of the conversation's tool calls, newest first (`search`: the calls whose tool, arguments or reason hold its words). */
export async function getActivity (id: string, options: { page?: number, perPage?: number, search?: string } = {}): Promise<ActivityPage> {
  const params: Record<string, string | number> = {}
  if (options.page !== undefined) {
    params.page = options.page
  }
  if (options.perPage !== undefined) {
    params.per_page = options.perPage
  }
  const search = options.search?.trim()
  if (search) {
    params.search = search
  }
  const { data } = await api.get<ActivityPage>(`${conversationUrl(id)}/activity`, { params })
  return { data: data.data ?? [], meta: data.meta }
}

/** The conversation's uploads and the images its tools answered with, newest first. */
export async function listFiles (id: string): Promise<ConversationFile[]> {
  const { data } = await api.get<{ data: ConversationFile[] }>(`${conversationUrl(id)}/files`)
  return data.data ?? []
}
