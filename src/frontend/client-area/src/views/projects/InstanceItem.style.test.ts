// @vitest-environment node
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

// jsdom applies no stylesheet and has no `hover` media feature, so this guard reads the style blocks of the card.
const style = (file: string): string => /<style[\s\S]*?<\/style>/.exec(readFileSync(resolve(__dirname, file), 'utf8'))?.[0] ?? ''

/** The body of the first `@media (hover: none)` block of a style block. */
function noHoverBlock (text: string): string {
  return /@media \(hover: none\) \{([\s\S]*?)\n {2}\}/.exec(text)?.[1] ?? ''
}

describe('project card on a touch screen', () => {
  // At 390px on a phone, Manage Site and WP Admin sat in an `opacity: 0` overlay that only a hover shows.
  it('shows the overlay with the card actions where there is no hover', () => {
    expect(noHoverBlock(style('InstanceItem.vue'))).toMatch(/\.instance-actions \{\s*opacity: 1;/)
  })

  it('puts the actions where a hover would', () => {
    expect(noHoverBlock(style('InstanceItemActions.vue'))).toMatch(/\.instance-actions__content \{\s*transform: translateY\(0px\);/)
  })
})
