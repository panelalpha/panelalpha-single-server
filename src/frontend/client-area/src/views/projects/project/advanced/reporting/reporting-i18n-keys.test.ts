import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

// Keys of the Reporting screen must exist in the app fixture: the page is the legacy app's (`views/instance/advanced/Reporting.vue`,
// panel master), which the lite app never had, and the texts are the old API's (`resources/lang/en/clientarea/translation.json`).

const here = dirname(fileURLToPath(import.meta.url))
// src/views/projects/project/advanced/reporting → the package root (6 levels up).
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

/** Keys as ReportingView.vue, the sidebar and the route title pass them to `t(...)`. */
const PAGE_KEYS = [
  'title.reporting',
  'heading.instance.advanced.reporting.title',
  'heading.instance.advanced.reporting.tag.title',
  'heading.instance.advanced.reporting.tag.subtitle',
  'heading.instance.advanced.reporting.tag.disabledNote',
  'notification.instance.settings.update',
]

describe('Reporting i18n keys', () => {
  it('has every key of the screen in the app fixture', () => {
    expect(PAGE_KEYS.filter(key => !(key in app))).toEqual([])
  })
})
