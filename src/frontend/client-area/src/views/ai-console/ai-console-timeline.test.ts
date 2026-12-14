import type { ConversationCompaction, ConversationMessage, ConversationSummary, ToolCall } from './ai-console.api'
import { describe, expect, it } from 'vitest'
import {
  acceptImages,
  activityCallView,
  activityTitle,
  approvalTitle,
  buildTurnBlocks,
  composeChoiceAnswer,
  fileSource,
  filterConversations,
  groupConversations,
  innerToolNames,
  isBusyStatus,
  isCompactCommand,
  keyArguments,
  MAX_IMAGE_BYTES,
  openQuestions,
  parseChoiceQuestions,
  placeCompactions,
  resultPreview,
  stripImageMarkers,
  summarizeToolGroup,
  switcherGroups,
  toolCallView,
  type ToolCallView,
  toolLabel,
  type Translate,
} from './ai-console-timeline'

// English copy of the keys the module asks for, with i18next-like `{{x}}` interpolation and `_one` / `_other` plurals.
const COPY: Record<string, string> = {
  'heading.aiConsole.tool.projectList.label': 'projects',
  'heading.aiConsole.tool.projectList.active': 'Listing projects',
  'heading.aiConsole.tool.containerServiceLogs.label': 'container logs',
  'heading.aiConsole.tool.containerServiceLogs.active': 'Reading container logs',
  'heading.aiConsole.tool.deployLogGet.label': 'deploy log',
  'heading.aiConsole.tool.domainCreate.label': 'add domain',
  'heading.aiConsole.tools.checked_one': 'Checked {{labels}}',
  'heading.aiConsole.tools.checked_other': 'Checked {{count}} things: {{labels}}',
  'heading.aiConsole.tools.running': '{{label}}…',
  'heading.aiConsole.tools.runningTool': 'Running {{label}}',
  'heading.aiConsole.tools.failed': '{{count}} failed',
  'heading.aiConsole.tools.denied': '{{count}} denied',
  'heading.aiConsole.tools.waiting': '{{count}} waiting for approval',
}

const t: Translate = (key, options = {}) => {
  const count = options.count
  const plural = typeof count === 'number' ? `${key}_${count === 1 ? 'one' : 'other'}` : key
  const template = COPY[plural] ?? COPY[key] ?? key
  return template.replaceAll(/\{\{(\w+)\}\}/g, (_, name: string) => String(options[name] ?? ''))
}

function call (overrides: Partial<ToolCallView> = {}): ToolCallView {
  return { id: 'c', tool: 'project_list', names: ['project_list'], arguments: {}, result: 'ok', images: [], state: 'done', approvalReason: null, ...overrides }
}

describe('tool labels', () => {
  it('names a known tool in plain words and spaces an unknown one', () => {
    expect(toolLabel('project_list', t)).toBe('projects')
    expect(toolLabel('wp_plugin_install', t)).toBe('wp plugin install')
  })

  it('names the catalog tools of execute_tools, without the MCP prefix', () => {
    expect(innerToolNames('mcp_tools_execute_tools', { calls: [{ name: 'domain_create' }, { name: 'mcp_tools_ssl_cert_request' }] }))
      .toEqual(['domain_create', 'ssl_cert_request'])
    expect(innerToolNames('execute_tools', {})).toEqual(['execute_tools'])
    expect(innerToolNames('mcp_tools_project_get', { name: 'shop' })).toEqual(['project_get'])
  })
})

describe('summarizeToolGroup', () => {
  it('sums up a finished group with its labels', () => {
    const calls = [
      call({ id: '1' }),
      call({ id: '2', tool: 'container_service_logs', names: ['container_service_logs'] }),
      call({ id: '3', tool: 'deploy_log_get', names: ['deploy_log_get'] }),
    ]
    expect(summarizeToolGroup(calls, t)).toEqual({ text: 'Checked 3 things: projects, container logs, deploy log', tone: 'done' })
    expect(summarizeToolGroup([call()], t).text).toBe('Checked projects')
  })

  it('says what runs now, in the present tense', () => {
    const calls = [call({ id: '1' }), call({ id: '2', tool: 'container_service_logs', names: ['container_service_logs'], state: 'running', result: null })]
    expect(summarizeToolGroup(calls, t)).toEqual({ text: 'Reading container logs…', tone: 'running' })
    expect(summarizeToolGroup([call({ tool: 'git_pull', names: ['git_pull'], state: 'running' })], t).text).toBe('Running git pull…')
  })

  it('turns to the error tone and counts the failed calls', () => {
    const calls = [call({ id: '1' }), call({ id: '2', state: 'failed' })]
    expect(summarizeToolGroup(calls, t)).toEqual({ text: 'Checked 2 things: projects · 1 failed', tone: 'error' })
  })

  it('counts the denied and the waiting calls', () => {
    const calls = [call({ id: '1', state: 'denied' }), call({ id: '2', state: 'pending', tool: 'domain_create', names: ['domain_create'] })]
    expect(summarizeToolGroup(calls, t)).toEqual({ text: 'Checked 2 things: projects, add domain · 1 denied · 1 waiting for approval', tone: 'waiting' })
  })
})

describe('tool results', () => {
  it('strips the image markers and previews the first line', () => {
    const text = 'Screenshot taken [image:tool-0f6c2c8e-1d2b-4a4f-9f0e-6a1f2b3c4d5e.png]\nsecond'
    expect(stripImageMarkers(text)).toBe('Screenshot taken\nsecond')
    expect(resultPreview(`\n\n${'x'.repeat(200)}`, 10)).toBe(`${'x'.repeat(9)}…`)
    expect(resultPreview(null)).toBe('')
  })

  it('maps a stored call to its view and state', () => {
    const stored: ToolCall = { id: 't1', tool: 'project_get', arguments: { name: 'shop' }, result: 'up [image:tool-0f6c2c8e-1d2b-4a4f-9f0e-6a1f2b3c4d5e.png]', images: ['/api/ai-console/x.png'], failed: false, denied: false, pending: false, approval_reason: null }
    expect(toolCallView(stored)).toMatchObject({ id: 't1', names: ['project_get'], result: 'up', state: 'done', images: ['/api/ai-console/x.png'] })
    expect(toolCallView({ ...stored, pending: true, result: null }).state).toBe('pending')
    expect(toolCallView({ ...stored, denied: true }).state).toBe('denied')
    expect(toolCallView({ ...stored, failed: true }).state).toBe('failed')
    expect(toolCallView({ ...stored, result: null }).state).toBe('skipped')
  })
})

describe('buildTurnBlocks', () => {
  it('orders each step as text then one tool group, and merges the calls between two texts', () => {
    const blocks = buildTurnBlocks([
      { content: 'Let me check.', reasoning: '', calls: [call({ id: '1' })] },
      { content: '', reasoning: '', calls: [call({ id: '2' }), call({ id: '3', images: ['/api/ai-console/a.png'] })] },
      { content: 'All sites are up.', reasoning: '', calls: [] },
    ])
    expect(blocks.map(block => block.kind)).toEqual(['text', 'tools', 'text'])
    const group = blocks[1]!
    expect(group.kind === 'tools' && group.calls.map(item => item.id)).toEqual(['1', '2', '3'])
    expect(group.kind === 'tools' && group.images).toEqual(['/api/ai-console/a.png'])
  })

  it('keeps reasoning of tool-only steps in one line before the group', () => {
    const blocks = buildTurnBlocks([
      { content: '', reasoning: 'first', calls: [call({ id: '1' })] },
      { content: '', reasoning: 'second', calls: [call({ id: '2' })] },
      { content: 'Done', reasoning: '', calls: [] },
    ])
    expect(blocks.map(block => block.kind)).toEqual(['reasoning', 'tools', 'text'])
    expect(blocks[0]!.kind === 'reasoning' && blocks[0]!.text).toBe('first\n\nsecond')
  })

  it('leaves out empty steps and marks a streaming text', () => {
    const blocks = buildTurnBlocks([{ content: '', reasoning: '', calls: [] }, { content: 'Hi', reasoning: '', calls: [], streamingText: true }])
    expect(blocks).toEqual([{ kind: 'text', key: 'text-0', text: 'Hi', streaming: true }])
  })
})

describe('approvals', () => {
  it('names the call in plain words with its key arguments', () => {
    expect(approvalTitle({ tool: 'domain_create', arguments: { name: 'shop', domain: 'example.com', other: 1 } }, t)).toBe('add domain · shop · example.com')
    expect(approvalTitle({ tool: 'execute_tools', arguments: { calls: [{ name: 'domain_create', arguments: { name: 'blog' } }] } }, t)).toBe('add domain · blog')
    expect(keyArguments(null)).toEqual([])
  })
})

describe('placeCompactions', () => {
  const compaction = (id: number, through: string | null): ConversationCompaction => ({ id, trigger: 'auto', through_message_id: through, tokens_before: 1, messages_compacted: 1, summary: 's', created_at: null })

  it('puts a divider after its message, or at the top when the message is gone', () => {
    const result = placeCompactions([{ id: 'm1' }, { id: 'm2' }], [compaction(1, 'm1'), compaction(2, 'gone'), compaction(3, null)])
    expect(Object.keys(result.after)).toEqual(['m1'])
    expect(result.after.m1!.map(item => item.id)).toEqual([1])
    expect(result.top.map(item => item.id)).toEqual([2, 3])
  })
})

describe('conversation list', () => {
  const row = (id: string, updated: string): ConversationSummary => ({ id, title: id, status: 'idle', created_at: updated, updated_at: updated })

  it('groups by Today, Yesterday, Previous 7 days and Older, keeping the order', () => {
    const now = new Date(2026, 10, 24, 15, 0)
    const groups = groupConversations([
      row('a', new Date(2026, 10, 24, 9).toISOString()),
      row('y', new Date(2026, 10, 23, 23).toISOString()),
      row('b', new Date(2026, 10, 22, 9).toISOString()),
      row('e', new Date(2026, 10, 17, 1).toISOString()),
      row('c', new Date(2026, 10, 1, 9).toISOString()),
      row('d', new Date(2026, 10, 24, 1).toISOString()),
      row('f', new Date(2026, 10, 16, 23).toISOString()),
    ], now)
    expect(groups.map(group => [group.key, group.items.map(item => item.id)])).toEqual([
      ['today', ['a', 'd']],
      ['yesterday', ['y']],
      ['week', ['b', 'e']],
      ['older', ['c', 'f']],
    ])
  })

  it('splits the chat switcher into Today and Earlier, keeping the order and leaving an empty one out', () => {
    const now = new Date(2026, 10, 24, 15, 0)
    const groups = switcherGroups([
      row('a', new Date(2026, 10, 24, 9).toISOString()),
      row('y', new Date(2026, 10, 23, 23).toISOString()),
      row('d', new Date(2026, 10, 24, 1).toISOString()),
      { ...row('n', ''), updated_at: null, created_at: null },
    ], now)
    expect(groups.map(group => [group.key, group.items.map(item => item.id)])).toEqual([
      ['today', ['a', 'd']],
      ['earlier', ['y', 'n']],
    ])
    expect(switcherGroups([row('a', new Date(2026, 10, 24, 9).toISOString())], now).map(group => group.key)).toEqual(['today'])
  })

  it('filters by every word of the query in the title, case-insensitive', () => {
    const items = [row('Healthy Sites Check', ''), row('Friendly Hello', ''), { ...row('x', ''), title: '' }]
    expect(filterConversations(items, '').map(item => item.id)).toEqual(['Healthy Sites Check', 'Friendly Hello', 'x'])
    expect(filterConversations(items, '  sites  healthy ').map(item => item.id)).toEqual(['Healthy Sites Check'])
    expect(filterConversations(items, 'HELLO').map(item => item.id)).toEqual(['Friendly Hello'])
    expect(filterConversations(items, 'new', 'New conversation').map(item => item.id)).toEqual(['x'])
  })

  it('knows the busy statuses', () => {
    expect(['queued', 'running', 'compacting'].every(status => isBusyStatus(status as never))).toBe(true)
    expect(isBusyStatus('awaiting_approval')).toBe(false)
    expect(isBusyStatus(null)).toBe(false)
  })
})

describe('composer', () => {
  const file = (name: string, type: string, size = 10) => new File([new Uint8Array(size)], name, { type })

  it('takes up to four PNG/JPG/GIF/WebP images of at most 5 MB', () => {
    expect(acceptImages([], [file('a.png', 'image/png'), file('b.txt', 'text/plain')])).toMatchObject({ accepted: [{ name: 'a.png' }], rejected: 'type' })
    expect(acceptImages([], [file('big.jpg', 'image/jpeg', MAX_IMAGE_BYTES + 1)]).rejected).toBe('size')
    const four = ['1', '2', '3'].map(name => file(`${name}.webp`, 'image/webp'))
    expect(acceptImages(four, [file('4.gif', 'image/gif'), file('5.gif', 'image/gif')])).toMatchObject({ accepted: [{ name: '4.gif' }], rejected: 'count' })
  })

  it('reads /compact as the command', () => {
    expect(isCompactCommand(' /compact ')).toBe(true)
    expect(isCompactCommand('/compact now')).toBe(false)
  })
})

describe('stored tool calls', () => {
  const stored: ToolCall = { id: 't1', tool: 'file_read', arguments: { path: 'a' }, result: 'start', images: [], failed: false, denied: false, pending: false, approval_reason: null }

  it('marks a clipped result and names where the whole one is kept', () => {
    expect(toolCallView(stored)).not.toHaveProperty('resultTruncated')
    expect(toolCallView({ ...stored, result_truncated: true }, { conversationId: 'c1', messageId: 'm1' })).toMatchObject({
      resultTruncated: true, source: { conversationId: 'c1', messageId: 'm1' },
    })
  })
})

describe('ask_user', () => {
  const SHOWN = 'Shown to the user as clickable choices. End your turn now; their answers arrive as the next message.'
  const args = {
    questions: [
      { question: 'Which domain?', options: [{ label: 'shop.example.com' }, { label: 'Free subdomain', value: 'Use a free subdomain', description: 'At once' }] },
      { question: 'Extras?', multi_select: true, allow_other: false, options: [{ label: 'Backups' }, { label: '' }, 'junk'] },
      { question: '', options: [{ label: 'A' }] },
    ],
  }
  const ask = (overrides: Partial<ToolCall> = {}): ToolCall => ({
    id: 'q1', tool: 'ask_user', arguments: args, result: SHOWN, images: [], failed: false, denied: false, pending: false, approval_reason: null, ...overrides,
  })
  const answer = (id: string, calls: ToolCall[]): ConversationMessage => ({
    id, role: 'assistant', content: '', status: 'completed', error: null, created_at: null, attachments: [], usage: {},
    steps: [{ content: 'Done.', reasoning: '', tool_calls: [] }, { content: 'Where should it go?', reasoning: '', tool_calls: calls }],
  })
  const user: ConversationMessage = { id: 'u2', role: 'user', content: 'Use a free subdomain', status: 'completed', error: null, created_at: null, attachments: [], steps: [], usage: {} }

  it('reads the questions the agent asked, defaults included', () => {
    expect(parseChoiceQuestions(args)).toEqual([
      { question: 'Which domain?', multiSelect: false, allowOther: true, options: [
        { label: 'shop.example.com', value: 'shop.example.com', description: '' },
        { label: 'Free subdomain', value: 'Use a free subdomain', description: 'At once' },
      ] },
      { question: 'Extras?', multiSelect: true, allowOther: false, options: [{ label: 'Backups', value: 'Backups', description: '' }] },
    ])
    expect(parseChoiceQuestions({ questions: 'no' })).toBeNull()
    expect(parseChoiceQuestions(null)).toBeNull()
  })

  it('opens the questions of the newest answer only, while no reply follows and the call was shown', () => {
    expect(openQuestions([answer('a1', [ask()])])?.map(question => question.question)).toEqual(['Which domain?', 'Extras?'])
    expect(openQuestions([answer('a1', [ask()]), user])).toBeNull()
    expect(openQuestions([answer('a1', [ask({ result: '{"error":"The questions were not shown: …"}' })])])).toBeNull()
    expect(openQuestions([answer('a1', [ask({ failed: true })])])).toBeNull()
    expect(openQuestions([answer('a1', [])])).toBeNull()
    expect(openQuestions([])).toBeNull()
  })

  it('composes the reply: the value of one question, one line per question for several', () => {
    const questions = parseChoiceQuestions(args)!
    expect(composeChoiceAnswer(questions.slice(0, 1), [['Use a free subdomain']])).toBe('Use a free subdomain')
    expect(composeChoiceAnswer(questions, [['shop.example.com'], ['Backups', ' Staging ']])).toBe('Which domain? — shop.example.com\nExtras? — Backups, Staging')
  })

  it('keeps the call out of the tool groups: the card is its view', () => {
    const blocks = buildTurnBlocks([
      { content: '', reasoning: '', calls: [call({ id: 'x', tool: 'project_list', names: ['project_list'] })] },
      { content: 'Where should it go?', reasoning: '', calls: [call({ id: 'q', tool: 'ask_user', names: ['ask_user'] })] },
    ])
    expect(blocks.map(block => block.kind)).toEqual(['tools', 'text'])
    expect(blocks[0]!.kind === 'tools' && blocks[0]!.calls.map(item => item.id)).toEqual(['x'])
    expect(toolLabel('ask_user', key => key)).toBe('heading.aiConsole.tool.askUser.label')
  })
})

describe('activity and files', () => {
  const t: Translate = (key, options) => (options ? `${key} ${JSON.stringify(options)}` : key)

  it('names a call by its tools and key arguments, and reads it as a stored call', () => {
    const call = {
      id: 'call_1', message_id: 'm1', tool: 'execute_tools', arguments: { calls: [{ name: 'ssh_run', arguments: { name: 'shop' } }] },
      status: 'rejected' as const, decision: 'rejected' as const, reason: 'no', approval_reason: 'Runs.', has_images: false, at: null,
    }
    expect(activityTitle(call, t)).toBe('Heading.aiConsole.tool.sshRun.label · shop')
    expect(activityCallView(call, 'c1')).toMatchObject({
      id: 'call_1', names: ['ssh_run'], state: 'denied', result: null, source: { conversationId: 'c1', messageId: 'm1' },
    })
  })

  it('says where a file came from', () => {
    expect(fileSource({ source: 'upload', tool: null }, t)).toBe('heading.aiConsole.files.source.upload')
    expect(fileSource({ source: 'tool', tool: 'panel_site_preview' }, t)).toBe('heading.aiConsole.files.source.sitePreview')
    expect(fileSource({ source: 'tool', tool: 'mcp_tools_app_health_check' }, t))
      .toBe('heading.aiConsole.files.source.tool {"tool":"heading.aiConsole.tool.appHealthCheck.label"}')
    expect(fileSource({ source: 'tool', tool: null }, t)).toBe('heading.aiConsole.files.source.unknown')
  })
})
