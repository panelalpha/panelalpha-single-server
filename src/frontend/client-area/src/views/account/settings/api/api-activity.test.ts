import type { UserApiActivity } from '@/entities/user-api/user-api.api'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { userApiEntry } from '@/views/account/api-access/user-api-backend'
import { userCallFixture } from '@/views/account/api-access/user-api.fixtures'
import { accessFixture, accessTokenFixture, activityPage, mcpActivityFixture } from '@/entities/api-access/api-access.fixtures'
import { listTokenActivity } from '@/entities/mcp/mcp.api'
import {
  acrossServers,
  activityColumns,
  activityQuery,
  entryOperation,
  entryTokenLabel,
  filterOf,
  filterOptions,
  formatDuration,
  listActivity,
  mcpEntry,
  methodColor,
  operationLabel,
  rememberTokens,
  statusColor,
  statusLabel,
  toolLabel,
} from './api-activity'

vi.mock('@/entities/mcp/mcp.api', () => ({ listTokenActivity: vi.fn() }))

/** A REST row of the user API's log (Settings, API's REST tab), as the pieces read it. */
function restRow (overrides: Partial<UserApiActivity> = {}) {
  return userApiEntry('rest', userCallFixture({ token_id: 1, token_name: 'Deploy', duration_ms: 85, ...overrides }))
}

const t = (key: string, options?: Record<string, unknown>) => (options ? `${key}:${JSON.stringify(options)}` : key)

describe('api-activity rows', () => {
  it('reads an MCP row: a Connect AI token or an OAuth connection', () => {
    expect(mcpEntry(mcpActivityFixture({ status: 'error', error_message: 'Not found' }))).toMatchObject({
      token: { type: 'token', id: 7, engine_id: 1 },
      tokenName: 'Cursor',
      server: '1',
      project: 'shop',
      tool: 'project_list',
      status: 'error',
      error: 'Not found',
      method: null,
    })
    expect(mcpEntry(mcpActivityFixture({ token_type: 'oauth_grant', token_id: 9, token_name: 'Claude' })).token).toEqual({ type: 'grant', id: 9, engine_id: 1 })
    expect(mcpEntry(mcpActivityFixture({ token_id: null })).token).toBeNull()
  })

  it('takes an MCP call\'s Engine for its token\'s, none from a row of no Engine or of a name', () => {
    expect(mcpEntry(mcpActivityFixture({ engine_id: '2' })).token).toEqual({ type: 'token', id: 7, engine_id: 2 })
    expect(mcpEntry(mcpActivityFixture({ engine_id: null })).token).toEqual({ type: 'token', id: 7 })
    expect(mcpEntry(mcpActivityFixture({ engine_id: 'main' })).token).toEqual({ type: 'token', id: 7 })
    expect(mcpEntry(mcpActivityFixture({ engine_id: null })).server).toBeNull()
  })

  it('names an MCP key\'s call by the key\'s id alone, whatever Engine the call reached', () => {
    const entry = mcpEntry(mcpActivityFixture({ token_type: 'user_token', token_id: 12, engine_id: 2 }))

    expect(entry.token).toEqual({ type: 'token', id: 12 })
    expect(entry.server).toBe('2')
  })

  it('reads a REST row with the method upper-cased and the status as text', () => {
    expect(restRow({ method: 'delete', status: '404', engine_id: null })).toMatchObject({
      token: { type: 'token', id: 1 },
      method: 'DELETE',
      path: '/projects',
      operation: 'GET /projects',
      status: '404',
      durationMs: 85,
      server: null,
      tool: null,
    })
  })
})

describe('api-activity columns', () => {
  it('has the MCP and REST columns, a Server column only when the rows went to more than one server', () => {
    const one = [mcpEntry(mcpActivityFixture({ id: 1 })), mcpEntry(mcpActivityFixture({ id: 2 }))]
    expect(activityColumns('mcp', one)).toEqual(['time', 'token', 'tool', 'project', 'status', 'error'])
    expect(activityColumns('mcp', [])).toEqual(['time', 'token', 'tool', 'project', 'status', 'error'])

    const rest = [restRow({ id: 1, engine_id: 1 }), restRow({ id: 2, engine_id: 2 })]
    expect(activityColumns('rest', rest)).toEqual(['time', 'token', 'server', 'method', 'path', 'operation', 'status', 'duration'])
  })

  it('counts a row of no server as a server of its own by default (Community), and takes another rule when given one', () => {
    const mixed = [restRow({ id: 1, engine_id: 1 }), restRow({ id: 2, engine_id: null })]
    expect(acrossServers(mixed)).toBe(true)
    expect(acrossServers([mixed[0]!, mixed[0]!])).toBe(false)
    expect(activityColumns('rest', mixed)).toContain('server')

    const never = vi.fn(() => false)
    expect(activityColumns('rest', mixed, never)).not.toContain('server')
    expect(never).toHaveBeenCalledExactlyOnceWith(mixed)
    expect(activityColumns('mcp', [], () => true)).toEqual(['time', 'token', 'server', 'tool', 'project', 'status', 'error'])
  })
})

describe('api-activity filter', () => {
  it('queries every call, or one listed token (an OAuth connection too) by token_ids', () => {
    expect(activityQuery('all', 2)).toEqual({ page: 2 })
    expect(activityQuery('token:7', 1)).toEqual({ page: 1, token_ids: [7] })
  })

  it('names a token by its Engine and id, and queries it with engine_id', () => {
    expect(filterOf({ id: 7, engine_id: 2 })).toBe('token:7@2')
    expect(filterOf({ id: 7, engine_id: null })).toBe('token:7')
    expect(filterOf({ id: 7 })).toBe('token:7')
    expect(activityQuery('token:7@2', 3)).toEqual({ page: 3, token_ids: [7], engine_id: 2 })
  })

  it('offers two tokens of one id on two Engines apart, and a deleted one of that id on a third', () => {
    const tokens = [accessTokenFixture({ id: 7, engine_id: 1, name: 'Laptop' }), accessTokenFixture({ id: 7, engine_id: 2, name: 'Server' })]
    const entries = [
      mcpEntry(mcpActivityFixture({ id: 1, token_id: 7, engine_id: 1, token_name: 'Laptop' })),
      mcpEntry(mcpActivityFixture({ id: 2, token_id: 7, engine_id: 2, token_name: 'Server' })),
      mcpEntry(mcpActivityFixture({ id: 3, token_id: 7, engine_id: 3, token_name: 'Old' })),
      mcpEntry(mcpActivityFixture({ id: 4, token_id: 7, engine_id: null, token_name: 'Laptop' })),
    ]
    const seen = rememberTokens(new Map(), entries)
    expect([...seen.keys()]).toEqual(['token:7@1', 'token:7@2', 'token:7@3', 'token:7'])
    expect(filterOptions(tokens, seen, t)).toEqual([
      { value: 'all', title: 'settings.api.activity.allTokens' },
      { value: 'token:7@1', title: 'Laptop' },
      { value: 'token:7@2', title: 'Server' },
      { value: 'token:7@3', title: 'settings.api.activity.deletedToken:{"name":"Old"}' },
    ])
    expect(entryTokenLabel(entries[1]!, tokens, t)).toBe('Server')
    expect(entryTokenLabel(entries[2]!, tokens, t)).toBe('settings.api.activity.deletedToken:{"name":"Old"}')
  })

  it('offers all tokens, the tab\'s tokens by name, then deleted tokens and connections met in the log', () => {
    const tokens = [accessTokenFixture({ id: 2, name: 'b' }), accessTokenFixture({ id: 1, name: 'a' })]
    const entries = [
      mcpEntry(mcpActivityFixture({ id: 1, token_id: 1, token_name: 'a' })),
      mcpEntry(mcpActivityFixture({ id: 2, token_id: 5, token_name: 'Old' })),
      mcpEntry(mcpActivityFixture({ id: 3, token_type: 'oauth_grant', token_id: 9, token_name: 'Claude' })),
      mcpEntry(mcpActivityFixture({ id: 4, token_id: null, token_name: 'Gone' })),
    ]
    const seen = rememberTokens(new Map(), entries)
    // The list names no Engine (an older panel): a call's Engine still names the deleted ones apart, the listed token is its id.
    expect([...seen.keys()]).toEqual(['token:1@1', 'token:5@1', 'token:9@1'])
    expect(filterOptions(tokens, seen, t)).toEqual([
      { value: 'all', title: 'settings.api.activity.allTokens' },
      { value: 'token:1', title: 'a' },
      { value: 'token:2', title: 'b' },
      { value: 'token:5@1', title: 'settings.api.activity.deletedToken:{"name":"Old"}' },
      { value: 'token:9@1', title: 'settings.api.activity.connection:{"name":"Claude"}' },
    ])
  })

  it('keeps what it met on earlier pages', () => {
    const first = rememberTokens(new Map(), [restRow({ token_id: 3, token_name: 'Old' })])
    const second = rememberTokens(first, [restRow({ token_id: 4, token_name: 'Older' })])
    expect([...second.keys()]).toEqual(['token:3', 'token:4'])
  })

  it('names a row\'s token as the filter does', () => {
    const tokens = [accessTokenFixture({ id: 1, name: 'Deploy' })]
    expect(entryTokenLabel({ token: { type: 'token', id: 1 }, tokenName: 'Deploy' }, tokens, t)).toBe('Deploy')
    expect(entryTokenLabel({ token: { type: 'token', id: 2 }, tokenName: 'CI' }, tokens, t)).toBe('settings.api.activity.deletedToken:{"name":"CI"}')
    expect(entryTokenLabel({ token: null, tokenName: 'CI' }, tokens, t)).toBe('settings.api.activity.deletedToken:{"name":"CI"}')
    expect(entryTokenLabel({ token: { type: 'grant', id: 1 }, tokenName: 'Deploy' }, tokens, t)).toBe('Deploy')
    expect(entryTokenLabel({ token: { type: 'grant', id: 9 }, tokenName: 'Claude' }, tokens, t)).toBe('settings.api.activity.connection:{"name":"Claude"}')
  })
})

describe('api-activity cells', () => {
  it('colours MCP by success and REST by the status class', () => {
    expect(statusColor('mcp', 'success')).toBe('success')
    expect(statusColor('mcp', 'error')).toBe('error')
    expect(['200', '302', '403', '502'].map(code => statusColor('rest', code))).toEqual(['success', 'info', 'warning', 'error'])
    expect(statusLabel('mcp', 'success', t)).toBe('settings.api.activity.status.success')
    expect(statusLabel('rest', '404', t)).toBe('404')
  })

  it('colours a method as its risk group', () => {
    expect(['GET', 'POST', 'PATCH', 'DELETE'].map(method => methodColor(method))).toEqual(['success', 'info', 'warning', 'error'])
  })

  it('labels a tool and an operation through the translations, then the Engine summary, then the name', () => {
    const access = accessFixture()
    access.catalog.rest[0]!.summary = 'List projects'
    expect(toolLabel('project_list', access, t)).toBe('apiAccess.tools.project_list:{"defaultValue":"Project list"}')
    expect(operationLabel('GET /projects', access, t)).toBe('apiAccess.operations.get_projects:{"defaultValue":"List projects"}')
  })

  it('shows the method and path of a REST call the panel matched to no operation', () => {
    expect(entryOperation({ operation: null, method: 'POST', path: '/projects/shop/restart' }, accessFixture(), t)).toBe('POST /projects/shop/restart')
    expect(entryOperation({ operation: 'GET /projects', method: 'GET', path: '/projects' }, accessFixture(), t)).toBe('apiAccess.operations.get_projects:{"defaultValue":"Get projects"}')
  })

  it('writes the duration in ms, or seconds from one second up', () => {
    expect(formatDuration(85)).toBe('85 ms')
    expect(formatDuration(1520)).toBe('1.5 s')
    expect(formatDuration(null)).toBe('—')
  })
})

describe('api-activity list', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('reads the Connect AI tokens\' MCP log from /mcp-tokens/activity', async () => {
    vi.mocked(listTokenActivity).mockResolvedValue(activityPage([mcpActivityFixture()], 3))

    const mcp = await listActivity('token:7', 2)
    expect(listTokenActivity).toHaveBeenCalledExactlyOnceWith({ page: 2, token_ids: [7] })
    expect(mcp.lastPage).toBe(3)
    expect(mcp.entries[0]!.tool).toBe('project_list')
  })
})
