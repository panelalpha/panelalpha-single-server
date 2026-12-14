// @vitest-environment node
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

// jsdom applies no stylesheet, so this guard reads the style block of the card.
const style = /<style[\s\S]*?<\/style>/.exec(readFileSync(resolve(__dirname, 'SiteDetailsInfoCard.vue'), 'utf8'))?.[0] ?? ''

describe('SiteDetailsInfoCard Open Project in dark mode', () => {
  // The overlay label was the light theme's dark grey on the black dark-mode button (1.17:1).
  it('writes the label in the theme on-colour, with the doubled class that outweighs the global overlay label colour', () => {
    const rule = /\.v-theme--dark \.visit-button\.visit-button \.v-btn__content span \{([^}]*)\}/.exec(style)?.[1] ?? ''

    expect(rule).toMatch(/color:\s*rgb\(var\(--v-theme-on-surface\)\)\s*!important;/)
  })
})
