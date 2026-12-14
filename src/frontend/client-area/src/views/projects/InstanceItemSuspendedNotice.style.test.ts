// @vitest-environment node
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

// jsdom applies no stylesheet, so this guard reads the card's style block.
const style = /<style[\s\S]*?<\/style>/.exec(readFileSync(resolve(__dirname, 'InstanceItem.vue'), 'utf8'))?.[0] ?? ''

/** The declarations of the suspended overlay, up to its first nested block or its end. */
function suspendedOverlay (): string {
  return /&--suspended \{([^{}]*)\}/.exec(style)?.[1] ?? ''
}

describe('project card of a suspended service', () => {
  // The overlay of every card is `opacity: 0` until a hover; the suspended notice sat in it, so the card passed for a live site.
  it('shows the suspended notice without a hover', () => {
    expect(suspendedOverlay()).toMatch(/(^|\s)opacity: 1;/)
  })
})
