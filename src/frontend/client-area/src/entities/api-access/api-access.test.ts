import type { ApiToken, McpCommand, RestOperation } from './api-access.api'
import { describe, expect, it } from 'vitest'
import {
  alphabetical,
  commandItems,
  curlExample,
  DEFAULT_EXPIRY,
  examplePath,
  expiresIn,
  EXPIRY_CHOICES,
  groupState,
  initialSelection,
  itemLabel,
  matchesTerm,
  mcpAddExample,
  operationItems,
  sameSelection,
  selectionPayload,
  toggleKeys,
  tokenStatus,
} from './api-access'

const OPERATIONS: RestOperation[] = [
  { key: 'GET /projects/{id}', group: 'projects', method: 'GET', path: '/projects/{id}', access: 'read', deletes: false, project_scoped: true },
  { key: 'GET /domains', group: 'domains', method: 'GET', path: '/domains', access: 'read', deletes: false, project_scoped: true },
  { key: 'DELETE /projects/{id}', group: 'projects', method: 'delete', path: '/projects/{id}', access: 'write', deletes: true, project_scoped: true },
  { key: 'GET /projects', group: 'projects', method: 'GET', path: '/projects', access: 'read', deletes: false, project_scoped: true },
]

const COMMANDS: McpCommand[] = [
  { name: 'project_list', toolset: 'projects', access: 'read', deletes: false, project_scoped: true },
  { name: 'secret_get', toolset: 'secretvault', access: 'secret', deletes: false, project_scoped: true },
  { name: 'domain_create', toolset: 'domains', access: 'write', deletes: false, project_scoped: true, method: 'post', summary: ' Add a domain ' },
]

const TOKEN: ApiToken = { id: 1, name: 'CI', routes: null, last_used_at: null, expires_at: null, revoked_at: null, created_at: '2026-11-01T10:00:00Z' }

describe('api-access items', () => {
  it('turns commands and operations into picker rows with their risk group and label key', () => {
    expect(commandItems(COMMANDS)[1]).toEqual({
      key: 'secret_get', group: 'secretvault', labelKey: 'apiAccess.tools.secret_get', access: 'secret', deletes: false, risk: 'secret',
    })
    expect(commandItems(COMMANDS)[2]).toEqual({
      key: 'domain_create', group: 'domains', labelKey: 'apiAccess.tools.domain_create', summary: 'Add a domain', method: 'POST', access: 'write', deletes: false, risk: 'create',
    })
    expect(operationItems(OPERATIONS)[2]).toEqual({
      key: 'DELETE /projects/{id}', group: 'projects', labelKey: 'apiAccess.operations.delete_projects_id', method: 'DELETE', access: 'write', deletes: true, risk: 'delete',
    })
    expect(operationItems([{ ...OPERATIONS[0]!, summary: 'Get a project' }])[0]).toMatchObject({ summary: 'Get a project', risk: 'read' })
  })

  it('labels a row by its translation, else the Engine summary, else the humanised name', () => {
    const items = commandItems(COMMANDS)
    const create = items[2]
    const list = items[0]
    const missing = (_key: string, options?: Record<string, unknown>) => String(options?.defaultValue)
    expect(itemLabel(create!, missing)).toBe('Add a domain')
    expect(itemLabel(list!, missing)).toBe('Project list')
    expect(itemLabel(list!, key => `translated ${key}`)).toBe('translated apiAccess.tools.project_list')
  })

  it('sorts rows alphabetically by label, then by key', () => {
    const rows = [{ key: 'b', label: 'Beta' }, { key: 'c', label: 'alpha' }, { key: 'a', label: 'Beta' }]
    expect(alphabetical(rows).map(row => row.key)).toEqual(['c', 'a', 'b'])
  })

  it('has no global ceiling to narrow the catalogue by: every row stays on offer', async () => {
    expect(Object.keys(await import('./api-access'))).not.toContain('withinCeiling')
    expect(operationItems(OPERATIONS).map(item => item.key)).toEqual(OPERATIONS.map(operation => operation.key))
  })

  it('matchesTerm looks at the key, the label, the summary and the group, ignoring case', () => {
    const [item] = operationItems([{ ...OPERATIONS[2]!, summary: 'Remove a project for good' }])
    expect(matchesTerm(item!, 'Delete project', '')).toBe(true)
    expect(matchesTerm(item!, 'Delete project', ' delete ')).toBe(true)
    expect(matchesTerm(item!, 'Delete project', 'PROJECTS')).toBe(true)
    expect(matchesTerm(item!, 'Delete project', 'for good')).toBe(true)
    expect(matchesTerm(item!, 'Wipe it', 'wipe')).toBe(true)
    expect(matchesTerm(item!, 'Delete project', 'domains')).toBe(false)
  })
})

describe('api-access selection', () => {
  it('groupState says all, some or none', () => {
    expect(groupState(['a', 'b'], new Set(['a', 'b', 'c']))).toBe('all')
    expect(groupState(['a', 'b'], new Set(['b']))).toBe('some')
    expect(groupState(['a', 'b'], new Set())).toBe('none')
  })

  it('toggleKeys adds without duplicates and removes', () => {
    expect(toggleKeys(['a'], ['a', 'b'], true)).toEqual(['a', 'b'])
    expect(toggleKeys(['a', 'b', 'c'], ['a', 'c'], false)).toEqual(['b'])
  })

  it('initialSelection is every offered key for null, else the token\'s keys still offered', () => {
    const items = operationItems(OPERATIONS)
    expect(initialSelection(null, items)).toHaveLength(4)
    expect(initialSelection(['GET /projects', 'GET /gone'], items)).toEqual(['GET /projects'])
  })

  it('selectionPayload is null for everything, else the picked offered keys in the Engine\'s order', () => {
    const items = operationItems(OPERATIONS)
    expect(selectionPayload(true, [], items)).toBeNull()
    expect(selectionPayload(false, ['GET /projects', 'GET /gone', 'GET /domains'], items)).toEqual(['GET /domains', 'GET /projects'])
    expect(selectionPayload(false, [], items)).toEqual([])
  })

  it('sameSelection compares null and the keys regardless of order', () => {
    expect(sameSelection(null, null)).toBe(true)
    expect(sameSelection(null, [])).toBe(false)
    expect(sameSelection(['a', 'b'], ['b', 'a'])).toBe(true)
    expect(sameSelection(['a'], ['a', 'b'])).toBe(false)
  })
})

describe('api-access tokens', () => {
  it('tokenStatus: revoked first, then expired, else active', () => {
    const now = new Date('2026-11-24T10:00:00Z')
    expect(tokenStatus(TOKEN, now)).toBe('active')
    expect(tokenStatus({ ...TOKEN, expires_at: '2026-12-01T00:00:00Z' }, now)).toBe('active')
    expect(tokenStatus({ ...TOKEN, expires_at: '2026-11-01T00:00:00Z' }, now)).toBe('expired')
    expect(tokenStatus({ ...TOKEN, expires_at: '2026-11-01T00:00:00Z', revoked_at: '2026-11-02T00:00:00Z' }, now)).toBe('revoked')
  })

  it('expiry choices: 30 days to never, 90 days by default, never is null', () => {
    expect(EXPIRY_CHOICES).toEqual(['30d', '90d', '365d', 'never'])
    expect(DEFAULT_EXPIRY).toBe('90d')
    expect(expiresIn('30d')).toBe('30d')
    expect(expiresIn('never')).toBeNull()
  })

  it('examplePath prefers /projects, then a GET without parameters the token may call', () => {
    expect(examplePath(null, OPERATIONS)).toBe('/projects')
    expect(examplePath(['GET /domains', 'GET /projects/{id}'], OPERATIONS)).toBe('/domains')
    expect(examplePath(['GET /projects/{id}'], OPERATIONS)).toBe('/projects')
    expect(examplePath(null, [])).toBe('/projects')
  })

  it('mcpAddExample adds the server to Claude Code with the bearer', () => {
    expect(mcpAddExample('https://p.test/mcp', 'tok')).toBe('claude mcp add --transport http panelalpha https://p.test/mcp --header "Authorization: Bearer tok"')
  })

  it('curlExample sends the bearer to the base URL', () => {
    expect(curlExample('https://p.test/api/engine/', 'tok', '/projects')).toBe('curl -H "Authorization: Bearer tok" https://p.test/api/engine/projects')
  })
})
