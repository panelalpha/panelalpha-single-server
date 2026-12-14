import { readdirSync, readFileSync, statSync } from 'node:fs'
import { dirname, join, relative } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

// A text shown through `<i18next>` fills its slots with single braces: `{link}`. A `{{link}}` there is left alone by `t()`
// and then filled by the inner `{link}`, so the page shows "{Security}". Plain `t(key, values)` texts use `{{ }}` and are
// not looked at here: only the keys that reach an `<i18next :translation="t(...)">` element are checked.

const here = dirname(fileURLToPath(import.meta.url))
const srcRoot = join(here, '..')
const pkgRoot = join(srcRoot, '..')
const fixtureRoot = join(pkgRoot, 'parity/fixtures')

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

function vueFiles (dir: string): string[] {
  return readdirSync(dir).flatMap(name => {
    const path = join(dir, name)
    if (statSync(path).isDirectory()) {
      return vueFiles(path)
    }
    return name.endsWith('.vue') && !name.endsWith('.test.vue') ? [path] : []
  })
}

interface Use {
  file: string
  key: string
  defaultValue: string | null
}

interface Scan {
  literal: Use[]
  runtime: Record<string, number>
}

/** `<i18next ...>` openings of one source text; the element is written on one line (the guard fails on any other shape). */
export function scanI18next (file: string, source: string): Scan {
  const scan: Scan = { literal: [], runtime: {} }
  for (const line of source.split('\n')) {
    if (!/<i18next(?=\s|$)/.test(line)) {
      continue
    }
    const literal = /:translation="t\('([^']+)'(?:,.*)?\)"/.exec(line)
    if (literal) {
      const defaultValue = /defaultValue:\s*'([^']*)'/.exec(line)
      scan.literal.push({ file, key: literal[1], defaultValue: defaultValue ? defaultValue[1] : null })
    } else {
      scan.runtime[file] = (scan.runtime[file] ?? 0) + 1
    }
  }
  return scan
}

/** Problems of one `<i18next>` use: a `{{` in a text it shows, or a key without any text. */
export function checkUse (use: Use, texts: { app?: string, lite?: string }): string[] {
  const problems: string[] = []
  if (texts.app?.includes('{{')) {
    problems.push(`${use.key}: app fixture has {{`)
  }
  if (texts.lite?.includes('{{')) {
    problems.push(`${use.key}: lite fixture has {{`)
  }
  if (use.defaultValue?.includes('{{')) {
    problems.push(`${use.key}: defaultValue has {{`)
  }
  if (texts.app === undefined && texts.lite === undefined && use.defaultValue === null) {
    problems.push(`${use.key}: no text in a fixture and no defaultValue`)
  }
  return problems
}

const scans = vueFiles(srcRoot).map(path => scanI18next(relative(pkgRoot, path), readFileSync(path, 'utf8')))
const literalUses = scans.flatMap(scan => scan.literal)
const runtimeUses = scans.reduce<Record<string, number>>((all, scan) => ({ ...all, ...scan.runtime }), {})

// The one element that picks its key at run time, and the keys it can pick (`sslTooltipAlert`).
const RUNTIME_FILE = 'src/entities/ssl/ui/PendingSslTooltip.vue'
const RUNTIME_KEYS = [
  'tooltip.hosting.dns.status.failed',
  'tooltip.hosting.dns.status.awaiting',
  'tooltip.hosting.dns.status.pending.alert',
]

describe('<i18next> texts use single-brace slots', () => {
  it('finds the literal keys (an empty scan cannot pass)', () => {
    expect(new Set(literalUses.map(use => use.key)).size).toBeGreaterThanOrEqual(19)
  })

  it('allows exactly one run-time <i18next>, with the keys of sslTooltipAlert', () => {
    expect(runtimeUses).toEqual({ [RUNTIME_FILE]: 1 })
    const status = readFileSync(join(srcRoot, 'entities/ssl/ui/ssl-status.ts'), 'utf8')
    for (const key of RUNTIME_KEYS) {
      expect(status).toContain(`'${key}'`)
    }
  })

  const keys = [...new Set([...literalUses.map(use => use.key), ...RUNTIME_KEYS])].toSorted()
  it.each(keys)('%s has no {{ in a fixture or in its defaultValue', key => {
    const uses = literalUses.filter(use => use.key === key)
    const defaults = uses.length > 0 ? uses : [{ file: RUNTIME_FILE, key, defaultValue: null }]
    for (const use of defaults) {
      expect(checkUse(use, { app: app[key], lite: lite[key] })).toEqual([])
    }
  })

  it('reports the {{link}} typo, a {{ defaultValue and a key without text', () => {
    const typo = { file: 'x.vue', key: 'k', defaultValue: null }
    expect(checkUse(typo, { app: 'Set it first on the {{link}} page.' })).toEqual(['k: app fixture has {{'])
    expect(checkUse(typo, { lite: 'Set it first on the {{link}} page.' })).toEqual(['k: lite fixture has {{'])
    expect(checkUse({ ...typo, defaultValue: 'In {{settings}}.' }, {})).toEqual(['k: defaultValue has {{'])
    expect(checkUse(typo, {})).toEqual(['k: no text in a fixture and no defaultValue'])
    expect(checkUse({ ...typo, defaultValue: 'In {settings}.' }, {})).toEqual([])
  })

  it('reads one-line elements and counts a run-time key', () => {
    const scan = scanI18next('a.vue', [
      '<i18next :translation="t(\'a.b\')">',
      '<i18next :translation="t(\'c.d\', { defaultValue: \'In {x}.\' })">',
      '<i18next :translation="t(alert.key)">',
      '<i18next',
      '  :translation="t(\'e.f\')"',
      '>',
      '// the `<i18next>` component',
    ].join('\n'))
    expect(scan.literal).toEqual([
      { file: 'a.vue', key: 'a.b', defaultValue: null },
      { file: 'a.vue', key: 'c.d', defaultValue: 'In {x}.' },
    ])
    // An element split over several lines has no literal key on its opening line: it counts as a run-time use and fails the pinned list.
    expect(scan.runtime).toEqual({ 'a.vue': 2 })
  })
})
