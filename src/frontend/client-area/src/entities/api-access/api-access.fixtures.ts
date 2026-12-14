import type { AccessToken } from './token-api'
import type { ApiAccess } from '@/entities/api-access/api-access.api'
import type { McpToken, McpTokenActivity } from '@/entities/mcp/mcp.api'
import type { UserApiActivity, UserApiToken } from '@/entities/user-api/user-api.api'

type AccessOverrides = Partial<Omit<ApiAccess, 'rest' | 'mcp'>> & { rest?: Partial<ApiAccess['rest']>, mcp?: Partial<ApiAccess['mcp']> }

/** `GET /community/api-access` of a panel with both APIs on, three MCP commands and three REST operations; `rest` and `mcp` merge. */
export function accessFixture (overrides: AccessOverrides = {}): ApiAccess {
  const { rest, mcp, ...others } = overrides
  return {
    mcp: { enabled: true, active_tokens: 1, ...mcp },
    catalog: {
      mcp: [
        { name: 'project_list', toolset: 'projects', access: 'read', deletes: false, project_scoped: true },
        { name: 'project_delete', toolset: 'projects', access: 'write', deletes: true, project_scoped: true },
        { name: 'server_info', toolset: 'system', access: 'read', deletes: false, project_scoped: false },
      ],
      rest: [
        { key: 'GET /projects', group: 'projects', method: 'GET', path: '/projects', access: 'read', deletes: false, project_scoped: true },
        { key: 'DELETE /projects/{id}', group: 'projects', method: 'DELETE', path: '/projects/{id}', access: 'write', deletes: true, project_scoped: true },
        { key: 'GET /domains', group: 'domains', method: 'GET', path: '/domains', access: 'read', deletes: false, project_scoped: true },
      ],
    },
    rest_base_url: 'https://panel.test/api',
    ...others,
    rest: { catalog_available: true, enabled: true, active_tokens: 1, ...rest },
  }
}

/** A REST key of the owner (`/user-api/tokens?kind=rest`). */
export function tokenFixture (overrides: Partial<UserApiToken> = {}): UserApiToken {
  return {
    id: 1,
    kind: 'rest',
    name: 'Deploy',
    permissions: null,
    last_used_at: null,
    expires_at: null,
    revoked_at: null,
    created_at: '2026-11-01T10:00:00Z',
    ...overrides,
  }
}

export function mcpTokenFixture (overrides: Partial<McpToken> = {}): McpToken {
  return {
    id: 7,
    name: 'Cursor',
    commands: null,
    last_used_at: null,
    expires_at: null,
    revoked_at: null,
    created_at: '2026-11-01T10:00:00Z',
    ...overrides,
  }
}

export function accessTokenFixture (overrides: Partial<AccessToken> = {}): AccessToken {
  return {
    id: 1,
    name: 'Deploy',
    permissions: null,
    projects: null,
    last_used_at: null,
    expires_at: null,
    revoked_at: null,
    created_at: '2026-11-01T10:00:00Z',
    ...overrides,
  }
}

export function mcpActivityFixture (overrides: Partial<McpTokenActivity> = {}): McpTokenActivity {
  return {
    id: 1,
    token_id: 7,
    token_type: 'mcp_token',
    token_name: 'Cursor',
    engine_id: 1,
    project: 'shop',
    tool: 'project_list',
    status: 'success',
    error_message: null,
    duration_ms: 120,
    created_at: '2026-11-24T10:00:00Z',
    ...overrides,
  }
}

/** One call of a REST key (`/user-api/activity?kind=rest`). */
export function restActivityFixture (overrides: Partial<UserApiActivity> = {}): UserApiActivity {
  return {
    id: 1,
    kind: 'rest',
    token_id: 1,
    token_name: 'Deploy',
    engine_id: 1,
    project: null,
    operation: 'GET /projects',
    method: 'GET',
    path: '/projects',
    status: '200',
    error_message: null,
    duration_ms: 85,
    ip: '203.0.113.5',
    created_at: '2026-11-24T10:00:00Z',
    ...overrides,
  }
}

/** One page of the activity envelope. */
export function activityPage<T> (data: T[], lastPage = 1, page = 1) {
  return { data, meta: { current_page: page, last_page: lastPage, per_page: 20, total: data.length } }
}
