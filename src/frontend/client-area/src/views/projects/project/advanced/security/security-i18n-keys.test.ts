import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import { SSL_CHECK_STATUS_COLOR } from './ssl-check'

// Keys of the site password card, the SSL check dialog, the Cloudflare token card and the SFTP "Disconnect sessions" row must exist in both fixtures (app and lite).
// Keys with a count (`count`) are `_one` / `_other` in the fixtures; one of the forms is enough then.

const here = dirname(fileURLToPath(import.meta.url))
// src/views/projects/project/advanced/security → the package root (6 levels up).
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
  'heading.instance.advanced.security.sitePassword.title',
  'heading.instance.advanced.security.sitePassword.subtitle',
  'heading.instance.advanced.security.sitePassword.modal.set.title',
  'heading.instance.advanced.security.sitePassword.modal.set.info',
  'heading.instance.advanced.security.sitePassword.modal.unset.title',
  'heading.instance.advanced.security.sitePassword.modal.unset.info',
  'heading.instance.advanced.security.sslCheck.title',
  'heading.instance.advanced.security.sslCheck.info',
  'heading.instance.advanced.security.sslCheck.public',
  'heading.instance.advanced.security.sslCheck.engine',
  'heading.instance.advanced.security.sslCheck.issuer',
  'heading.instance.advanced.security.sslCheck.names',
  'heading.instance.advanced.security.sslCheck.expires',
  'heading.instance.advanced.security.sslCheck.notInstalled',
  'heading.instance.advanced.security.cloudflareToken.title',
  'heading.instance.advanced.security.cloudflareToken.subtitle',
  'heading.instance.advanced.security.cloudflareToken.field',
  'heading.instance.advanced.security.cloudflareToken.status.set',
  'heading.instance.advanced.security.cloudflareToken.status.notSet',
  'heading.instance.advanced.security.cloudflareToken.modal.set.title',
  'heading.instance.advanced.security.cloudflareToken.modal.set.info',
  'heading.instance.advanced.security.cloudflareToken.modal.remove.title',
  'heading.instance.advanced.security.cloudflareToken.modal.remove.info',
  'heading.instance.advanced.security.cloudflareToken.modal.force.title',
  'heading.instance.advanced.security.cloudflareToken.modal.force.info',
  'heading.hosting.sftp.modal.killSessions.title',
  'heading.hosting.sftp.modal.killSessions.message',
  'form.label.password',
  'button.sitePassword.turnOn',
  'button.sitePassword.turnOff',
  'button.sslCheck',
  'button.sftp.killSessions',
  'button.cloudflareToken.set',
  'button.cloudflareToken.save',
  'button.cloudflareToken.remove',
  'button.cloudflareToken.removeAll',
  'button.cancel',
  'notification.instance.sitePassword.set.success',
  'notification.instance.sitePassword.unset.success',
  'notification.hosting.sftp.killSessions.success',
  'notification.instance.cloudflareToken.set.success',
  'notification.instance.cloudflareToken.remove.success',
]

/** One label per verdict of the Engine ssl-check (the dialog reads the key by status). */
const STATUS_KEYS = Object.keys(SSL_CHECK_STATUS_COLOR).map(status => `heading.instance.advanced.security.sslCheck.status.${status}`)

// Literal `t('...')` keys of the new components: PAGE_KEYS must contain all of them, otherwise a typo passes the test.
const SOURCE_KEYS = ['SitePasswordCard.vue', 'SslCheckModal.vue', 'SslCertificateCard.vue', 'CloudflareTokenCard.vue'].flatMap(file => {
  const source = readFileSync(join(here, file), 'utf8')
  return [...source.matchAll(/\bt\('([^']+)'\)/g)].map(match => match[1])
})
// The cards' other keys are covered by their own tests.
const NEW_SOURCE_KEYS = SOURCE_KEYS.filter(key => /sitePassword|sslCheck|cloudflareToken/.test(key))

describe('security page i18n keys', () => {
  it('lists each key without duplicates', () => {
    expect(new Set(PAGE_KEYS).size).toBe(PAGE_KEYS.length)
  })

  it('covers every literal t() key of the new cards', () => {
    expect(NEW_SOURCE_KEYS.filter(key => !PAGE_KEYS.includes(key))).toEqual([])
  })

  it('lists the ten SSL check verdict labels', () => {
    expect(STATUS_KEYS).toHaveLength(10)
  })

  it.each([...PAGE_KEYS, ...STATUS_KEYS])('%s exists in the app fixture', key => {
    expect(hasKey(app, key)).toBe(true)
  })

  it.each([...PAGE_KEYS, ...STATUS_KEYS])('%s exists in the lite fixture', key => {
    expect(hasKey(lite, key)).toBe(true)
  })
})
