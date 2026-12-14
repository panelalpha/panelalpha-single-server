import type { GitLiveStatus, SourceDeployView } from '@/views/projects/project/general/source-info'
import { readFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import { filesSourceChip, gitSourceChip, installationChip } from '@/views/projects/project/general/source-info'

// Every text key the three source cards (Git, Files, WordPress "Installation") can render must exist in the fixtures:
// the texts of the panel's translation (resources/lang/en/clientarea/translation.json). The Git and Files cards are
// app-lite only, so the `source.*` keys are checked in the lite fixture only. The rest is checked in both fixtures.

const here = dirname(fileURLToPath(import.meta.url))
// The package root (6 levels up).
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

const SOURCES = [
  'GitSourceInfoCard.vue',
  'FilesSourceInfoCard.vue',
  'InstallationInfoCard.vue',
  'SourceInfoCardShell.vue',
].map(file => join(here, file))

const SOURCE_PREFIX = 'heading.instance.siteDetails.source.'

/** Keys of the source cards that only the lite fixture has (the Git and Files cards are app-lite only; the plural key is checked with its `_one` and `_other`). */
const LITE_ONLY = [
  'heading.instance.siteDetails.source.title',
  'heading.instance.siteDetails.source.repository',
  'heading.instance.siteDetails.source.files',
  'heading.instance.siteDetails.source.database',
  'heading.instance.siteDetails.source.database.notCreated',
  'heading.instance.siteDetails.source.deployed',
  'heading.instance.siteDetails.source.deploying',
  'heading.instance.siteDetails.source.deployFailed',
  'heading.instance.siteDetails.source.upToDate',
  'heading.instance.siteDetails.source.newCommits_one',
  'heading.instance.siteDetails.source.newCommits_other',
  'heading.instance.siteDetails.source.deployNew',
  'heading.instance.siteDetails.source.uploaded',
  'heading.instance.siteDetails.source.waitingForFiles',
  'heading.instance.siteDetails.source.waitingForFilesHint',
  'button.manageGit',
  'button.redeploy',
  'button.uploadNewVersion',
]

/** Keys of the source cards that both fixtures have. */
const BOTH = [
  'heading.instance.siteDetails.installation.title',
  'heading.instance.siteDetails.installation.current.wordpress',
  'heading.instance.siteDetails.installation.current.system',
  'heading.instance.siteDetails.installation.updateAvailable',
  'message.status.install.failed',
  'message.status.install.no',
  'message.status.install.inProgress',
  'message.status.update.inProgress',
  'general.wordpress',
  'general.woocommerce',
  'button.try',
  'button.installNow',
  'button.manage',
  'button.wordpress.update',
  'button.woocommerce.update',
]

// Only single-quoted t('...') literals are read; the chip keys are covered by calling the chip rules below.
const literal = (source: string) => [...source.matchAll(/\bt\('([^']+)'/g)].map(match => match[1] as string)

function deploy (patch: Partial<SourceDeployView>): SourceDeployView {
  return {
    state: '',
    at: '',
    waitingForFiles: false,
    ...patch,
  } as SourceDeployView
}

const live = (patch: Partial<GitLiveStatus>): GitLiveStatus => ({ loaded: true, commitsBehind: 0, ...patch } as GitLiveStatus)

/** The keys the chip rules return for every state, because the cards read them with a dynamic `t(item.key)`. */
function chipKeys (): string[] {
  const chips = [
    ...(['', 'running', 'failed', 'finished'] as const).flatMap(state => [
      gitSourceChip(true, deploy({ state }), live({ commitsBehind: 0 })),
      gitSourceChip(true, deploy({ state }), live({ commitsBehind: 3 })),
      filesSourceChip(deploy({ state })),
      filesSourceChip(deploy({ state, at: '2026-01-01' })),
    ]),
    filesSourceChip(deploy({ waitingForFiles: true })),
    ...[true, false].flatMap(installFailed => [true, false].flatMap(updateInProgress => [true, false].flatMap(updateAvailable => [
      installationChip({ installFailed, updateInProgress, updateAvailable, wordpressVersion: '6.4.0' }),
    ]))),
  ]
  return chips.flatMap(chip => (chip ? [chip.key] : []))
}

/** The plural key is read as `newCommits` with a count, and the fixture holds its `_one` and `_other` forms. */
function withPlural (key: string): string[] {
  return key === `${SOURCE_PREFIX}newCommits` ? [`${key}_one`, `${key}_other`] : [key]
}

describe('source cards i18n keys', () => {
  it('covers every literal t() key of the cards and the shell', () => {
    const used = SOURCES.flatMap(file => literal(readFileSync(file, 'utf8')))
    expect(used.filter(key => !LITE_ONLY.includes(key) && !BOTH.includes(key))).toEqual([])
  })

  it('covers every key the chip rules return', () => {
    const used = chipKeys().flatMap(key => withPlural(key))
    expect(used.length).toBeGreaterThan(0)
    expect(used.filter(key => !LITE_ONLY.includes(key) && !BOTH.includes(key))).toEqual([])
  })

  it.each(LITE_ONLY)('%s exists in the lite fixture', key => {
    expect(key in lite).toBe(true)
  })

  it.each(BOTH)('%s exists in both fixtures', key => {
    expect(key in app).toBe(true)
    expect(key in lite).toBe(true)
  })
})
