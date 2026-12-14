import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

// The "Running with Errors" texts must exist in both fixtures of the panel's translation
// (resources/lang/en/clientarea/translation.json).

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

const fixtures = {
  app: flatten(JSON.parse(readFileSync(join(fixtureRoot, 'translation.en.json'), 'utf8'))),
  lite: flatten(JSON.parse(readFileSync(join(fixtureRoot, 'lite/translation.en.json'), 'utf8'))),
}

const sources = [
  readFileSync(join(here, 'RunningWithErrorsChip.vue'), 'utf8'),
  readFileSync(join(here, '../../../views/projects/project/topbar/InstanceStatusTabAlert.vue'), 'utf8'),
  readFileSync(join(here, '../../../views/projects/project/RunningWithErrorsWarning.vue'), 'utf8'),
  readFileSync(join(here, '../../../views/projects/InstanceSubinstanceIndicator.vue'), 'utf8'),
].join('\n')

const KEYS = ['message.status.runningWithErrors', 'tooltip.instance.runningWithErrors']

describe('running with errors i18n keys', () => {
  it.each(Object.keys(fixtures) as (keyof typeof fixtures)[])('every key is in the %s fixture', name => {
    expect(KEYS.filter(key => !fixtures[name][key])).toEqual([])
    expect(fixtures[name]['message.status.runningWithErrors']).toBe('Running with Errors')
  })

  it('the components use exactly these keys', () => {
    for (const key of KEYS) {
      expect(sources).toContain(`t('${key}')`)
    }
  })
})
