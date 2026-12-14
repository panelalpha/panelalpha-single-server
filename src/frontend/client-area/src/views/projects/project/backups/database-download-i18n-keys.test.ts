import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

// The keys of the database download must exist in both fixtures (app and lite), with the texts of its alerts. Keys with a count are `_one` / `_other` in the fixtures;
// one of the forms is enough then.

const here = dirname(fileURLToPath(import.meta.url))
// src/views/projects/project/backups/database-download-i18n-keys.test.ts -> the package root (5 levels up).
const fixtureRoot = join(here, '../../../../../parity/fixtures')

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

const app = flatten(JSON.parse(readFileSync(join(fixtureRoot, 'translation.en.json'), 'utf8')))
const lite = flatten(JSON.parse(readFileSync(join(fixtureRoot, 'lite/translation.en.json'), 'utf8')))

const hasKey = (flat: Flat, key: string) => key in flat || `${key}_one` in flat || `${key}_other` in flat

const PAGE_KEYS = [
  'button.databaseDownload',
  'message.instance.databaseTransfer.downloaded',
  'message.instance.databaseTransfer.imported',
  'message.instance.databaseTransfer.leftover',
  'message.instance.databaseTransfer.leftoverInUse',
]

const SOURCE = readFileSync(join(here, 'BackupsView.vue'), 'utf8')

describe('database download i18n keys', () => {
  it('lists each key without duplicates', () => {
    expect(new Set(PAGE_KEYS).size).toBe(PAGE_KEYS.length)
  })

  it('uses the button key in the view', () => {
    expect(SOURCE).toContain('t(\'button.databaseDownload\')')
  })

  it.each(PAGE_KEYS)('%s exists in the app fixture', key => {
    expect(hasKey(app, key)).toBe(true)
  })

  it.each(PAGE_KEYS)('%s exists in the lite fixture', key => {
    expect(hasKey(lite, key)).toBe(true)
  })
})
