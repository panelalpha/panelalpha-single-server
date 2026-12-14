// @vitest-environment node
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

// Retest 7: the green "Full Report" link was 2.37:1 on white. Brand-coloured text and links take `--v-primary-darken1`, the
// text-safe shade (#117E5B in the light theme, a custom brand made safe by `textSafePrimary`); the brand base and
// `--v-theme-primary` stay for icons, dots, borders and hover states.
const SRC = resolve(__dirname, '../..')

function block (file: string, selector: string): string {
  const source = readFileSync(resolve(SRC, file), 'utf8')
  const start = source.indexOf(selector)
  if (start === -1) {
    throw new Error(`${selector} is not in ${file}`)
  }
  // The rule's own declarations, up to its first nested rule or its end.
  const body = source.slice(source.indexOf('{', start) + 1)
  return body.slice(0, body.search(/[{}]/))
}

const TEXT_RULES: Array<[string, string]> = [
  ['views/projects/project/general/cards/LoadingSpeedInfoCard.vue', '.full-report-link {'],
  ['shared/ui/auth-frame/auth-screen.scss', ':deep(a:not([class*=\'text-\'])) {'],
  ['shared/ui/auth-frame/auth-screen.scss', '.v-card :deep(.v-card-text a:not([class*=\'text-\'], .v-btn)) {'],
  ['entities/project/ui/deploy/DeployLogsLiveBadge.vue', '.deploy-logs-live-badge {'],
  ['entities/project/ui/deploy/DeployStepsList.vue', '&__step--progress &__meta {'],
  ['entities/mcp/ui/AiToolTiles.vue', '.ai-tiles__tag {'],
]

describe('brand-coloured links and text', () => {
  it.each(TEXT_RULES)('%s %s uses the text-safe shade', (file, selector) => {
    const declarations = block(file, selector)
    expect(declarations).toMatch(/(^|[;\s])color:\s*var\(--v-primary-darken1\);/)
    expect(declarations).not.toMatch(/(^|[;\s])color:\s*(rgb\(var\(--v-theme-primary\)\)|map\.get\(v\.\$primary, (base|lighten1)\))/)
  })
})
