import type { OpenApiDocument } from '@/views/account/settings/api/docs/api-docs.api'
import type { UserApiActivity, UserApiKind, UserApiMcpTool, UserApiRestOperation, UserApiToken } from '@/entities/user-api/user-api.api'
import { vi } from 'vitest'
import { api } from '@/shared/api/client'

// The paid editions' user API (`/api/user-api/*`) as the backend answers it, for the API page tests that mock only the HTTP client:
// the answers wrap in `{ data: … }`, activity is `{ data, meta }`, and a token list is filtered by `kind` as the controller does.

export function userTokenFixture (overrides: Partial<UserApiToken> = {}): UserApiToken {
  return {
    id: 3,
    kind: 'rest',
    name: 'Laptop',
    permissions: null,
    expires_at: null,
    last_used_at: null,
    revoked_at: null,
    created_at: '2026-11-01T10:00:00Z',
    ...overrides,
  }
}

export function userCallFixture (overrides: Partial<UserApiActivity> = {}): UserApiActivity {
  return {
    id: 1,
    kind: 'rest',
    token_id: 3,
    token_name: 'Laptop',
    engine_id: 1,
    project: null,
    operation: 'GET /projects',
    method: 'GET',
    path: '/projects',
    status: '200',
    error_message: null,
    duration_ms: 40,
    ip: '203.0.113.5',
    created_at: '2026-11-24T10:00:00Z',
    ...overrides,
  }
}

/** `GET /user-api/catalogue?kind=rest`: two reads and a delete, the panel's own project list among them. */
export const REST_CATALOGUE: UserApiRestOperation[] = [
  { key: 'GET /projects', group: 'projects', method: 'GET', path: '/projects', access: 'read', deletes: false, summary: 'List your projects', panel: true },
  { key: 'DELETE /projects/{id}', group: 'projects', method: 'DELETE', path: '/projects/{id}', access: 'write', deletes: true, summary: null, panel: false },
  { key: 'GET /domains', group: 'domains', method: 'GET', path: '/domains', access: 'read', deletes: false, summary: null, panel: false },
]

/** `GET /user-api/catalogue?kind=mcp`. */
export const MCP_CATALOGUE: UserApiMcpTool[] = [
  { name: 'project_list', toolset: 'projects', method: 'GET', access: 'read', deletes: false, summary: 'List your projects', panel: true },
  { name: 'project_delete', toolset: 'projects', method: 'DELETE', access: 'write', deletes: true, summary: null, panel: false },
]

export const USER_API_DOCUMENT: OpenApiDocument = {
  openapi: '3.0.0',
  info: { title: 'PanelAlpha user API', version: '1.0.0' },
  servers: [{ url: 'https://panel.test/api' }],
  paths: { '/projects': { get: { summary: 'List your projects' } } },
}

export function activityBody (data: UserApiActivity[], lastPage = 1) {
  return { data, meta: { current_page: 1, last_page: lastPage, per_page: 20, total: data.length } }
}

export function httpError (status: number, data?: Record<string, unknown>) {
  return { isAxiosError: true, response: { status, data: data ?? { message: `HTTP ${status}` } } }
}

type Params = Record<string, unknown>

/** What the fake backend holds; a function answers per request (a page of activity, a failure). */
export interface UserApiServer {
  status: { rest: { enabled: boolean }, mcp: { enabled: boolean } }
  tokens: UserApiToken[]
  activity: (params: Params) => unknown
  docs: () => unknown
  /** One failure for the next request to `<METHOD> <url>`. */
  fail: Map<string, unknown>
}

let nextId = 100

/**
 * A stateful user API on `api.get/post/put/delete`: creating, revoking and deleting change what the next list answers, as the panel's
 * `UserApiTokens` does. Anything else is an unexpected request and fails the test.
 */
export function serveUserApi (overrides: Partial<UserApiServer> = {}): UserApiServer {
  nextId = 100
  const server: UserApiServer = {
    status: { rest: { enabled: true }, mcp: { enabled: true } },
    tokens: [],
    activity: () => activityBody([]),
    docs: () => USER_API_DOCUMENT,
    fail: new Map(),
    ...overrides,
  }

  function failure (method: string, url: string): void {
    const key = `${method} ${url}`
    if (server.fail.has(key)) {
      const error = server.fail.get(key)
      server.fail.delete(key)
      throw error
    }
  }

  function token (url: string, suffix = ''): UserApiToken {
    const id = Number(url.replace('/user-api/tokens/', '').replace(suffix, ''))
    const found = server.tokens.find(row => row.id === id)
    if (!found) {
      throw httpError(404, { message: 'No such token.' })
    }
    return found
  }

  vi.mocked(api.get).mockImplementation(async (url: string, config?: { params?: unknown }) => {
    failure('GET', url)
    const params = (config?.params ?? {}) as Params
    switch (url) {
      case '/user-api/status': {
        return { data: { data: server.status } }
      }
      case '/user-api/catalogue': {
        return { data: { data: params.kind === 'mcp' ? MCP_CATALOGUE : REST_CATALOGUE } }
      }
      case '/user-api/tokens': {
        return { data: { data: server.tokens.filter(row => row.kind === params.kind as UserApiKind) } }
      }
      case '/user-api/activity': {
        return { data: server.activity(params) }
      }
      case '/user-api/openapi.json': {
        return { data: server.docs() }
      }
    }
    throw new Error(`unexpected GET ${url}`)
  })

  vi.mocked(api.post).mockImplementation(async (url: string, body?: unknown) => {
    failure('POST', url)
    if (url !== '/user-api/tokens') {
      throw new Error(`unexpected POST ${url}`)
    }
    const { kind, name, permissions, expires_in: expiresIn } = body as { kind: UserApiKind, name: string, permissions: string[] | null, expires_in: string | null }
    const id = nextId++
    const row = userTokenFixture({ id, kind, name, permissions, expires_at: expiresIn === null ? null : '2027-02-23T10:00:00Z' })
    server.tokens.push(row)
    return { data: { data: { ...row, plain_text_token: `${id}|secret` } } }
  })

  vi.mocked(api.put).mockImplementation(async (url: string, body?: unknown) => {
    failure('PUT', url)
    if (url.endsWith('/permissions')) {
      const row = token(url, '/permissions')
      row.permissions = (body as { permissions: string[] | null }).permissions
      return { data: { data: { ...row } } }
    }
    if (url.endsWith('/revoke')) {
      const row = token(url, '/revoke')
      row.revoked_at = '2026-11-25T10:00:00Z'
      return { data: { data: { ...row } } }
    }
    throw new Error(`unexpected PUT ${url}`)
  })

  vi.mocked(api.delete).mockImplementation(async (url: string) => {
    failure('DELETE', url)
    const row = token(url)
    server.tokens = server.tokens.filter(other => other.id !== row.id)
    return { data: { data: { id: row.id } } }
  })

  return server
}

/** The requests of one method, as `[url, params-or-body]`. */
export function requests (method: 'get' | 'post' | 'put' | 'delete'): unknown[][] {
  return vi.mocked(api[method]).mock.calls.map(call => [...call])
}
