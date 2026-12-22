// @vitest-environment node
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

// jsdom has no layout, so this guard reads the cell's style block.
const style = /<style[\s\S]*?<\/style>/.exec(readFileSync(resolve(__dirname, 'SharePersonCell.vue'), 'utf8'))?.[0] ?? ''

/** The declarations of one `&__part` block, up to its first nested block or its end. */
function block (part: string): string {
  return new RegExp(String.raw`&__${part} \{([^{}]*)\}`).exec(style)?.[1] ?? ''
}

describe('share person cell with a very long name', () => {
  // A 255-character name in one nowrap line made the person column 2000px wide and pushed Role and Remove out of the dialog.
  it('keeps the name and the address from sizing the column', () => {
    expect(block('details')).toMatch(/(^|\s)contain: inline-size;/)
  })

  it('cuts the name with an ellipsis', () => {
    const name = block('name-text')
    expect(name).toMatch(/(^|\s)min-width: 0;/)
    expect(name).toMatch(/(^|\s)overflow: hidden;/)
    expect(name).toMatch(/(^|\s)text-overflow: ellipsis;/)
  })

  // With nowrap the pending badge kept its width and squeezed the name to nothing at 375px.
  it('lets the pending badge wrap under a name that fills the row', () => {
    expect(block('name')).toMatch(/(^|\s)flex-wrap: wrap;/)
  })
})
