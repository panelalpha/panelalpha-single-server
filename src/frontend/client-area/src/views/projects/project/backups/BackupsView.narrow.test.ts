import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

// At 320px the usage counters must not run 30px off the page next to the title (scrollWidth 350).
describe('BackupsView at 320px', () => {
  it('puts the usage counters in their own row under the title below 360px', () => {
    const source = readFileSync(join(import.meta.dirname, 'BackupsView.vue'), 'utf8')
    const block = /@media \(max-width: 359\.98px\) \{([\s\S]*?)\n\}/.exec(source)
    expect(block).not.toBeNull()
    expect(block![1]).toMatch(/\.page-title__title-box\) \{\s*flex-wrap: wrap;/)
    expect(block![1]).toMatch(/\.backups-usage-chips \{\s*flex-basis: 100%;\s*margin-left: 0 !important;/)
  })
})
