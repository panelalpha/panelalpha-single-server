import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

// The keys of the search and replace card must exist in both fixtures (app and lite). Keys with a count are `_one` / `_other` in the fixtures;
// one of the forms is enough then.

const here = dirname(fileURLToPath(import.meta.url))
// src/views/projects/project/advanced/developer-settings -> the package root (6 levels up).
const fixtureRoot = join(here, '../../../../../../parity/fixtures')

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
  'heading.instance.advanced.developer.searchReplace.title',
  'heading.instance.advanced.developer.searchReplace.subtitle',
  'heading.instance.advanced.developer.searchReplace.search',
  'heading.instance.advanced.developer.searchReplace.replacement',
  'heading.instance.advanced.developer.searchReplace.dryRun',
  'heading.instance.advanced.developer.searchReplace.modal.title',
  'heading.instance.advanced.developer.searchReplace.modal.info',
  'button.searchReplace.run',
  'form.confirmSearchReplace',
  'message.confirmAction',
  'message.instance.searchReplace.dryRun',
  'message.instance.searchReplace.done',
]

// Literal `t('...')` keys of the card: PAGE_KEYS must contain all of them, otherwise a typo passes the test.
const SOURCE_KEYS = [...readFileSync(join(here, 'SearchReplaceCard.vue'), 'utf8').matchAll(/\bt\('([^']+)'\)/g)].map(match => match[1])

describe('search and replace card i18n keys', () => {
  it('lists each key without duplicates', () => {
    expect(new Set(PAGE_KEYS).size).toBe(PAGE_KEYS.length)
  })

  it('covers every literal t() key of the card', () => {
    expect(SOURCE_KEYS.filter(key => !PAGE_KEYS.includes(key))).toEqual([])
  })

  it.each(PAGE_KEYS)('%s exists in the app fixture', key => {
    expect(hasKey(app, key)).toBe(true)
  })

  it.each(PAGE_KEYS)('%s exists in the lite fixture', key => {
    expect(hasKey(lite, key)).toBe(true)
  })
})
