import { describe, expect, it } from 'vitest'
import { emptyLive, eventType, type LiveTurn, reduceLiveEvent, statusAfterTurn, statusFromOwnEvent, turnFailure } from './ai-console-live'

function run (events: Array<[string, Record<string, unknown>]>, start: LiveTurn = emptyLive('inv')) {
  let live = start
  const effects = []
  for (const [name, event] of events) {
    const result = reduceLiveEvent(live, name, { invocation_id: 'inv', ...event })
    live = result.live
    effects.push(result.effect)
  }
  return { live, effects }
}

describe('eventType', () => {
  it('tells the console events from the stream events', () => {
    expect(eventType('ai_console.turn_started')).toEqual({ own: true, type: 'turn_started' })
    expect(eventType('text_delta')).toEqual({ own: false, type: 'text_delta' })
  })
})

describe('reduceLiveEvent', () => {
  it('accumulates text deltas in the current step', () => {
    const { live } = run([
      ['text_start', {}],
      ['text_delta', { delta: 'Hel' }],
      ['text_delta', { delta: 'lo' }],
    ])
    expect(live.steps).toHaveLength(1)
    expect(live.steps[0]).toMatchObject({ content: 'Hello', streamingText: true })
    expect(run([['text_delta', { delta: 'x' }], ['text_end', {}]]).live.steps[0]!.streamingText).toBe(false)
  })

  it('does not change the turn it was given', () => {
    const start = emptyLive('inv')
    reduceLiveEvent(start, 'text_delta', { delta: 'x' })
    expect(start.steps).toEqual([])
  })

  it('runs a tool call to its result, without the MCP prefix', () => {
    const { live } = run([
      ['text_delta', { delta: 'Checking.' }],
      ['tool_call', { tool_id: 't1', tool_name: 'mcp_tools_container_service_logs', arguments: { name: 'shop' } }],
    ])
    expect(live.steps[0]!.calls[0]).toMatchObject({ id: 't1', tool: 'container_service_logs', names: ['container_service_logs'], state: 'running', arguments: { name: 'shop' } })

    const done = reduceLiveEvent(live, 'tool_result', { tool_id: 't1', tool_name: 'mcp_tools_container_service_logs', result: 'line 1\n[image:tool-0f6c2c8e-1d2b-4a4f-9f0e-6a1f2b3c4d5e.png]', successful: true }).live
    expect(done.steps[0]!.calls[0]).toMatchObject({ state: 'done', result: 'line 1' })

    const failed = reduceLiveEvent(live, 'tool_result', { tool_id: 't1', successful: false, error: 'boom' }).live
    expect(failed.steps[0]!.calls[0]).toMatchObject({ state: 'failed', result: 'boom' })

    const denied = reduceLiveEvent(live, 'tool_result', { tool_id: 't1', successful: false, denied: true }).live
    expect(denied.steps[0]!.calls[0]!.state).toBe('denied')
  })

  it('parses arguments sent as a JSON string and ignores a second tool_call of the same id', () => {
    const { live } = run([
      ['tool_call', { tool_id: 't1', tool_name: 'project_get', arguments: '{"name":"shop"}' }],
      ['tool_call', { tool_id: 't1', tool_name: 'project_get', arguments: '{}' }],
    ])
    expect(live.steps[0]!.calls).toHaveLength(1)
    expect(live.steps[0]!.calls[0]!.arguments).toEqual({ name: 'shop' })
  })

  it('starts a new step when text follows tool calls', () => {
    const { live } = run([
      ['text_delta', { delta: 'A' }],
      ['tool_call', { tool_id: 't1', tool_name: 'project_list', arguments: {} }],
      ['tool_result', { tool_id: 't1', result: '[]', successful: true }],
      ['text_start', {}],
      ['text_delta', { delta: 'B' }],
    ])
    expect(live.steps.map(step => [step.content, step.calls.length])).toEqual([['A', 1], ['B', 0]])
  })

  it('collects reasoning and closes it on reasoning_end', () => {
    const { live } = run([
      ['reasoning_start', {}],
      ['reasoning_delta', { delta: 'Think' }],
      ['reasoning_delta', { delta: 'ing' }],
    ])
    expect(live.steps[0]).toMatchObject({ reasoning: 'Thinking', streamingReasoning: true })
    expect(reduceLiveEvent(live, 'reasoning_end', {}).live.steps[0]!.streamingReasoning).toBe(false)
  })

  it('takes an approval request and marks the waiting call', () => {
    const { live } = run([
      ['tool_call', { tool_id: 't1', tool_name: 'mcp_tools_domain_create', arguments: { domain: 'a.test' } }],
      ['tool_approval_request', { approvals: [{ id: 't1', tool: 'mcp_tools_domain_create', arguments: { domain: 'a.test' }, reason: 'Adds a domain' }] }],
    ])
    expect(live.status).toBe('awaiting_approval')
    expect(live.approvals).toEqual([{ id: 't1', tool: 'domain_create', arguments: { domain: 'a.test' }, reason: 'Adds a domain' }])
    expect(live.steps[0]!.calls[0]).toMatchObject({ state: 'pending', approvalReason: 'Adds a domain' })
  })

  it('asks for a read of the conversation when the turn finishes', () => {
    const { live, effects } = run([
      ['ai_console.turn_started', {}],
      ['text_delta', { delta: 'Done' }],
      ['ai_console.turn_finished', { status: 'completed' }],
    ])
    expect(effects.map(effect => effect.refetch)).toEqual([false, false, true])
    expect(effects[2]!.refetchList).toBe(true)
    expect(live.status).toBe('idle')
    expect(live.steps[0]!.streamingText).toBe(false)

    const failed = run([['ai_console.turn_finished', { status: 'failed', error: 'Model refused' }]]).live
    expect(failed).toMatchObject({ status: 'failed', error: 'Model refused', errorCode: null, upgrade: false })
  })

  it('keeps the code and the upgrade of a spent free limit', () => {
    const { live } = run([['ai_console.turn_finished', { status: 'failed', error: 'The free PanelAlpha AI limit for this period is used up.', error_code: 'panelalpha_ai_limit_reached', upgrade: true }]])
    expect(live).toMatchObject({ status: 'failed', errorCode: 'panelalpha_ai_limit_reached', upgrade: true })
  })

  it('starts empty on turn_started, with its invocation', () => {
    const before = run([['text_delta', { delta: 'old' }]]).live
    const { live } = reduceLiveEvent(before, 'ai_console.turn_started', { invocation_id: 'next' })
    expect(live).toEqual(emptyLive('next', 'running'))
  })

  it('follows a compaction and reads the conversation at its end', () => {
    const started = run([['ai_console.compaction_started', { trigger: 'manual' }]]).live
    expect(started).toMatchObject({ compacting: true, status: 'compacting' })
    const finished = reduceLiveEvent(started, 'ai_console.compaction_finished', { trigger: 'manual', messages_compacted: 4 })
    expect(finished.live.compacting).toBe(false)
    expect(finished.effect.refetch).toBe(true)
  })

  it('passes a new title on', () => {
    const { effects } = run([['ai_console.conversation_updated', { title: 'Sites check' }]])
    expect(effects[0]).toEqual({ refetch: false, refetchList: true, title: 'Sites check' })
  })

  it('fails the turn on stream_failed and keeps a plain error', () => {
    expect(run([['error', { message: 'rate limited' }]]).live).toMatchObject({ error: 'rate limited', status: null })
    const { live, effects } = run([['stream_failed', { message: 'job died' }]])
    expect(live).toMatchObject({ error: 'job died', status: 'failed' })
    expect(effects[0]!.refetch).toBe(true)
  })
})

describe('statuses', () => {
  it('maps the end of a turn and the console events to a list status', () => {
    expect(statusAfterTurn('awaiting_approval')).toBe('awaiting_approval')
    expect(statusAfterTurn('stopped')).toBe('idle')
    expect(statusAfterTurn('failed')).toBe('failed')
    expect(statusFromOwnEvent('turn_queued', {})).toBe('queued')
    expect(statusFromOwnEvent('turn_started', {})).toBe('running')
    expect(statusFromOwnEvent('turn_finished', { status: 'completed' })).toBe('idle')
    expect(statusFromOwnEvent('compaction_started', {})).toBe('compacting')
    expect(statusFromOwnEvent('conversation_updated', {})).toBeNull()
  })
})

describe('turnFailure', () => {
  const stored = { error: 'Stored', error_code: 'panelalpha_ai_limit_reached', upgrade: true }

  it('takes the message, its code and the upgrade from one source: the live event first', () => {
    const live = { ...emptyLive('inv', 'failed'), error: 'Live', errorCode: null, upgrade: false }
    expect(turnFailure(live, stored)).toEqual({ error: 'Live', code: null, upgrade: false })
    expect(turnFailure(emptyLive('inv'), stored)).toEqual({ error: 'Stored', code: 'panelalpha_ai_limit_reached', upgrade: true })
    expect(turnFailure(null, { error: 'Old backend' })).toEqual({ error: 'Old backend', code: null, upgrade: false })
    expect(turnFailure(null, null)).toEqual({ error: null, code: null, upgrade: false })
  })
})
