// @vitest-environment node
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

const source = readFileSync(resolve(__dirname, 'ChoiceCardGrid.vue'), 'utf8')

describe('ChoiceCardGrid: the column keeps its cards', () => {
  // The cards have `overflow: hidden`, so a column in a height-limited parent (the 360px Choose Backup list) squeezed them.
  it('does not let the cards of a column shrink', () => {
    const column = source.match(/\.selection-box--column \{([\s\S]*?)\n {2}\}\n/)
    expect(column).not.toBeNull()
    const card = column![1].match(/:deep\(\.checkbox-big\) \{([^}]*)\}/)
    expect(card).not.toBeNull()
    expect(card![1]).toMatch(/flex-shrink: 0;/)
  })
})
