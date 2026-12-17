import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

// Every literal `t('…')` key of Settings > AI Console must exist in the lite fixture, a copy of the panel's translation
// (resources/lang/en/clientarea/translation.json): a key missing there shows as the raw key on the page.

const here = dirname(fileURLToPath(import.meta.url))
// The package root (5 levels up).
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

const lite = flatten(JSON.parse(readFileSync(fixture, 'utf8')))
const FILES = ['AiConsoleSettings.vue', 'AiConsoleRemoveKeyModal.vue', 'ai-console-settings.ts']
const keys = [...new Set(FILES.flatMap(file => [...readFileSync(join(here, file), 'utf8').matchAll(/\bt\('([^']+)'/g)].map(match => match[1] as string)))]

describe('AI Console settings i18n keys', () => {
  it('finds the keys of the form and the Remove key dialog', () => {
    expect(keys).toEqual(expect.arrayContaining([
      'heading.aiConsole.settings.apiKey',
      'heading.aiConsole.settings.removeKey.action',
      'heading.aiConsole.settings.removeKey.title',
      'heading.aiConsole.settings.removeKey.removed',
    ]))
  })

  // A plural key exists as its `_one` / `_other` forms.
  it.each(keys)('%s exists in the lite fixture', key => {
    expect(key in lite || `${key}_one` in lite).toBe(true)
  })
})
