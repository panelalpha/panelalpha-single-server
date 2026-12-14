import { readdirSync, readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import i18next from 'i18next'
import { describe, expect, it } from 'vitest'
import { BACKUP_KEY_COPY, backupKeyCount, backupKeyText } from './backup-key-copy'

// The texts of the Backup key row and its dialogs (`settings.backupKey.*`) are used through `backupKeyText` / `backupKeyCount`, which
// give the English text as `defaultValue`. This test keeps the list and the views together, and checks that the shared keys they use
// with a plain `t()` are in the translation.

const here = dirname(fileURLToPath(import.meta.url))
// src/views/account/settings/backup-key → package root (5 levels up).
const fixture = join(here, '../../../../../parity/fixtures/lite/translation.en.json')

function flatten (node: unknown, prefix = '', out: Record<string, string> = {}): Record<string, string> {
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

const sources = readdirSync(here)
  .filter(name => (name.endsWith('.vue') || name.endsWith('.ts')) && !name.includes('.test.') && name !== 'backup-key-copy.ts')
  .map(name => readFileSync(join(here, name), 'utf8'))
  .join('\n')

const ACTIONS = ['enable', 'rotate', 'remove']
const MODAL_PARTS = ['title', 'acknowledge', 'confirm']

/** The keys the sources name: the literal ones, and the ones a template builds from the action of the confirmation. */
function usedKeys (): Set<string> {
  const used = new Set<string>()
  for (const match of sources.matchAll(/'(settings\.backupKey\.[\w.]+)'/g)) {
    used.add(match[1]!)
  }
  for (const action of ACTIONS) {
    for (const part of MODAL_PARTS) {
      used.add(`settings.backupKey.${action}Modal.${part}`)
    }
  }
  return used
}

const plural = (key: string) => key.replace(/_(?:one|other)$/, '')

describe('backup key i18n keys', () => {
  it('every key the tab uses has a default text', () => {
    const known = new Set(Object.keys(BACKUP_KEY_COPY).map(key => plural(key)))
    expect([...usedKeys()].filter(key => !known.has(key))).toEqual([])
  })

  it('every default text is used', () => {
    const used = usedKeys()
    expect(Object.keys(BACKUP_KEY_COPY).filter(key => !used.has(plural(key)))).toEqual([])
  })

  it('the confirmation builds its keys from its three actions', () => {
    expect(sources).toContain('`settings.backupKey.${action}Modal.title`')
    expect(sources).toContain('`settings.backupKey.${action}Modal.acknowledge`')
    expect(sources).toContain('`settings.backupKey.${props.action}Modal.confirm`')
  })

  it('the tab reads its own keys only through the helpers', () => {
    expect([...sources.matchAll(/\bt\('(settings\.backupKey\.[^']+)'/g)].map(match => match[1])).toEqual([])
  })

  it.each([...new Set([...sources.matchAll(/\bt\('([^']+)'/g)].map(match => match[1]!))])('%s of the shared translation exists', key => {
    expect(key in lite).toBe(true)
  })

  it('a text reads as its default until the translation has the key, then as the translation', async () => {
    const i18n = i18next.createInstance()
    await i18n.init({ lng: 'en', resources: { en: { translation: {} } }, interpolation: { escapeValue: false } })
    const t = (key: string, options?: Record<string, unknown>) => i18n.t(key, options ?? {})

    expect(backupKeyText(t)('settings.backupKey.rotate')).toBe('Rotate Key')
    expect(backupKeyText(t)('settings.backupKey.rotateFull', { max: 16 })).toContain('already keeps 16 backup keys')
    expect(backupKeyCount(t)('settings.backupKey.exportModal.earlier', 1)).toBe('The file also holds 1 earlier key.')
    expect(backupKeyCount(t)('settings.backupKey.exportModal.earlier', 3)).toBe('The file also holds 3 earlier keys.')

    i18n.addResourceBundle('en', 'translation', { settings: { backupKey: { rotate: 'Change key' } } }, true, true)
    expect(backupKeyText(t)('settings.backupKey.rotate')).toBe('Change key')
  })

  it('no text names a key of the panel, a person or an address', () => {
    for (const text of Object.values(BACKUP_KEY_COPY)) {
      expect(text).not.toMatch(/https?:\/\/|@/)
    }
  })
})
