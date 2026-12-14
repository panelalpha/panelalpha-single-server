import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

// The keys of "Access details" (the popup of "Open Project" and of a click on the project's address) must exist in both
// fixtures: the texts of the panel's translation (resources/lang/en/clientarea/translation.json, "accessDetails").

const here = dirname(fileURLToPath(import.meta.url))
// The package root (6 levels up).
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

const SOURCES = [
  join(here, 'AppAccessDetails.vue'),
  join(here, 'AccessDetailsPopup.vue'),
]

/** The literal `t('…')` keys, and the field labels `heading.instance.accessDetails.field.${row.kind}` builds. */
const KEYS = [
  'heading.instance.accessDetails.title',
  'heading.instance.accessDetails.info',
  'heading.instance.accessDetails.unavailable',
  'heading.instance.accessDetails.field.username',
  'heading.instance.accessDetails.field.email',
  'heading.instance.accessDetails.field.password',
  'heading.instance.accessDetails.dontShowAgain',
  'heading.instance.accessDetails.loginInfo',
  'button.showAccessDetails',
  'button.openProject',
  'button.close',
  'button.copy',
  'activityLog.action.user.instance.app_credentials.reveal',
  'activityLog.action.user.instance.app_credentials.dismiss',
]

/** Keys of the earlier screens of the access details: no fixture keeps them. */
const GONE = [
  'heading.instance.accessDetails.appLoginTitle',
  'button.hideAccessDetails',
  'heading.instance.accessDetails.hidden',
  'button.openLoginPage',
  'heading.instance.accessDetails.field.loginPage',
  'heading.instance.accessDetails.dontShowAgainWarning',
]

const literal = (source: string) => [...source.matchAll(/\bt\('([^']+)'/g)].map(match => match[1])

describe('access details i18n keys', () => {
  it('covers every literal t() key of the components', () => {
    const used = SOURCES.flatMap(file => literal(readFileSync(file, 'utf8')))
    expect(used.filter(key => !KEYS.includes(key as string))).toEqual([])
  })

  it.each(KEYS)('%s exists in both fixtures', key => {
    expect(key in app).toBe(true)
    expect(key in lite).toBe(true)
  })

  it.each(GONE)('%s is gone from both fixtures', key => {
    expect(key in app).toBe(false)
    expect(key in lite).toBe(false)
  })
})
