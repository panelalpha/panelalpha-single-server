// @vitest-environment node
import { readdirSync, readFileSync } from 'node:fs'
import { dirname, join, relative, resolve, sep } from 'node:path'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'

// The Client Area is one interface in every edition: what it shows comes from the capabilities `/home` sends
// (`@/shared/session/capabilities`) and the user's data, never from the edition's name. This test fails on code that reads the
// edition to decide something: an `app.edition` read, an edition name, an edition helper or a route meta of the old edition gates.
// `app.edition` stays for display only, through `@/shared/session/edition`, the one module allowed to read it.
const rootDir = resolve(dirname(fileURLToPath(import.meta.url)), '../..')
const srcDir = join(rootDir, 'src')

/** The modules allowed to name the edition: the display helper and the `/home` type. */
const ALLOWED = new Set(['src/shared/session/edition.ts', 'src/shared/session/session.api.ts'])

/** Tests build `/home` payloads of each edition (`capabilities.fixtures.ts`), so they may name editions. */
function isTestFile (path: string): boolean {
  return /\.(?:test|spec)\.ts$/.test(path) || /\.fixtures?\.ts$/.test(path) || path.includes('/__snapshots__/') || path.includes('/test-utils/')
}

function sourceFiles (dir: string): string[] {
  return readdirSync(dir, { withFileTypes: true }).flatMap(entry => {
    const path = join(dir, entry.name)
    if (entry.isDirectory()) {
      return sourceFiles(path)
    }
    return /\.(?:ts|vue)$/.test(entry.name) && !entry.name.endsWith('.d.ts') ? [path] : []
  })
}

const RULES: Array<[string, RegExp]> = [
  ['reads app.edition', /\bapp\??\.edition\b|\bedition\s*\}\s*=\s*[\w.?]*app\b/],
  ['names an edition', /['"`](?:single-server-(?:community|pro|business)|multi-server-business)['"`]/],
  ['uses an edition helper', /\b(?:isMultiServerEdition|isSingleServerEdition|isCommunityEdition|isPaidEdition|isFreeEdition|editionTier|panelEdition)\b/],
  ['gates a route by edition', /\b(?:freePanel|paidArea|paidOnly|communityOnly|multiServerOnly)\s*:/],
]

/** The code without its comments, which may explain what `app.edition` is for. */
function withoutComments (code: string): string {
  return code.replace(/\/\*[\s\S]*?\*\//g, '').replace(/<!--[\s\S]*?-->/g, '').replace(/(^|[^:'"`])\/\/.*$/gm, '$1')
}

function editionBranching (path: string, source: string): string[] {
  const code = withoutComments(source)
  return RULES.filter(([, pattern]) => pattern.test(code)).map(([rule]) => `${path}: ${rule}`)
}

describe('no edition branching', () => {
  it('finds no code outside the display helper that decides by the edition', () => {
    const found = sourceFiles(srcDir)
      .map(path => relative(rootDir, path).split(sep).join('/'))
      .filter(path => !ALLOWED.has(path) && !isTestFile(path))
      .flatMap(path => editionBranching(path, readFileSync(join(rootDir, path), 'utf8')))
    expect(found).toEqual([])
  })

  it.each([
    ['an app.edition read', 'if (home?.app?.edition === x) {}'],
    ['a destructured edition', 'const { edition } = home.app'],
    ['an edition name', `const paid = edition !== 'single-server-community'`],
    ['an edition helper', 'if (isMultiServerEdition(home)) {}'],
    ['the display helper used to decide', 'if (panelEdition(home)) {}'],
    ['a route gate by edition', 'meta: { freePanel: true }'],
    ['a paid-area route gate', 'meta: { paidArea: true }'],
  ])('rejects %s', (_name, code) => {
    expect(editionBranching('src/views/probe.ts', code)).not.toEqual([])
  })

  it('accepts reading capabilities', () => {
    expect(editionBranching('src/views/probe.ts', `if (capability(home, 'server_metrics')) {}`)).toEqual([])
  })
})
