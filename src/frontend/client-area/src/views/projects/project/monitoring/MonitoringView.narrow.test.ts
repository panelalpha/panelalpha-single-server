import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

// At 320px the period select must not keep its 209px minimum and scroll the page sideways (scrollWidth 331).
describe('MonitoringView at 320px', () => {
  it('drops the minimum width of the period select below 360px', () => {
    const source = readFileSync(join(import.meta.dirname, 'MonitoringView.vue'), 'utf8')
    const block = /@media \(max-width: 359\.98px\) \{([\s\S]*?)\n\}/.exec(source)
    expect(block).not.toBeNull()
    expect(block![1]).toMatch(/\.page-title \.ml-auto > \.v-input \{\s*min-width: 0;/)
  })
})
