import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import { PLUGIN_OUTDATED_KEY } from './import-connection'

// The WordPress import's own sentences must exist in the app fixture.
const here = dirname(fileURLToPath(import.meta.url))
const fixture = JSON.parse(readFileSync(join(here, '../../../parity/fixtures/translation.en.json'), 'utf8')) as Record<string, unknown>

function lookup (key: string): unknown {
  return key.split('.').reduce<unknown>((node, part) => (node && typeof node === 'object' ? (node as Record<string, unknown>)[part] : undefined), fixture)
}

describe('WordPress import copy', () => {
  it.each([PLUGIN_OUTDATED_KEY])('%s is in the fixture', key => {
    expect(typeof lookup(key)).toBe('string')
  })
})
