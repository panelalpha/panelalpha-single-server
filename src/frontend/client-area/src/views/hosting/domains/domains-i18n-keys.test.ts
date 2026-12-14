import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import { TTL_OPTIONS } from './tunnels'

// Keys of the "Public address" dialog and its row button must exist in both fixtures (app and lite).

const here = dirname(fileURLToPath(import.meta.url))
// src/views/hosting/domains → the package root (4 levels up).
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

const PREFIX = 'heading.hosting.domains.publicAddress'

const PAGE_KEYS = [
  `${PREFIX}.title`,
  `${PREFIX}.info`,
  `${PREFIX}.empty`,
  `${PREFIX}.column.hostname`,
  `${PREFIX}.column.provider`,
  `${PREFIX}.column.purpose`,
  `${PREFIX}.column.validUntil`,
  `${PREFIX}.purposeDefault`,
  `${PREFIX}.usedByPreview`,
  `${PREFIX}.add`,
  `${PREFIX}.provider.panelalpha`,
  `${PREFIX}.provider.cloudflare`,
  `${PREFIX}.form.provider`,
  `${PREFIX}.form.hostname`,
  `${PREFIX}.form.hostnamePlaceholder.panelalpha`,
  `${PREFIX}.form.hostnamePlaceholder.cloudflare`,
  `${PREFIX}.form.ttl`,
  `${PREFIX}.tokenMissing`,
  `${PREFIX}.securityPage`,
  `${PREFIX}.meta.expires`,
  `${PREFIX}.meta.never`,
  `${PREFIX}.providerHint.panelalpha`,
  `${PREFIX}.providerHint.cloudflare`,
  'button.domain.publicAddress',
  'button.publicAddress.add',
  'button.publicAddress.delete',
  'button.publicAddress.copy',
  'button.cancel',
  'form.label.noSsl',
  'general.never',
  'notification.hosting.publicAddress.add.success',
  'notification.hosting.publicAddress.delete.success',
]

/** One label per lifetime of the select (the dialog reads the key by name). */
const TTL_KEYS = TTL_OPTIONS.map(option => `${PREFIX}.ttl.${option.key}`)

// Literal `t('...')` keys of the dialog: PAGE_KEYS must contain all of them, otherwise a typo passes the test.
const SOURCE_KEYS = ['PublicAddressModal.vue'].flatMap(file => {
  const source = readFileSync(join(here, file), 'utf8')
  return [...source.matchAll(/\bt\('([^']+)'(?:, \{[^}]*\})?\)/g)].map(match => match[1])
})
const NEW_SOURCE_KEYS = SOURCE_KEYS.filter(key => /publicAddress/.test(key))

describe('domains page i18n keys', () => {
  it('lists each key without duplicates', () => {
    expect(new Set(PAGE_KEYS).size).toBe(PAGE_KEYS.length)
  })

  it('covers every literal t() key of the dialog', () => {
    expect(NEW_SOURCE_KEYS.length).toBeGreaterThan(5)
    expect(NEW_SOURCE_KEYS.filter(key => !PAGE_KEYS.includes(key))).toEqual([])
  })

  it('lists one label per lifetime', () => {
    expect(TTL_KEYS).toHaveLength(4)
  })

  it.each([...PAGE_KEYS, ...TTL_KEYS])('%s exists in the app fixture', key => {
    expect(key in app).toBe(true)
  })

  it.each([...PAGE_KEYS, ...TTL_KEYS])('%s exists in the lite fixture', key => {
    expect(key in lite).toBe(true)
  })
})
