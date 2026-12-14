import type { ActivityCall, ActivityStatus, ConversationCompaction, ConversationFile, ConversationMessage, ConversationStatus, ConversationSummary, PendingApproval, ToolCall } from './ai-console.api'

// Pure rules of the AI Console thread: plain-language tool labels, the grouping of a turn's steps into text and quiet tool lines, where a
// compaction divider goes, the sidebar date groups and the composer's image limits. No Vue, no i18n instance: the caller passes `t`.

export type Translate = (key: string, options?: Record<string, unknown>) => string

/** The prefix laravel/ai gives MCP tool names in live events (the stored messages come without it). */
const MCP_PREFIX = 'mcp_tools_'

export function stripMcpPrefix (name: string): string {
  return name.startsWith(MCP_PREFIX) ? name.slice(MCP_PREFIX.length) : name
}

/** Tools with a plain-language name (`label`, a noun) and what the line says while one runs (`active`). */
const TOOL_KEYS: Readonly<Record<string, string>> = {
  project_list: 'projectList',
  project_get: 'projectGet',
  app_health_check: 'appHealthCheck',
  container_service_logs: 'containerServiceLogs',
  deploy_log_get: 'deployLogGet',
  task_get: 'taskGet',
  domain_list: 'domainList',
  domain_create: 'domainCreate',
  ssl_cert_request: 'sslCertRequest',
  search_tools: 'searchTools',
  ssh_run: 'sshRun',
  ask_user: 'askUser',
}

/** The agent's question tool: its call shows as the choices card under the answer, never in a tool group. */
export const ASK_USER = 'ask_user'

export function isAskUser (tool: string): boolean {
  return stripMcpPrefix(tool) === ASK_USER
}

/** `execute_tools` runs catalog tools (`{ calls: [{ name, arguments }] }`): the line names those, not the wrapper. */
export function innerToolNames (tool: string, args: Record<string, unknown> | null | undefined): string[] {
  const name = stripMcpPrefix(tool)
  if (name !== 'execute_tools' || !args) {
    return [name]
  }
  const calls = Array.isArray(args.calls) ? args.calls : []
  const names = calls
    .map(call => (typeof call === 'object' && call !== null ? (call as { name?: unknown }).name : undefined))
    .filter((inner): inner is string => typeof inner === 'string' && inner !== '')
    .map(inner => stripMcpPrefix(inner))
  if (names.length > 0) {
    return names
  }
  const single = typeof args.name === 'string' ? args.name : (typeof args.tool === 'string' ? args.tool : '')
  return single ? [stripMcpPrefix(single)] : [name]
}

function spaced (name: string): string {
  return name.replaceAll('_', ' ').trim()
}

export function toolLabel (name: string, t: Translate): string {
  const key = TOOL_KEYS[name]
  return key ? t(`heading.aiConsole.tool.${key}.label`) : spaced(name)
}

/** "Reading container logs…": the running call in the present tense. */
export function toolActiveLabel (name: string, t: Translate): string {
  const key = TOOL_KEYS[name]
  return key ? t(`heading.aiConsole.tool.${key}.active`) : t('heading.aiConsole.tools.runningTool', { label: spaced(name) })
}

const IMAGE_MARKER = /\s*\[image:(?:upload|tool)-[0-9a-f-]{36}\.(?:png|jpg|gif|webp)\]/gi

/** A tool result names its images as `[image:tool-<uuid>.png]`; the API resolves them to `images`, so the text drops the markers. */
export function stripImageMarkers (text: string): string {
  return text.replaceAll(IMAGE_MARKER, '').trim()
}

/** The first line of a result with text, cut to `max` characters. */
export function resultPreview (result: string | null | undefined, max = 120): string {
  if (!result) {
    return ''
  }
  const line = stripImageMarkers(result).split('\n').map(part => part.trim()).find(part => part !== '') ?? ''
  return line.length > max ? `${line.slice(0, max - 1)}…` : line
}

export type ToolCallState = 'running' | 'done' | 'failed' | 'denied' | 'pending' | 'skipped'

/** One tool call as the thread shows it, from a stored message or from the live stream. */
export interface ToolCallView {
  id: string
  tool: string
  /** The tools it ran: the call itself, or the catalog calls of `execute_tools`. */
  names: string[]
  arguments: Record<string, unknown>
  result: string | null
  images: string[]
  state: ToolCallState
  approvalReason: string | null
  /** The live result was cut to fit one broadcast; the full one comes with the stored message. */
  truncated?: boolean
  /** The stored result is the start of a longer one: opening the call reads the whole one (`source` names it). */
  resultTruncated?: boolean
  /** Where a stored call is kept, to read its whole result. */
  source?: { conversationId: string, messageId: string }
}

export function storedCallState (call: Pick<ToolCall, 'pending' | 'denied' | 'failed' | 'result'>): ToolCallState {
  if (call.pending) {
    return 'pending'
  }
  if (call.denied) {
    return 'denied'
  }
  if (call.failed) {
    return 'failed'
  }
  return call.result === null ? 'skipped' : 'done'
}

export function toolCallView (call: ToolCall, source?: { conversationId: string, messageId: string }): ToolCallView {
  const view: ToolCallView = {
    id: call.id,
    tool: call.tool,
    names: innerToolNames(call.tool, call.arguments),
    arguments: call.arguments ?? {},
    result: call.result === null ? null : stripImageMarkers(call.result),
    images: call.images ?? [],
    state: storedCallState(call),
    approvalReason: call.approval_reason,
  }
  if (call.result_truncated === true) {
    view.resultTruncated = true
  }
  if (source) {
    view.source = source
  }
  return view
}

/** One step of a turn as the grouping reads it (stored or live). */
export interface StepInput {
  content: string
  reasoning: string
  calls: ToolCallView[]
  /** Live only: the text or the reasoning of this step is still streaming. */
  streamingText?: boolean
  streamingReasoning?: boolean
}

export type TurnBlock
  = | { kind: 'reasoning', key: string, text: string, streaming: boolean }
    | { kind: 'text', key: string, text: string, streaming: boolean }
    | { kind: 'tools', key: string, calls: ToolCallView[], images: string[] }

/**
 * Orders a turn: per step its reasoning, its text, then its tool calls. Every tool call between two texts joins ONE tool group (a step
 * with only reasoning and calls continues the group, its reasoning joins the reasoning before the group), so a run of checks is one line.
 */
export function buildTurnBlocks (steps: StepInput[]): TurnBlock[] {
  const blocks: TurnBlock[] = []
  let counter = 0
  const key = (kind: string) => `${kind}-${counter++}`

  for (const input of steps) {
    // `ask_user` is answered on its card, not read in a tool group.
    const step = { ...input, calls: input.calls.filter(call => !isAskUser(call.tool)) }
    const text = step.content ?? ''
    const reasoning = step.reasoning ?? ''
    const last = blocks.at(-1)
    const continuesGroup = last?.kind === 'tools' && text.trim() === '' && step.calls.length > 0

    if (reasoning.trim() !== '' || step.streamingReasoning) {
      const groupIndex = continuesGroup ? blocks.length - 1 : -1
      const before = groupIndex > 0 ? blocks[groupIndex - 1] : (continuesGroup ? undefined : last)
      if (before?.kind === 'reasoning') {
        before.text = before.text ? `${before.text}\n\n${reasoning}` : reasoning
        before.streaming = Boolean(step.streamingReasoning)
      } else if (continuesGroup) {
        blocks.splice(groupIndex, 0, { kind: 'reasoning', key: key('reasoning'), text: reasoning, streaming: Boolean(step.streamingReasoning) })
      } else {
        blocks.push({ kind: 'reasoning', key: key('reasoning'), text: reasoning, streaming: Boolean(step.streamingReasoning) })
      }
    }

    if (text.trim() !== '') {
      blocks.push({ kind: 'text', key: key('text'), text, streaming: Boolean(step.streamingText) })
    }

    if (step.calls.length > 0) {
      const tail = blocks.at(-1)
      if (tail?.kind === 'tools') {
        tail.calls.push(...step.calls)
        tail.images.push(...step.calls.flatMap(call => call.images))
      } else {
        blocks.push({ kind: 'tools', key: key('tools'), calls: [...step.calls], images: step.calls.flatMap(call => call.images) })
      }
    }
  }
  return blocks
}

export type ToolGroupTone = 'running' | 'done' | 'error' | 'waiting'

export interface ToolGroupSummary {
  text: string
  tone: ToolGroupTone
}

/** "Checked 3 things: projects, container logs, deploy log", "Reading container logs…", "… · 1 failed". */
export function summarizeToolGroup (calls: ToolCallView[], t: Translate): ToolGroupSummary {
  const running = calls.find(call => call.state === 'running')
  if (running) {
    const name = running.names.at(-1) ?? running.tool
    return { text: t('heading.aiConsole.tools.running', { label: toolActiveLabel(name, t) }), tone: 'running' }
  }

  const names = calls.flatMap(call => call.names)
  const labels = [...new Set(names.map(name => toolLabel(name, t)))]
  const parts = [t('heading.aiConsole.tools.checked', { count: names.length, labels: labels.join(', ') })]
  const count = (state: ToolCallState) => calls.filter(call => call.state === state).length
  const failed = count('failed')
  const denied = count('denied')
  const pending = count('pending')
  if (failed > 0) {
    parts.push(t('heading.aiConsole.tools.failed', { count: failed }))
  }
  if (denied > 0) {
    parts.push(t('heading.aiConsole.tools.denied', { count: denied }))
  }
  if (pending > 0) {
    parts.push(t('heading.aiConsole.tools.waiting', { count: pending }))
  }
  let tone: ToolGroupTone = 'done'
  if (failed > 0) {
    tone = 'error'
  } else if (pending > 0) {
    tone = 'waiting'
  }
  return { text: parts.join(' · '), tone }
}

/** One option of an `ask_user` question: the chip text, the text sent when picked, a short explanation. */
export interface ChoiceOption {
  label: string
  value: string
  description: string
}

/** One `ask_user` question as the choices card asks it. */
export interface ChoiceQuestion {
  question: string
  options: ChoiceOption[]
  multiSelect: boolean
  allowOther: boolean
}

function trimmed (value: unknown): string {
  return typeof value === 'string' ? value.trim() : ''
}

/** The questions of an `ask_user` call (its arguments, as the backend checked them); `null` when there is none to ask. */
export function parseChoiceQuestions (args: Record<string, unknown> | null | undefined): ChoiceQuestion[] | null {
  const list = Array.isArray(args?.questions) ? args.questions : []
  const questions: ChoiceQuestion[] = []
  for (const item of list) {
    if (typeof item !== 'object' || item === null) {
      continue
    }
    const raw = item as Record<string, unknown>
    const options: ChoiceOption[] = (Array.isArray(raw.options) ? raw.options : [])
      .filter((option): option is Record<string, unknown> => typeof option === 'object' && option !== null)
      .map(option => ({ label: trimmed(option.label), value: trimmed(option.value) || trimmed(option.label), description: trimmed(option.description) }))
      .filter(option => option.label !== '')
    const question = trimmed(raw.question)
    if (question !== '' && options.length > 0) {
      questions.push({ question, options, multiSelect: raw.multi_select === true, allowOther: raw.allow_other !== false })
    }
  }
  return questions.length > 0 ? questions : null
}

/** The result `ask_user` answers once the questions are shown (`AskUser::SHOWN`); a refused call answers `{"error": …}`. */
function shown (call: Pick<ToolCall, 'result' | 'failed' | 'denied'>): boolean {
  return !call.failed && !call.denied && typeof call.result === 'string' && call.result.startsWith('Shown to the user')
}

/**
 * The questions the conversation waits on: the newest message is an answer whose last step showed `ask_user` questions. Any newer
 * message (the user's reply) ends them.
 */
export function openQuestions (messages: Pick<ConversationMessage, 'role' | 'steps'>[]): ChoiceQuestion[] | null {
  const last = messages.at(-1)
  if (last?.role !== 'assistant') {
    return null
  }
  const step = last.steps.at(-1)
  const call = step?.tool_calls.find(item => isAskUser(item.tool) && shown(item))
  return call ? parseChoiceQuestions(call.arguments) : null
}

/** The user message the answers make: one question answers with its value(s); several answer one line each, "Question — answer". */
export function composeChoiceAnswer (questions: ChoiceQuestion[], answers: string[][]): string {
  const joined = questions.map((_, index) => (answers[index] ?? []).map(value => value.trim()).filter(Boolean).join(', '))
  if (questions.length === 1) {
    return joined[0] ?? ''
  }
  return questions.map((question, index) => `${question.question} — ${joined[index] ?? ''}`).join('\n')
}

/** The arguments a person recognises a call by (project, domain, ...), at most three, as plain values. */
const KEY_ARGUMENTS = ['name', 'project', 'username', 'domain', 'service', 'path', 'branch']

export function keyArguments (args: Record<string, unknown> | null | undefined): string[] {
  if (!args) {
    return []
  }
  const source = Array.isArray(args.calls) && typeof args.calls[0] === 'object' && args.calls[0] !== null
    ? ((args.calls[0] as { arguments?: Record<string, unknown> }).arguments ?? {})
    : args
  return KEY_ARGUMENTS
    .map(key => source[key])
    .filter((value): value is string | number => (typeof value === 'string' && value !== '') || typeof value === 'number')
    .map(String)
    .slice(0, 3)
}

/** "add domain · shop · example.com": what an approval asks for, in plain words. */
export function approvalTitle (approval: Pick<PendingApproval, 'tool' | 'arguments'>, t: Translate): string {
  const names = innerToolNames(approval.tool, approval.arguments)
  const label = [...new Set(names.map(name => toolLabel(name, t)))].join(', ')
  return [label, ...keyArguments(approval.arguments)].join(' · ')
}

export function prettyArguments (args: unknown): string {
  try {
    return JSON.stringify(args ?? {}, null, 2)
  } catch {
    return String(args)
  }
}

/**
 * Where the "Earlier messages summarized" dividers go: after the message a compaction ran through, or at the top when that message is
 * no longer in the list (it was cut) or the compaction names none.
 */
export function placeCompactions (
  messages: Pick<ConversationMessage, 'id'>[],
  compactions: ConversationCompaction[],
): { top: ConversationCompaction[], after: Record<string, ConversationCompaction[]> } {
  const ids = new Set(messages.map(message => message.id))
  const top: ConversationCompaction[] = []
  const after: Record<string, ConversationCompaction[]> = {}
  for (const compaction of compactions) {
    const through = compaction.through_message_id
    if (through !== null && ids.has(through)) {
      ;(after[through] ??= []).push(compaction)
    } else {
      top.push(compaction)
    }
  }
  return { top, after }
}

const BUSY: ReadonlySet<ConversationStatus> = new Set(['queued', 'running', 'compacting'])

/** A turn or a compaction runs: the composer stops, the sidebar spins. */
export function isBusyStatus (status: ConversationStatus | null | undefined): boolean {
  return status !== null && status !== undefined && BUSY.has(status)
}

export type ConversationGroupKey = 'today' | 'yesterday' | 'week' | 'older'

export interface ConversationGroup {
  key: ConversationGroupKey
  items: ConversationSummary[]
}

const GROUP_ORDER: readonly ConversationGroupKey[] = ['today', 'yesterday', 'week', 'older']

/**
 * The sidebar sections by the last activity, in local time: Today, Yesterday, Previous 7 days, Older (empty ones left out, order kept).
 */
export function groupConversations (items: ConversationSummary[], now: Date = new Date()): ConversationGroup[] {
  const startOfToday = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime()
  const startOfYesterday = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 1).getTime()
  const weekAgo = new Date(now.getFullYear(), now.getMonth(), now.getDate() - 7).getTime()
  const groups: Record<ConversationGroupKey, ConversationSummary[]> = { today: [], yesterday: [], week: [], older: [] }
  for (const item of items) {
    const time = new Date(item.updated_at ?? item.created_at ?? 0).getTime()
    if (Number.isNaN(time) || time < weekAgo) {
      groups.older.push(item)
    } else if (time < startOfYesterday) {
      groups.week.push(item)
    } else if (time < startOfToday) {
      groups.yesterday.push(item)
    } else {
      groups.today.push(item)
    }
  }
  return GROUP_ORDER.filter(key => groups[key].length > 0).map(key => ({ key, items: groups[key] }))
}

/** The conversations whose title holds every word of `query` (case-insensitive); an empty query keeps them all. */
export function filterConversations (items: ConversationSummary[], query: string, untitled = ''): ConversationSummary[] {
  const words = query.toLowerCase().split(/\s+/).filter(Boolean)
  if (words.length === 0) {
    return items
  }
  return items.filter(item => {
    const title = (item.title || untitled).toLowerCase()
    return words.every(word => title.includes(word))
  })
}

export const MAX_IMAGES = 4
export const MAX_IMAGE_BYTES = 5 * 1024 * 1024
export const IMAGE_TYPES: ReadonlySet<string> = new Set(['image/png', 'image/jpeg', 'image/gif', 'image/webp'])
export const IMAGE_ACCEPT = [...IMAGE_TYPES].join(',')

export type ImageRejection = 'type' | 'size' | 'count'

/** Which of the `incoming` files the composer takes next to the `current` ones, and why the others are refused (the first reason). */
export function acceptImages (current: File[], incoming: File[]): { accepted: File[], rejected: ImageRejection | null } {
  const accepted: File[] = []
  let rejected: ImageRejection | null = null
  for (const file of incoming) {
    if (!IMAGE_TYPES.has(file.type)) {
      rejected ??= 'type'
    } else if (file.size > MAX_IMAGE_BYTES) {
      rejected ??= 'size'
    } else if (current.length + accepted.length >= MAX_IMAGES) {
      rejected ??= 'count'
    } else {
      accepted.push(file)
    }
  }
  return { accepted, rejected }
}

/** `/compact` typed alone in the composer compacts instead of sending a message. */
export function isCompactCommand (text: string): boolean {
  return text.trim().toLowerCase() === '/compact'
}

export type SwitcherGroupKey = 'today' | 'earlier'

/** The chat switcher's two sections by the last activity, in local time: Today and Earlier (empty ones left out, order kept). */
export function switcherGroups (items: ConversationSummary[], now: Date = new Date()): { key: SwitcherGroupKey, items: ConversationSummary[] }[] {
  const startOfToday = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime()
  const today: ConversationSummary[] = []
  const earlier: ConversationSummary[] = []
  for (const item of items) {
    const time = new Date(item.updated_at ?? item.created_at ?? 0).getTime()
    if (!Number.isNaN(time) && time >= startOfToday) {
      today.push(item)
    } else {
      earlier.push(item)
    }
  }
  return [
    ...(today.length > 0 ? [{ key: 'today' as const, items: today }] : []),
    ...(earlier.length > 0 ? [{ key: 'earlier' as const, items: earlier }] : []),
  ]
}

const ACTIVITY_STATES: Readonly<Record<ActivityStatus, ToolCallState>> = {
  ok: 'done',
  failed: 'failed',
  rejected: 'denied',
  pending: 'pending',
  skipped: 'skipped',
}

/** A call of the Activity tab as a tool call the details read whole (its result comes with them, its arguments cut until then). */
export function activityCallView (call: ActivityCall, conversationId: string): ToolCallView {
  return {
    id: call.id,
    tool: call.tool,
    names: innerToolNames(call.tool, call.arguments),
    arguments: call.arguments ?? {},
    result: null,
    images: [],
    state: ACTIVITY_STATES[call.status] ?? 'skipped',
    approvalReason: call.approval_reason,
    source: { conversationId, messageId: call.message_id },
  }
}

/** "Shell commands · shop · ls": the tools a call ran in plain words and the arguments it is recognised by. */
export function activityTitle (call: Pick<ActivityCall, 'tool' | 'arguments'>, t: Translate): string {
  const label = [...new Set(innerToolNames(call.tool, call.arguments).map(name => toolLabel(name, t)))].join(', ')
  return [label.charAt(0).toUpperCase() + label.slice(1), ...keyArguments(call.arguments)].join(' · ')
}

/** The site preview tool, whose images are screenshots of a site. */
const SITE_PREVIEW = 'panel_site_preview'

/** Where an image of the Files tab came from: "Uploaded by you", "Site preview", or the tool that answered with it. */
export function fileSource (file: Pick<ConversationFile, 'source' | 'tool'>, t: Translate): string {
  if (file.source === 'upload') {
    return t('heading.aiConsole.files.source.upload')
  }
  if (file.tool === SITE_PREVIEW) {
    return t('heading.aiConsole.files.source.sitePreview')
  }
  const tool = file.tool ? toolLabel(stripMcpPrefix(file.tool), t) : ''
  return tool ? t('heading.aiConsole.files.source.tool', { tool }) : t('heading.aiConsole.files.source.unknown')
}
