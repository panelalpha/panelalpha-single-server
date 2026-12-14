import type { ProFeature } from './pro-features'
import { readFileSync } from 'node:fs'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import { PRO_FEATURES } from './pro-features'

const here = dirname(fileURLToPath(import.meta.url))
const root = resolve(here, '../../..')
const readText = (path: string) => readFileSync(join(root, path), 'utf8')

const FIXTURES = ['parity/fixtures/translation.en.json', 'parity/fixtures/lite/translation.en.json']
const VUE_FILES = [
  'src/app/shell/upgrade/ProFeatureModal.vue',
  'src/app/shell/upgrade/ProFeatureDetails.vue',
  'src/app/shell/navbar/AdminAreaDropdown.vue',
  'src/views/projects/project/topbar/InstanceTopBar.vue',
  'src/views/projects/project/advanced/pro-locked/ProLockedView.vue',
]

/** Every text key of a feature: the title, the text, the points and, when it has them, the highlights. */
function featureKeys (feature: ProFeature): string[] {
  const highlights = feature.highlights
  return [
    feature.titleKey,
    feature.textKey,
    ...feature.pointKeys,
    ...(highlights ? [highlights.titleKey, highlights.previewAltKey, ...highlights.items.flatMap(item => [item.nameKey, item.textKey])] : []),
  ]
}

function lookup (tree: unknown, key: string): unknown {
  return key.split('.').reduce<unknown>((node, part) => (node as Record<string, unknown> | undefined)?.[part], tree)
}

// `t('proFeature.x', { ..., defaultValue: '...' })` with literal strings, the call on one line.
function literalCalls (source: string): Array<{ key: string, defaultValue: string | undefined }> {
  const calls: Array<{ key: string, defaultValue: string | undefined }> = []
  for (const match of source.matchAll(/\bt\('(proFeature\.[\w.]+)'([^\n]*)/g)) {
    const dv = /defaultValue:\s*'([^']*)'/.exec(match[2]!)
    calls.push({ key: match[1]!, defaultValue: dv?.[1] })
  }
  return calls
}

describe('proFeature i18n keys', () => {
  const registryKeys = Object.values(PRO_FEATURES).flatMap(feature => featureKeys(feature))
  const literal = VUE_FILES.flatMap(file => literalCalls(readText(file)))

  it('finds the keys the registry and the components use', () => {
    expect(registryKeys.length).toBeGreaterThanOrEqual(5)
    expect(registryKeys).toContain('proFeature.adminArea.highlights.stripe.text')
    expect(literal.map(call => call.key).toSorted()).toEqual([
      'proFeature.adminArea.lockedLabel',
      'proFeature.comparePlans',
      'proFeature.comparePlans',
      'proFeature.includedIn.business',
      'proFeature.includedIn.pro',
      'proFeature.keepsWorking',
      'proFeature.keepsWorking',
      'proFeature.lockedPage.title',
      'proFeature.notNow',
      'proFeature.projectSharing.lockedLabel',
      'proFeature.projectSharing.lockedLabel',
    ])
  })

  for (const fixture of FIXTURES) {
    describe(`fixture ${fixture}`, () => {
      const tree = JSON.parse(readText(fixture)) as unknown

      it('has every registry key with the English default as its text', () => {
        for (const feature of Object.values(PRO_FEATURES)) {
          for (const key of featureKeys(feature)) {
            expect(lookup(tree, key)).toBe(feature.defaults[key])
          }
        }
      })

      it('has every literal key of the components with its defaultValue as text', () => {
        for (const call of literal) {
          expect(call.defaultValue).toBeDefined()
          expect(lookup(tree, call.key)).toBe(call.defaultValue)
        }
      })
    })
  }
})
