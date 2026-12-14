import type { UserApiActivity } from '@/entities/user-api/user-api.api'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { COMMUNITY_API_BACKEND } from '@/views/account/settings/api/api-backend'
import { getUserApiDocs } from '@/views/account/settings/api/docs/api-docs.api'
import { accessTokenOf, userApiTokens } from '@/entities/api-access/token-api'
import {
  createUserApiToken,
  deleteUserApiToken,
  listUserApiActivity,
  listUserApiTokens,
  revokeUserApiToken,
  updateUserApiTokenPermissions,
} from '@/entities/user-api/user-api.api'
import { acrossNamedServers, listUserApiActivityEntries, paidText, USER_API_BACKEND, userApiEntry } from './user-api-backend'

vi.mock('@/entities/user-api/user-api.api', () => ({
  listUserApiTokens: vi.fn(),
  createUserApiToken: vi.fn(),
  updateUserApiTokenPermissions: vi.fn(),
  revokeUserApiToken: vi.fn(),
  deleteUserApiToken: vi.fn(),
  listUserApiActivity: vi.fn(),
  listUserApiProjects: vi.fn(),
}))

const TOKEN = {
  id: 4,
  kind: 'mcp' as const,
  name: 'Cursor',
  permissions: ['project_list'],
  expires_at: null,
  last_used_at: '2026-11-20T10:00:00Z',
  revoked_at: null,
  created_at: '2026-11-01T10:00:00Z',
}

const { kind: _kind, ...fields } = TOKEN
// The row as the API page shows it: an older panel leaves `projects` out, which is every project.
const ROW = { ...fields, projects: null }

function activity (overrides: Partial<UserApiActivity> = {}): UserApiActivity {
  return {
    id: 1,
    kind: 'rest',
    token_id: 4,
    token_name: 'CI',
    engine_id: 2,
    project: 'shop',
    operation: 'GET /projects',
    method: 'get',
    path: '/projects',
    status: '200',
    error_message: null,
    duration_ms: 85,
    ip: '203.0.113.5',
    created_at: '2026-11-24T10:00:00Z',
    ...overrides,
  }
}

describe('userApiTokens (the TokenApi of the user API)', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('lists the tokens of its kind without the kind', async () => {
    vi.mocked(listUserApiTokens).mockResolvedValue([TOKEN])

    await expect(userApiTokens('mcp').list()).resolves.toEqual([ROW])
    expect(listUserApiTokens).toHaveBeenCalledExactlyOnceWith('mcp')
  })

  it('creates a token of its kind and keeps the one-time secret', async () => {
    vi.mocked(createUserApiToken).mockResolvedValue({ ...TOKEN, plain_text_token: '4|secret' })

    await expect(userApiTokens('rest').create({ name: 'CI', permissions: null, expires_in: '90d', projects: ['shop'] }))
      .resolves
      .toEqual({ ...ROW, plain_text_token: '4|secret' })
    expect(createUserApiToken).toHaveBeenCalledExactlyOnceWith({ kind: 'rest', name: 'CI', permissions: null, expires_in: '90d', projects: ['shop'] })
  })

  it('changes the permissions, revokes and deletes by id', async () => {
    vi.mocked(updateUserApiTokenPermissions).mockResolvedValue({ ...TOKEN, permissions: null })
    vi.mocked(revokeUserApiToken).mockResolvedValue(TOKEN)
    vi.mocked(deleteUserApiToken).mockResolvedValue({ id: 4 })
    const tokens = userApiTokens('mcp')

    await expect(tokens.updatePermissions(4, null)).resolves.toEqual({ ...ROW, permissions: null })
    await expect(tokens.revoke(4)).resolves.toBeUndefined()
    await expect(tokens.remove(4)).resolves.toBeUndefined()
    expect(updateUserApiTokenPermissions).toHaveBeenCalledWith(4, null)
    expect(revokeUserApiToken).toHaveBeenCalledWith(4)
    expect(deleteUserApiToken).toHaveBeenCalledWith(4)
  })
})

describe('the activity of the user API', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('maps a REST call as Community\'s: the method upper-cased, the path and the matched operation', () => {
    expect(userApiEntry('rest', activity())).toEqual({
      id: 1,
      token: { type: 'token', id: 4 },
      tokenName: 'CI',
      server: '2',
      project: 'shop',
      createdAt: '2026-11-24T10:00:00Z',
      tool: null,
      error: null,
      method: 'GET',
      path: '/projects',
      operation: 'GET /projects',
      status: '200',
      durationMs: 85,
    })
  })

  it('maps an MCP call: the operation is the tool, with its error', () => {
    expect(userApiEntry('mcp', activity({ kind: 'mcp', operation: 'project_delete', method: 'POST', path: '/mcp', status: 'error', error_message: 'No such project' })))
      .toMatchObject({ tool: 'project_delete', error: 'No such project', method: null, path: null, operation: null, status: 'error' })
  })

  it('names no server for a call the panel answered across servers, nor a token for a deleted one', () => {
    expect(userApiEntry('rest', activity({ engine_id: 0, token_id: null }))).toMatchObject({ server: null, token: null })
  })

  it('counts only the real servers named for the Server column: a call the panel answered itself is on none', () => {
    const on = (...ids: Array<number | null>) => ids.map((engine_id, index) => userApiEntry('rest', activity({ id: index + 1, engine_id })))

    expect(acrossNamedServers(on(0, 2))).toBe(false)
    expect(acrossNamedServers(on(null, 0, 2, 2))).toBe(false)
    expect(acrossNamedServers(on(0, 0))).toBe(false)
    expect(acrossNamedServers([])).toBe(false)
    expect(acrossNamedServers(on(1, 2))).toBe(true)
    expect(acrossNamedServers(on(0, 1, 2))).toBe(true)
  })

  it('reads one page of a kind for every token or one', async () => {
    vi.mocked(listUserApiActivity).mockResolvedValue({ data: [activity()], meta: { current_page: 1, last_page: 3, per_page: 20, total: 41 } })

    await expect(listUserApiActivityEntries('rest', 'token:4', 2)).resolves.toMatchObject({ lastPage: 3, entries: [{ id: 1, method: 'GET' }] })
    expect(listUserApiActivity).toHaveBeenCalledExactlyOnceWith('rest', { page: 2, token_ids: [4] })

    vi.mocked(listUserApiActivity).mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 0, per_page: 20, total: 0 } })
    await expect(listUserApiActivityEntries('mcp', 'all', 1)).resolves.toEqual({ entries: [], lastPage: 1 })
    expect(listUserApiActivity).toHaveBeenLastCalledWith('mcp', { page: 1 })
  })
})

describe('USER_API_BACKEND', () => {
  it('reads the paid log and decides its Server column by the real servers named', () => {
    expect(USER_API_BACKEND.activity).toBe(listUserApiActivityEntries)
    expect(USER_API_BACKEND.acrossServers).toBe(acrossNamedServers)
  })

  it('leads from the reference back to the REST tokens of its API tab', () => {
    expect(USER_API_BACKEND.docs.back).toEqual({ name: 'my-account', query: { tab: 'api', tokens: 'rest' } })
  })

  it('replaces the texts that name the Engine or connected apps, and keeps every other', () => {
    expect(paidText('settings.api.rest.everythingNote')).toBe('apiAccess.rest.everythingNote')
    expect(paidText('settings.api.mcp.activityNoneDesc')).toBe('apiAccess.mcp.activityNoneDesc')
    expect(paidText('settings.api.docs.too-old.title')).toBe('apiAccess.docs.too-old.title')
    expect(paidText('settings.api.docs.back')).toBe('apiAccess.docs.back')
    expect(paidText('settings.api.tokens.create')).toBe('settings.api.tokens.create')
  })

  it('gives the Community backend the same reference and way back, and its own texts', () => {
    expect(COMMUNITY_API_BACKEND.docs.back).toEqual(USER_API_BACKEND.docs.back)
    expect(COMMUNITY_API_BACKEND.text('settings.api.rest.everythingNote')).toBe('settings.api.rest.everythingNote')
  })
})

describe('accessTokenOf', () => {
  it('drops the kind and reads permissions left out as everything', () => {
    const { permissions: _permissions, ...withoutPermissions } = TOKEN
    expect(accessTokenOf(withoutPermissions as typeof TOKEN)).toEqual({ ...ROW, permissions: null })
    expect(accessTokenOf({ ...TOKEN, permissions: null })).toEqual({ ...ROW, permissions: null })
  })

  it('keeps the dates as the panel sends them', () => {
    const dates = { expires_at: '2027-02-01T00:00:00Z', last_used_at: null, revoked_at: '2026-11-25T10:00:00Z', created_at: '2026-11-01T10:00:00Z' }
    expect(accessTokenOf({ ...TOKEN, ...dates })).toMatchObject(dates)
  })
})

describe('userApiEntry, every field', () => {
  it('names no server for a call without one, and server 2 as "2"', () => {
    expect(userApiEntry('rest', activity({ engine_id: null })).server).toBeNull()
    expect(userApiEntry('mcp', activity({ engine_id: 0 })).server).toBeNull()
    expect(userApiEntry('mcp', activity({ engine_id: 2 })).server).toBe('2')
  })

  it('has no method for a REST row without one or with an empty one, and keeps a REST call the panel matched to no operation', () => {
    expect(userApiEntry('rest', activity({ method: null })).method).toBeNull()
    expect(userApiEntry('rest', activity({ method: '' })).method).toBeNull()
    expect(userApiEntry('rest', activity({ operation: null, path: '/nope' }))).toMatchObject({ operation: null, path: '/nope', method: 'GET' })
  })

  it('keeps the REST status code and the MCP outcome as text, and a missing duration as null', () => {
    expect(userApiEntry('rest', activity({ status: '503', duration_ms: null }))).toMatchObject({ status: '503', durationMs: null })
    expect(userApiEntry('mcp', activity({ kind: 'mcp', status: 'success' })).status).toBe('success')
    expect(userApiEntry('rest', activity({ status: 404 as unknown as string })).status).toBe('404')
  })

  it('leaves the REST fields out of an MCP row and the MCP fields out of a REST one', () => {
    expect(userApiEntry('mcp', activity({ kind: 'mcp', operation: 'project_list', error_message: null }))).toMatchObject({ tool: 'project_list', error: null, method: null, path: null, operation: null })
    expect(userApiEntry('rest', activity({ error_message: 'ignored' }))).toMatchObject({ tool: null, error: null })
  })

  it('keeps the name of a deleted token without its id', () => {
    expect(userApiEntry('mcp', activity({ token_id: null, token_name: 'Gone' }))).toMatchObject({ token: null, tokenName: 'Gone' })
  })
})

describe('listUserApiActivityEntries, a short answer', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('reads a body without rows or meta as one empty page', async () => {
    vi.mocked(listUserApiActivity).mockResolvedValue({} as never)

    await expect(listUserApiActivityEntries('rest', 'all', 1)).resolves.toEqual({ entries: [], lastPage: 1 })
  })

  it('maps each row in the order the panel sent it, as the kind asked for', async () => {
    vi.mocked(listUserApiActivity).mockResolvedValue({ data: [activity({ id: 2, kind: 'mcp' }), activity({ id: 1, kind: 'mcp' })], meta: { current_page: 1, last_page: 1, per_page: 20, total: 2 } })

    const result = await listUserApiActivityEntries('mcp', 'token:9', 1)
    expect(result.entries.map(entry => [entry.id, entry.tool])).toEqual([[2, 'GET /projects'], [1, 'GET /projects']])
    expect(listUserApiActivity).toHaveBeenCalledExactlyOnceWith('mcp', { page: 1, token_ids: [9] })
  })

  it('passes a failure on to the log', async () => {
    vi.mocked(listUserApiActivity).mockRejectedValue(new Error('down'))

    await expect(listUserApiActivityEntries('rest', 'all', 1)).rejects.toThrow('down')
  })
})

describe('USER_API_BACKEND wiring', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('reads and writes the tokens of each kind under that kind', async () => {
    vi.mocked(listUserApiTokens).mockResolvedValue([])
    vi.mocked(createUserApiToken).mockResolvedValue({ ...TOKEN, plain_text_token: 'x' })

    await USER_API_BACKEND.tokens.rest.list()
    await USER_API_BACKEND.tokens.mcp.list()
    await USER_API_BACKEND.tokens.mcp.create({ name: 'Cursor', permissions: ['project_list'], expires_in: null, projects: null })

    expect(vi.mocked(listUserApiTokens).mock.calls).toEqual([['rest'], ['mcp']])
    expect(createUserApiToken).toHaveBeenCalledExactlyOnceWith({ kind: 'mcp', name: 'Cursor', permissions: ['project_list'], expires_in: null, projects: null })
  })

  it('reads the log of the user API, its REST reference and the paid texts', () => {
    expect(USER_API_BACKEND.activity).toBe(listUserApiActivityEntries)
    expect(USER_API_BACKEND.docs.load).toBe(getUserApiDocs)
    expect(USER_API_BACKEND.text).toBe(paidText)
  })

  it.each([
    'settings.api.rest.everythingNote',
    'settings.api.mcp.everythingNote',
    'settings.api.mcp.activityNoneDesc',
    'settings.api.docs.back',
    'settings.api.docs.too-old.title',
    'settings.api.docs.too-old.desc',
    'settings.api.docs.unreachable.title',
    'settings.api.docs.unreachable.desc',
    'settings.api.docs.empty.title',
    'settings.api.docs.empty.desc',
  ])('gives %s its paid text under apiAccess', key => {
    expect(paidText(key)).toBe(key.replace('settings.api.', 'apiAccess.'))
  })

  it.each([
    'settings.api.rest.activityNoneDesc',
    'settings.api.docs.title',
    'settings.api.docs.failed.title',
    'settings.api.docs.failed.desc',
    'settings.api.noCatalog',
  ])('keeps %s, which names no Engine or is never shown on a paid panel', key => {
    expect(paidText(key)).toBe(key)
  })
})
