// @vitest-environment node
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

// jsdom applies no stylesheet, so this guard reads the style block of the row.
const style = /<style[\s\S]*?<\/style>/.exec(readFileSync(resolve(__dirname, 'SourceInfoRow.vue'), 'utf8'))?.[0] ?? ''

describe('SourceInfoRow loading skeleton', () => {
  // The bar sat 16 px right and down, cut by a 24 px box, and the loading row was taller than the loaded one (base#421 note 618082).
  it('is a 110 px wide line as high as the loaded value line, not 24 px', () => {
    const rule = /\.source-info-row__skeleton \{([^}]*)\}/.exec(style)?.[1] ?? ''

    expect(rule).toMatch(/width:\s*110px;/)
    expect(rule).toMatch(/height:\s*map\.get\(v\.\$paragraphs,\s*xs,\s*line-height\);/)
    expect(rule).not.toMatch(/24px/)
  })

  it('takes the margin off the text bone and makes it 12 px high', () => {
    const rule = /\.source-info-row__skeleton :deep\(\.v-skeleton-loader__text\) \{([^}]*)\}/.exec(style)?.[1] ?? ''

    expect(rule).toMatch(/margin:\s*0;/)
    expect(rule).toMatch(/height:\s*12px;/)
  })
})
