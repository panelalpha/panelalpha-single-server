import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

// The token dialog's project and permission choices and the token lists' Projects column read these keys; the texts are the panel's
// (`resources/lang/en/clientarea/translation.json`), mirrored in the app fixture.

const here = dirname(fileURLToPath(import.meta.url))
// src/views/account/settings/api → the package root (5 levels up).
const fixture = join(here, '../../../../../parity/fixtures/lite/translation.en.json')

type Flat = Record<string, string>

function flatten (node: unknown, prefix = '', out: Flat = {}): Flat {
  if (node && typeof node === 'object') {
    for (const [key, value] of Object.entries(node)) {
      flatten(value, prefix ? `${prefix}.${key}` : key, out)
    }
  } else if (prefix) {
    out[prefix] = String(node)
  }
  return out
}

const KEYS = [
  'settings.api.tokens.projects',
  'settings.api.tokens.projectsAll',
  'settings.api.tokens.projectsSome',
  'settings.api.tokens.projectsNone',
  'settings.api.tokens.projectsPick',
  'settings.api.tokens.projectsFixedOAuth',
  'settings.api.tokens.projectsFixedEarlier',
  'settings.api.tokens.editTitle',
  'settings.api.mcp.noCatalog',
  'settings.api.tokens.allProjects',
  'settings.api.tokens.noProjects',
  'settings.api.tokens.projectsOf',
  'settings.api.tokens.column.projects',
  'settings.api.rest.everything',
  'settings.api.rest.readOnly_one',
  'settings.api.rest.readOnly_other',
  'settings.api.rest.chosen',
  'settings.api.rest.pickerInfo',
  'settings.api.mcp.everything',
  'settings.api.mcp.readOnly_one',
  'settings.api.mcp.readOnly_other',
  'settings.api.mcp.chosen',
  'settings.api.mcp.pickerInfo',
]

describe('API token dialog i18n keys', () => {
  it('has every key of the project and permission choices and the Projects column in the app fixture', () => {
    const app = flatten(JSON.parse(readFileSync(fixture, 'utf8')))
    expect(KEYS.filter(key => !(key in app))).toEqual([])
  })
})
