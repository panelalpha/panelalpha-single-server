import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import { WP_LANGUAGES } from '@/entities/wordpress/wp-languages'

// The keys of the site language row must exist in both fixtures (app and lite): the row label, the saved message and one label per language.

const here = dirname(fileURLToPath(import.meta.url))
// src/views/projects/project/advanced/details -> the package root (6 levels up).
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

const PAGE_KEYS = [
  'heading.instance.advanced.siteDetails.card.site.language',
  'notification.instance.siteLanguage.success',
]

const LANGUAGE_KEYS = WP_LANGUAGES.map(code => `languages.${code}`)

// Literal `t('...')` keys of the row: PAGE_KEYS must contain all of them, otherwise a typo passes the test.
const SOURCE_KEYS = [...readFileSync(join(here, 'SiteLanguageSelect.vue'), 'utf8').matchAll(/\bt\('([^']+)'\)/g)].map(match => match[1])

describe('site language row i18n keys', () => {
  it('lists each key without duplicates', () => {
    expect(new Set(PAGE_KEYS).size).toBe(PAGE_KEYS.length)
  })

  it('covers every literal t() key of the row', () => {
    expect(SOURCE_KEYS.filter(key => !PAGE_KEYS.includes(key))).toEqual([])
  })

  it.each([...PAGE_KEYS, ...LANGUAGE_KEYS])('%s exists in the app fixture', key => {
    expect(key in app).toBe(true)
  })

  it.each([...PAGE_KEYS, ...LANGUAGE_KEYS])('%s exists in the lite fixture', key => {
    expect(key in lite).toBe(true)
  })
})
