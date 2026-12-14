import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

// The texts of the login-details dialog (component and Info builders) must exist in both fixtures (app and lite).
// What the component and the builders render with them is asserted in their own tests.

const here = dirname(fileURLToPath(import.meta.url))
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

const KEYS = [
  'heading.hosting.ftp.modal.loginDetails.title',
  'heading.hosting.sftp.modal.loginDetails.title',
  'heading.hosting.ssh.modal.loginDetails.title',
  'heading.hosting.loginDetails.lead',
  'heading.hosting.loginDetails.host',
  'heading.hosting.loginDetails.port',
  'heading.hosting.loginDetails.username',
  'heading.hosting.loginDetails.command',
  'heading.hosting.loginDetails.passwordNote.ftp',
  'heading.hosting.loginDetails.passwordNote.sftp',
  'button.close',
  'button.copy',
]

describe('login details i18n keys', () => {
  it.each(KEYS)('%s exists in both fixtures', key => {
    expect(key in app).toBe(true)
    expect(key in lite).toBe(true)
  })
})
