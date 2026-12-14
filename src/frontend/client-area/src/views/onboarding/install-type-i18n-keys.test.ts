import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

// The texts of the compact installation type step must exist in both CA fixtures (the e2e fake serves the lite one).
const here = dirname(fileURLToPath(import.meta.url))
const FIXTURES = ['translation.en.json', 'lite/translation.en.json'] as const

function readFixture (name: string): Record<string, unknown> {
  return JSON.parse(readFileSync(join(here, '../../../parity/fixtures', name), 'utf8')) as Record<string, unknown>
}

// Looks a key up as i18next does: at each level the longest remaining flat key first, then the nested part.
function lookup (node: unknown, key: string): unknown {
  if (key === '') {
    return node
  }
  if (!node || typeof node !== 'object') {
    return undefined
  }
  const record = node as Record<string, unknown>
  const parts = key.split('.')
  for (let length = parts.length; length >= 1; length--) {
    const head = parts.slice(0, length).join('.')
    if (head in record) {
      const found = lookup(record[head], parts.slice(length).join('.'))
      if (found !== undefined) {
        return found
      }
    }
  }
  return undefined
}

const KEYS = [
  'heading.onboarding.instanceSource.go.lockedSubtitle',
  'button.connect.default',
]

describe('Installation type step copy', () => {
  describe.each(FIXTURES)('%s', name => {
    const fixture = readFixture(name)

    it.each(KEYS)('%s is a string', key => {
      expect(typeof lookup(fixture, key)).toBe('string')
    })
  })
})
