import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { type CatalogDump, formatTranslation, humanise, labelSlug, mergeLabels, operationLabels, toolLabels } from './tool-labels'

interface AppLabels {
  labelSlug: (value: string) => string
  humanise: (value: string) => string
}

const APP_MODULE = join(import.meta.dirname, '..', '..', 'src', 'entities', 'api-access', 'risk-groups.ts')

const DUMP: CatalogDump = {
  mcp: [
    { name: 'project_list', summary: 'List projects' },
    { name: 'domain_add', summary: '  ' },
    { name: 'secret_get' },
  ],
  rest: [
    { key: 'GET /projects/{username}', summary: 'Get a project' },
    { key: 'DELETE /projects/{username}', summary: null },
  ],
}

describe('tool labels', () => {
  it('uses the summary, else the humanised name, under the slug', () => {
    expect(toolLabels(DUMP)).toEqual({ domain_add: 'Domain add', project_list: 'List projects', secret_get: 'Secret get' })
    expect(operationLabels(DUMP)).toEqual({ delete_projects_username: 'Delete projects', get_projects_username: 'Get a project' })
  })

  it('slugs and humanises exactly like the app', async () => {
    const app = await import(APP_MODULE) as AppLabels
    for (const value of ['project_list', 'GET /projects/{username}/domains', 'POST /projects/verify-new-username', 'mysql.database_get', '__x__', '---']) {
      expect(labelSlug(value)).toBe(app.labelSlug(value))
      expect(humanise(value)).toBe(app.humanise(value))
    }
  })

  it('refuses two entries with one key', () => {
    expect(() => toolLabels({ mcp: [{ name: 'a-b' }, { name: 'a_b' }], rest: [] })).toThrow('"a_b"')
  })

  it('merges into apiAccess and leaves every other key as it is', () => {
    const translation = {
      title: { login: 'Login' },
      apiAccess: { picker: { search: 'Search' }, tools: { project_list: 'Old', gone_tool: 'Gone' }, operations: {} },
    }

    const merged = mergeLabels(translation, DUMP)
    expect(merged.translation.title).toEqual({ login: 'Login' })
    expect(merged.translation.apiAccess?.picker).toEqual({ search: 'Search' })
    expect(merged.translation.apiAccess?.tools).toEqual({ domain_add: 'Domain add', gone_tool: 'Gone', project_list: 'List projects', secret_get: 'Secret get' })
    expect([merged.added, merged.changed, merged.removed]).toEqual([4, 1, 0])
    expect(translation.apiAccess.tools.project_list).toBe('Old')

    const pruned = mergeLabels(translation, DUMP, true)
    expect(Object.keys(pruned.translation.apiAccess?.tools as object)).toEqual(['domain_add', 'project_list', 'secret_get'])
    expect(pruned.removed).toBe(1)
  })

  it('writes four spaces, UTF-8 as is and a final newline', () => {
    expect(formatTranslation({ a: { b: 'Connecting…' } })).toBe('{\n    "a": {\n        "b": "Connecting…"\n    }\n}\n')
  })
})
