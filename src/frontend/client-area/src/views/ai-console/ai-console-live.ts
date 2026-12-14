import type { StepInput, ToolCallState, ToolCallView } from './ai-console-timeline'
import type { ConversationDetail, ConversationStatus, PendingApproval } from './ai-console.api'
import { innerToolNames, stripImageMarkers, stripMcpPrefix } from './ai-console-timeline'

// The live turn of the open conversation: what the realtime events build until the turn ends and the stored messages replace it.
// Pure reducer, one event at a time. The stored conversation stays the truth; the effect says when to read it again.
//
// Names (see `echo-events.ts`): a laravel/ai stream event under its own `type` (`text_delta`, ...), or a console event `ai_console.<type>`.

/** A live result kept for the details view; the stored message carries the full one (the API cuts at 20000 too). */
const LIVE_RESULT_CHARS = 20_000

export interface LiveStep extends StepInput {
  calls: ToolCallView[]
}

export interface LiveTurn {
  invocationId: string | null
  /** The status the events say, over the stored one until the next read; `null`: the stored one. */
  status: ConversationStatus | null
  steps: LiveStep[]
  approvals: PendingApproval[]
  error: string | null
  /** `turn_finished.error_code` (`LIMIT_REACHED`). */
  errorCode: string | null
  /** `turn_finished.upgrade`: the error offers the upgrade. */
  upgrade: boolean
  compacting: boolean
}

export interface LiveEffect {
  /** Read the conversation again (the turn ended, a compaction ended). */
  refetch: boolean
  /** Read the conversation list again (a title or a status the list shows changed). */
  refetchList: boolean
  title?: string
}

export function emptyLive (invocationId: string | null = null, status: ConversationStatus | null = null): LiveTurn {
  return { invocationId, status, steps: [], approvals: [], error: null, errorCode: null, upgrade: false, compacting: false }
}

/** `ai_console.turn_started` → `{ own: true, type: 'turn_started' }`; `text_delta` → `{ own: false, type: 'text_delta' }`. */
export function eventType (name: string): { own: boolean, type: string } {
  return name.startsWith('ai_console.') ? { own: true, type: name.slice('ai_console.'.length) } : { own: false, type: name }
}

export interface TurnFailure {
  error: string | null
  code: string | null
  upgrade: boolean
}

/** The failed turn's message with its code and upgrade, all from one source: the live turn's event when it has one, else the stored state. */
export function turnFailure (live: LiveTurn | null, detail: Pick<ConversationDetail, 'error' | 'error_code' | 'upgrade'> | null): TurnFailure {
  if (live?.error) {
    return { error: live.error, code: live.errorCode, upgrade: live.upgrade }
  }
  return { error: detail?.error ?? null, code: detail?.error_code ?? null, upgrade: detail?.upgrade === true }
}

/** `turn_finished.status` to the conversation status. */
export function statusAfterTurn (status: unknown): ConversationStatus {
  switch (status) {
    case 'awaiting_approval': {
      return 'awaiting_approval'
    }
    case 'failed': {
      return 'failed'
    }
    default: {
      return 'idle'
    }
  }
}

/** The list status a console event sets (`null`: the event changes none). */
export function statusFromOwnEvent (type: string, event: Record<string, unknown>): ConversationStatus | null {
  switch (type) {
    case 'turn_queued': {
      return 'queued'
    }
    case 'turn_started': {
      return 'running'
    }
    case 'turn_finished': {
      return statusAfterTurn(event.status)
    }
    case 'compaction_started': {
      return 'compacting'
    }
    default: {
      return null
    }
  }
}

function asText (value: unknown): string {
  if (typeof value === 'string') {
    return value
  }
  if (value === null || value === undefined) {
    return ''
  }
  try {
    return JSON.stringify(value)
  } catch {
    return String(value)
  }
}

function asArguments (value: unknown): Record<string, unknown> {
  if (typeof value === 'object' && value !== null && !Array.isArray(value)) {
    return value as Record<string, unknown>
  }
  if (typeof value === 'string') {
    try {
      const parsed: unknown = JSON.parse(value)
      return typeof parsed === 'object' && parsed !== null && !Array.isArray(parsed) ? parsed as Record<string, unknown> : {}
    } catch {
      return {}
    }
  }
  return {}
}

function cloneLive (live: LiveTurn): LiveTurn {
  return {
    ...live,
    approvals: [...live.approvals],
    steps: live.steps.map(step => ({ ...step, calls: step.calls.map(call => ({ ...call })) })),
  }
}

function newStep (): LiveStep {
  return { content: '', reasoning: '', calls: [], streamingText: false, streamingReasoning: false }
}

/** The step the next text or reasoning goes to: a new one after tool calls (a new model round trip), or after text for reasoning. */
function stepFor (live: LiveTurn, kind: 'text' | 'reasoning' | 'tool'): LiveStep {
  let step = live.steps.at(-1)
  const needsNew = !step
    || (kind !== 'tool' && step.calls.length > 0)
    || (kind === 'reasoning' && step.content !== '')
  if (needsNew) {
    step = newStep()
    live.steps.push(step)
  }
  return step!
}

function stopStreaming (live: LiveTurn): void {
  for (const step of live.steps) {
    step.streamingText = false
    step.streamingReasoning = false
  }
}

function resultState (event: Record<string, unknown>): ToolCallState {
  if (event.denied === true) {
    return 'denied'
  }
  return event.successful === false || (typeof event.error === 'string' && event.error !== '') ? 'failed' : 'done'
}

function approvalsOf (value: unknown): PendingApproval[] {
  if (!Array.isArray(value)) {
    return []
  }
  return value
    .filter((item): item is Record<string, unknown> => typeof item === 'object' && item !== null)
    .map(item => ({
      id: asText(item.id),
      tool: stripMcpPrefix(asText(item.tool ?? item.tool_name ?? item.name)),
      arguments: asArguments(item.arguments),
      reason: typeof item.reason === 'string' ? item.reason : null,
    }))
}

/** A console event (`ai_console.<type>`): the turn's status, the end of a turn or a compaction, a new title. */
function reduceOwnEvent (live: LiveTurn, type: string, event: Record<string, unknown>, invocationId: string | null): { live: LiveTurn, effect: LiveEffect } {
  const effect: LiveEffect = { refetch: false, refetchList: false }
  switch (type) {
    case 'turn_queued': {
      live.status = 'queued'
      live.invocationId = invocationId ?? live.invocationId
      break
    }
    case 'turn_started': {
      // A new turn (or the run after approvals): what it shows starts empty.
      const fresh = emptyLive(invocationId ?? live.invocationId, 'running')
      return { live: fresh, effect: { refetch: false, refetchList: false } }
    }
    case 'turn_finished': {
      stopStreaming(live)
      live.status = statusAfterTurn(event.status)
      if (typeof event.error === 'string' && event.error !== '') {
        live.error = event.error
        live.errorCode = typeof event.error_code === 'string' ? event.error_code : null
        live.upgrade = event.upgrade === true
      }
      effect.refetch = true
      effect.refetchList = true
      break
    }
    case 'compaction_started': {
      live.compacting = true
      live.status = live.status === 'running' ? 'running' : 'compacting'
      break
    }
    case 'compaction_finished':
    case 'compaction_failed': {
      live.compacting = false
      effect.refetch = true
      break
    }
    case 'conversation_updated': {
      if (typeof event.title === 'string') {
        effect.title = event.title
      }
      effect.refetchList = true
      break
    }
  }
  return { live, effect }
}

/** A laravel/ai stream event: text, reasoning and tool calls of the running turn. */
function reduceStreamEvent (live: LiveTurn, type: string, event: Record<string, unknown>): { live: LiveTurn, effect: LiveEffect } {
  const effect: LiveEffect = { refetch: false, refetchList: false }
  switch (type) {
    case 'stream_start': {
      live.status = 'running'
      break
    }
    case 'text_start': {
      stepFor(live, 'text').streamingText = true
      break
    }
    case 'text_delta': {
      const step = stepFor(live, 'text')
      step.content += asText(event.delta)
      step.streamingText = true
      break
    }
    case 'text_end': {
      const step = live.steps.at(-1)
      if (step) {
        step.streamingText = false
      }
      break
    }
    case 'reasoning_start': {
      stepFor(live, 'reasoning').streamingReasoning = true
      break
    }
    case 'reasoning_delta': {
      const step = stepFor(live, 'reasoning')
      step.reasoning += asText(event.delta)
      step.streamingReasoning = true
      break
    }
    case 'reasoning_end': {
      for (const step of live.steps) {
        step.streamingReasoning = false
      }
      break
    }
    case 'tool_call': {
      const step = stepFor(live, 'tool')
      step.streamingText = false
      step.streamingReasoning = false
      const id = asText(event.tool_id)
      if (!live.steps.some(item => item.calls.some(call => call.id === id))) {
        const tool = stripMcpPrefix(asText(event.tool_name))
        const args = asArguments(event.arguments)
        step.calls.push({ id, tool, names: innerToolNames(tool, args), arguments: args, result: null, images: [], state: 'running', approvalReason: null })
      }
      break
    }
    case 'tool_result': {
      const id = asText(event.tool_id)
      const call = live.steps.flatMap(step => step.calls).find(item => item.id === id)
      if (call) {
        const result = stripImageMarkers(asText(event.result ?? event.error))
        call.result = result.length > LIVE_RESULT_CHARS ? `${result.slice(0, LIVE_RESULT_CHARS)} … [cut]` : result
        call.state = resultState(event)
        call.truncated = event.truncated === true
      }
      break
    }
    case 'tool_approval_request': {
      live.approvals = approvalsOf(event.approvals)
      live.status = 'awaiting_approval'
      const waiting = new Set(live.approvals.map(approval => approval.id))
      for (const call of live.steps.flatMap(step => step.calls)) {
        if (waiting.has(call.id)) {
          call.state = 'pending'
          call.approvalReason = live.approvals.find(approval => approval.id === call.id)?.reason ?? null
        }
      }
      break
    }
    case 'stream_end': {
      stopStreaming(live)
      break
    }
    case 'error':
    case 'stream_failed': {
      live.error = asText(event.message) || live.error
      stopStreaming(live)
      if (type === 'stream_failed') {
        live.status = 'failed'
        effect.refetch = true
        effect.refetchList = true
      }
      break
    }
  }
  return { live, effect }
}

/** Applies one realtime event of the open conversation to its live turn. */
export function reduceLiveEvent (current: LiveTurn, name: string, event: Record<string, unknown>): { live: LiveTurn, effect: LiveEffect } {
  const live = cloneLive(current)
  const { own, type } = eventType(name)
  if (own) {
    return reduceOwnEvent(live, type, event, typeof event.invocation_id === 'string' ? event.invocation_id : null)
  }
  return reduceStreamEvent(live, type, event)
}
