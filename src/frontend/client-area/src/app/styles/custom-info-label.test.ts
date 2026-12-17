// @vitest-environment node
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

// The Backups "Used: X of Y" chip (`BackupsUsageItem.vue`) is `.custom-info-label` + `text-info`.
const AA = 4.5

function luminance (hex: string): number {
  const [r, g, b] = [1, 3, 5].map(i => {
    const c = Number.parseInt(hex.slice(i, i + 2), 16) / 255
    return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
  })
  return 0.2126 * r + 0.7152 * g + 0.0722 * b
}

function contrast (a: string, b: string): number {
  const [hi, lo] = [luminance(a), luminance(b)].toSorted((x, y) => y - x)
  return (hi + 0.05) / (lo + 0.05)
}

const themes = readFileSync(resolve(__dirname, 'themes-variables.scss'), 'utf8')
const labels = readFileSync(resolve(__dirname, 'legacy/_labels.scss'), 'utf8')

// Token blocks: light = `.v-theme--light {`, dark = the second `.v-theme--dark {` (the token block).
const lightStart = themes.indexOf('.v-theme--light {')
const lightBlock = themes.slice(lightStart, themes.indexOf('.v-theme--dark {', lightStart))
const firstDark = themes.indexOf('.v-theme--dark {')
const darkStart = themes.indexOf('.v-theme--dark {', firstDark + 1)
const darkBlock = themes.slice(darkStart, themes.indexOf('\n}', darkStart))

function token (block: string, name: string): string {
  const match = block.match(new RegExp(String.raw`--v-${name}:\s*(#[0-9A-Fa-f]{6});`))
  if (!match) {
    throw new Error(`--v-${name} is not a hex in the block`)
  }
  return match[1].toUpperCase()
}

describe('.custom-info-label chip', () => {
  it('dark: a dark blue background with AA contrast for the dark info text', () => {
    expect(token(darkBlock, 'custom-info-label-bg')).toBe('#1A2E40')
    expect(contrast(token(darkBlock, 'custom-info-label-bg'), token(darkBlock, 'info-base'))).toBeGreaterThanOrEqual(AA)
  })

  it('light: keeps #EBF2FD with AA contrast for the light info text', () => {
    expect(token(lightBlock, 'custom-info-label-bg')).toBe('#EBF2FD')
    expect(contrast(token(lightBlock, 'custom-info-label-bg'), token(lightBlock, 'info-base'))).toBeGreaterThanOrEqual(AA)
  })

  it('the rule reads the token and has no fixed background', () => {
    const rule = labels.slice(labels.indexOf('.custom-info-label {'))
    const body = rule.slice(0, rule.indexOf('\n}'))
    expect(body).toContain('background: var(--v-custom-info-label-bg);')
    expect(body).not.toMatch(/background:\s*#/i)
  })
})
