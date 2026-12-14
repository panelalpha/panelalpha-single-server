import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import { NOT_CARRIED_KEYS, notCarriedLabelKey } from '@/entities/project/other-server-restore'

// The keys of "Create from backup" must exist in the app fixture.
const here = dirname(fileURLToPath(import.meta.url))
const fixture = JSON.parse(readFileSync(join(here, '../../../parity/fixtures/translation.en.json'), 'utf8')) as Record<string, unknown>

function lookup (key: string): unknown {
  return key.split('.').reduce<unknown>((node, part) => (node && typeof node === 'object' ? (node as Record<string, unknown>)[part] : undefined), fixture)
}

const KEYS = [
  'heading.onboarding.instanceSource.backup.title',
  'heading.onboarding.instanceSource.backup.subtitle',
  'heading.onboarding.chooseBackup.title',
  'heading.onboarding.chooseBackup.subtitle',
  'heading.onboarding.chooseBackup.empty',
  'heading.onboarding.chooseBackup.type.manual',
  'heading.onboarding.chooseBackup.type.automatic',
  'heading.onboarding.chooseBackup.noServiceOnServer',
  // A restore onto another server (the wizard). The copy dialogs carry no such note.
  'heading.instance.otherServerRestore.restore',
  'heading.instance.otherServerRestore.notCarried',
  ...NOT_CARRIED_KEYS.map(key => notCarriedLabelKey(key)),
]

describe('Create from backup copy', () => {
  it.each(KEYS)('%s is in the fixture', key => {
    expect(typeof lookup(key)).toBe('string')
  })
})
