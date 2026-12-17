import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

// Keys of the permissions dialog and of the upload from a URL must exist in both fixtures (app and lite).

const here = dirname(fileURLToPath(import.meta.url))
// src/views/hosting/file-manager → the package root (4 levels up).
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

const PLURAL_KEYS = [
  'message.fileManager.clipboard.copied',
  'message.fileManager.clipboard.cut',
]

const KEYS = [
  'heading.hosting.fileManager.permissions.title',
  'heading.hosting.fileManager.fetchUrl.title',
  'button.fileManager.permissions',
  'button.fileManager.fetchUrl',
  'message.fileManager.properties.mode',
  'message.fileManager.permissions.fieldMode',
  'message.fileManager.permissions.hint',
  'message.fileManager.permissions.invalid',
  'message.fileManager.permissions.success',
  'message.fileManager.fetchUrl.fieldUrl',
  'message.fileManager.fetchUrl.fieldFilename',
  'message.fileManager.fetchUrl.hint',
  'message.fileManager.fetchUrl.invalidUrl',
  'message.fileManager.fetchUrl.success',
]

// Literal `t('...')` keys of the two dialogs: KEYS must contain all of them, otherwise a typo passes the test.
const SOURCE_KEYS = ['modals/FmPermissionsModal.vue', 'modals/FmFetchUrlModal.vue'].flatMap(file => {
  const source = readFileSync(join(here, file), 'utf8')
  return [...source.matchAll(/\bt\('([^']+)'\)/g)].map(match => match[1])
})
const NEW_SOURCE_KEYS = SOURCE_KEYS.filter(key => /permissions|fetchUrl/.test(key))

describe('file manager i18n keys', () => {
  it('lists each key without duplicates', () => {
    expect(new Set(KEYS).size).toBe(KEYS.length)
  })

  it('covers every literal t() key of the two dialogs', () => {
    expect(NEW_SOURCE_KEYS.length).toBeGreaterThan(5)
    expect(NEW_SOURCE_KEYS.filter(key => !KEYS.includes(key))).toEqual([])
  })

  it.each(KEYS)('%s exists in the app fixture', key => {
    expect(key in app).toBe(true)
  })

  it.each(KEYS)('%s exists in the lite fixture', key => {
    expect(key in lite).toBe(true)
  })

  it.each(PLURAL_KEYS)('%s exists in the app fixture', key => {
    expect(hasKey(app, key)).toBe(true)
    expect(`${key}_one` in app).toBe(true)
    expect(`${key}_other` in app).toBe(true)
  })

  it.each(PLURAL_KEYS)('%s exists in the lite fixture', key => {
    expect(hasKey(lite, key)).toBe(true)
    expect(`${key}_one` in lite).toBe(true)
    expect(`${key}_other` in lite).toBe(true)
  })
})
