import { beforeEach, describe, expect, it, vi } from 'vitest'
import { api } from '@/shared/api/client'
import {
  createUserApiToken,
  deleteUserApiToken,
  getUserApiMcpCatalogue,
  getUserApiRestCatalogue,
  getUserApiStatus,
  listUserApiActivity,
  listUserApiProjects,
  listUserApiTokens,
  mcpCommandOf,
  restOperationOf,
  revokeUserApiToken,
  updateUserApiTokenPermissions,
  userApiRestUrl,
} from './user-api.api'

vi.mock('@/shared/api/client', () => ({
  api: { get: vi.fn(), put: vi.fn(), post: vi.fn(), delete: vi.fn(), defaults: { baseURL: 'https://panel.test/api' } },
}))

const TOKEN = {
  id: 4,
  kind: 'rest',
  name: 'CI',
  permissions: null,
  expires_at: null,
  last_used_at: null,
  revoked_at: null,
  created_at: '2026-11-01T10:00:00Z',
}

describe('user-api.api', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('getUserApiStatus reads data of GET /user-api/status', async () => {
    const status = { rest: { enabled: true }, mcp: { enabled: false } }
    vi.mocked(api.get).mockResolvedValue({ data: { data: status } })

    await expect(getUserApiStatus()).resolves.toEqual(status)
    expect(api.get).toHaveBeenCalledWith('/user-api/status')
  })

  it('listUserApiTokens reads the tokens of one kind, and an empty list for a body without them', async () => {
    vi.mocked(api.get).mockResolvedValueOnce({ data: { data: [TOKEN] } }).mockResolvedValueOnce({ data: {} })

    await expect(listUserApiTokens('rest')).resolves.toEqual([TOKEN])
    await expect(listUserApiTokens('mcp')).resolves.toEqual([])
    expect(api.get).toHaveBeenNthCalledWith(1, '/user-api/tokens', { params: { kind: 'rest' } })
    expect(api.get).toHaveBeenNthCalledWith(2, '/user-api/tokens', { params: { kind: 'mcp' } })
  })

  it('createUserApiToken POSTs the kind, the trimmed name, the permissions and the expiry', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: { ...TOKEN, plain_text_token: '4|secret' } } })

    await expect(createUserApiToken({ kind: 'mcp', name: ' Cursor ', permissions: ['project_list'], expires_in: '90d' }))
      .resolves
      .toEqual({ ...TOKEN, plain_text_token: '4|secret' })
    expect(api.post).toHaveBeenCalledWith('/user-api/tokens', { kind: 'mcp', name: 'Cursor', permissions: ['project_list'], expires_in: '90d' })
  })

  it('updateUserApiTokenPermissions PUTs the permissions of one token', async () => {
    vi.mocked(api.put).mockResolvedValue({ data: { data: TOKEN } })

    await expect(updateUserApiTokenPermissions(4, null)).resolves.toEqual(TOKEN)
    expect(api.put).toHaveBeenCalledWith('/user-api/tokens/4/permissions', { permissions: null })
  })

  it('revokeUserApiToken PUTs /revoke and returns the row', async () => {
    vi.mocked(api.put).mockResolvedValue({ data: { data: { ...TOKEN, revoked_at: '2026-11-02T10:00:00Z' } } })

    await expect(revokeUserApiToken(4)).resolves.toMatchObject({ revoked_at: '2026-11-02T10:00:00Z' })
    expect(api.put).toHaveBeenCalledWith('/user-api/tokens/4/revoke')
  })

  it('deleteUserApiToken DELETEs the row and returns its id', async () => {
    vi.mocked(api.delete).mockResolvedValue({ data: { data: { id: 4 } } })

    await expect(deleteUserApiToken(4)).resolves.toEqual({ id: 4 })
    expect(api.delete).toHaveBeenCalledWith('/user-api/tokens/4')
  })

  it('listUserApiActivity GETs one page of a kind, for every token or the given ones', async () => {
    const body = { data: [{ id: 1 }], meta: { current_page: 2, last_page: 3, per_page: 20, total: 45 } }
    vi.mocked(api.get).mockResolvedValue({ data: body })

    await expect(listUserApiActivity('rest', { page: 2 })).resolves.toBe(body)
    expect(api.get).toHaveBeenLastCalledWith('/user-api/activity', { params: { kind: 'rest', page: 2 } })

    await listUserApiActivity('mcp', { page: 1, token_ids: [4] })
    expect(api.get).toHaveBeenLastCalledWith('/user-api/activity', { params: { kind: 'mcp', page: 1, token_ids: [4] } })
  })

  it('reads the catalogue of each kind as the pickers take it, every row project scoped', async () => {
    vi.mocked(api.get)
      .mockResolvedValueOnce({ data: { data: [{ key: 'GET /projects', group: 'projects', method: 'GET', path: '/projects', access: 'read', deletes: false, summary: 'List', panel: true }] } })
      .mockResolvedValueOnce({ data: { data: [{ name: 'project_delete', toolset: 'projects', method: 'DELETE', access: 'write', deletes: true, summary: null, panel: true }] } })

    await expect(getUserApiRestCatalogue()).resolves.toEqual([
      { key: 'GET /projects', group: 'projects', method: 'GET', path: '/projects', access: 'read', deletes: false, project_scoped: true, summary: 'List' },
    ])
    await expect(getUserApiMcpCatalogue()).resolves.toEqual([
      { name: 'project_delete', toolset: 'projects', method: 'DELETE', access: 'write', deletes: true, project_scoped: true, summary: null },
    ])
    expect(api.get).toHaveBeenNthCalledWith(1, '/user-api/catalogue', { params: { kind: 'rest' } })
    expect(api.get).toHaveBeenNthCalledWith(2, '/user-api/catalogue', { params: { kind: 'mcp' } })
  })

  it('userApiRestUrl is the panel\'s /api', () => {
    expect(userApiRestUrl()).toBe('https://panel.test/api')
  })
})

describe('user-api.api, the other answers', () => {
  beforeEach(() => {
    vi.resetAllMocks()
  })

  it('createUserApiToken sends every permission as null and a token that never expires as expires_in null', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: { ...TOKEN, plain_text_token: '4|secret' } } })

    await createUserApiToken({ kind: 'rest', name: 'CI', permissions: null, expires_in: null })
    expect(api.post).toHaveBeenCalledExactlyOnceWith('/user-api/tokens', { kind: 'rest', name: 'CI', permissions: null, expires_in: null })
  })

  it('createUserApiToken limits the token to the projects given, and sends no limit for every project', async () => {
    vi.mocked(api.post).mockResolvedValue({ data: { data: { ...TOKEN, plain_text_token: '4|secret' } } })

    await createUserApiToken({ kind: 'mcp', name: 'CI', permissions: null, expires_in: '90d', projects: ['shop', 'blog'] })
    expect(api.post).toHaveBeenLastCalledWith('/user-api/tokens', { kind: 'mcp', name: 'CI', permissions: null, expires_in: '90d', projects: ['shop', 'blog'] })
    await createUserApiToken({ kind: 'rest', name: 'CI', permissions: null, expires_in: '90d', projects: null })
    expect(api.post).toHaveBeenLastCalledWith('/user-api/tokens', { kind: 'rest', name: 'CI', permissions: null, expires_in: '90d' })
  })

  it('listUserApiProjects reads the projects a token may be limited to, and none for a body without them', async () => {
    const shop = { username: 'shop', name: 'Shop', domain: 'shop.example.com' }
    vi.mocked(api.get).mockResolvedValueOnce({ data: { data: [shop] } }).mockResolvedValueOnce({ data: {} })

    await expect(listUserApiProjects()).resolves.toEqual([shop])
    await expect(listUserApiProjects()).resolves.toEqual([])
    expect(api.get).toHaveBeenCalledWith('/user-api/projects')
  })

  it('updateUserApiTokenPermissions sends a list as it is', async () => {
    vi.mocked(api.put).mockResolvedValue({ data: { data: { ...TOKEN, permissions: ['GET /projects'] } } })

    await expect(updateUserApiTokenPermissions(4, ['GET /projects'])).resolves.toMatchObject({ permissions: ['GET /projects'] })
    expect(api.put).toHaveBeenCalledWith('/user-api/tokens/4/permissions', { permissions: ['GET /projects'] })
  })

  it('reads a catalogue answer without rows as nothing to pick', async () => {
    vi.mocked(api.get).mockResolvedValue({ data: {} })

    await expect(getUserApiRestCatalogue()).resolves.toEqual([])
    await expect(getUserApiMcpCatalogue()).resolves.toEqual([])
  })

  it('passes a failed request on to the page', async () => {
    vi.mocked(api.get).mockRejectedValue({ response: { status: 503 } })

    await expect(getUserApiStatus()).rejects.toEqual({ response: { status: 503 } })
    await expect(listUserApiTokens('rest')).rejects.toEqual({ response: { status: 503 } })
  })

  it('drops the panel marker of a catalogue row and keeps its access and summary', () => {
    expect(restOperationOf({ key: 'DELETE /projects/{id}', group: 'projects', method: 'DELETE', path: '/projects/{id}', access: 'write', deletes: true, summary: null, panel: false }))
      .toEqual({ key: 'DELETE /projects/{id}', group: 'projects', method: 'DELETE', path: '/projects/{id}', access: 'write', deletes: true, project_scoped: true, summary: null })
    expect(mcpCommandOf({ name: 'project_list', toolset: 'projects', method: null, access: 'read', deletes: false, summary: 'List', panel: true }))
      .toEqual({ name: 'project_list', toolset: 'projects', method: null, access: 'read', deletes: false, project_scoped: true, summary: 'List' })
  })

  it('userApiRestUrl gives a relative base the page\'s own address, as the MCP URL gets', () => {
    const previous = api.defaults.baseURL
    api.defaults.baseURL = '/api'
    try {
      expect(userApiRestUrl()).toBe(`${window.location.protocol}//${window.location.host}/api`)
    } finally {
      api.defaults.baseURL = previous
    }
  })
})
