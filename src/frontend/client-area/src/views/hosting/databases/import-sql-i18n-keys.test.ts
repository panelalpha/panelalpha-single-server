import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

// The keys of the SQL import dialog must exist in both fixtures (app and lite). Keys with a count are `_one` / `_other` in the fixtures;
// one of the forms is enough then.

const here = dirname(fileURLToPath(import.meta.url))
// src/views/hosting/databases/import-sql-i18n-keys.test.ts -> the package root (4 levels up).
const fixtureRoot = join(here, '../../../../parity/fixtures')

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
  'heading.hosting.databases.import.title',
  'heading.hosting.databases.import.info',
  'heading.hosting.databases.import.target',
  'heading.hosting.databases.import.targetUnknown',
  'button.databaseImport',
  'button.databaseImportChoose',
  'form.confirmDatabaseImport',
  'message.confirmAction',
  'message.loading',
  'message.instance.databaseTransfer.noFile',
]

// Literal `t('...')` keys of the source files: PAGE_KEYS must contain all of them, otherwise a typo passes the test.
const SOURCE_KEYS = [
  ...readFileSync(join(here, 'ImportSqlModal.vue'), 'utf8').matchAll(/\bt\(\u0027([^\u0027]+)\u0027\)/g),
].map(match => match[1])

describe('SQL import i18n keys', () => {
  it('lists each key without duplicates', () => {
    expect(new Set(PAGE_KEYS).size).toBe(PAGE_KEYS.length)
  })

  it('covers every literal t() key of the source', () => {
    expect(SOURCE_KEYS.filter(key => !PAGE_KEYS.includes(key))).toEqual([])
  })

  it.each(PAGE_KEYS)('%s exists in the app fixture', key => {
    expect(hasKey(app, key)).toBe(true)
  })

  it.each(PAGE_KEYS)('%s exists in the lite fixture', key => {
    expect(hasKey(lite, key)).toBe(true)
  })
})
