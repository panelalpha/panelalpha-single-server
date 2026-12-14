// @vitest-environment node
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import { lightColors } from '@/app/plugins/theme-colors'
import { textSafePrimary } from '@/app/shell/theme/primary-shades'
import { DEFAULT_BRAND_COLORS } from '@/shared/theme/brand-theme'

// Grey and brand text of the light theme meets WCAG AA (4.5:1) on white.
const AA = 4.5
const WHITE = '#FFFFFF'
// `surface-light`: the grey cards and table headers the same text also sits on.
const LIGHT_SURFACE = '#F2F2F7'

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

const themesSource = readFileSync(resolve(__dirname, 'themes-variables.scss'), 'utf8')
// The block shared by both themes, then the light block (whose declarations win).
const lightStart = themesSource.indexOf('.v-theme--light {')
const lightBlock = themesSource.slice(0, themesSource.indexOf('}', 0)) + themesSource.slice(lightStart, themesSource.indexOf('.v-theme--dark {', lightStart))

function lightVar (name: string): string {
  const match = [...lightBlock.matchAll(new RegExp(String.raw`--v-${name}:\s*(#[0-9A-Fa-f]{6});`, 'g'))].at(-1)
  if (!match) {
    throw new Error(`--v-${name} is not a hex in the light theme`)
  }
  return match[1]
}

// Tokens used as text: the active tab (`primary-darken1`), `<p>` and the inactive metric labels (`gray-lighten1`),
// `text-gray-darken-1` labels, the wizard texts.
const TEXT_VARS = [
  'primary-darken1',
  'gray-darken1',
  'gray-lighten1',
  'custom-label-gray-text',
  'wizard-step-text',
  'wizard-desc',
  'wizard-label',
  'wizard-ghost-text',
  'wizard-field-placeholder',
  'wizard-step-done-text',
  'wizard-label-muted',
]
const TEXT_COLORS = ['primary-darken-1', 'gray-darken-1', 'gray-lighten-1', 'text-lighten-1'] as const

describe('light theme text tokens', () => {
  it.each(TEXT_VARS)('--v-%s meets AA on white and on the light surface', name => {
    expect(contrast(lightVar(name), WHITE)).toBeGreaterThanOrEqual(AA)
    expect(contrast(lightVar(name), LIGHT_SURFACE)).toBeGreaterThanOrEqual(AA)
  })

  it.each(TEXT_COLORS)('Vuetify %s meets AA on white and on the light surface', key => {
    expect(contrast(lightColors[key], WHITE)).toBeGreaterThanOrEqual(AA)
    expect(contrast(lightColors[key], LIGHT_SURFACE)).toBeGreaterThanOrEqual(AA)
  })

  it('keeps the SCSS variables and the Vuetify colours the same', () => {
    expect(lightVar('primary-darken1')).toBe(lightColors['primary-darken-1'])
    expect(lightVar('gray-darken1')).toBe(lightColors['gray-darken-1'])
    expect(lightVar('gray-lighten1')).toBe(lightColors['gray-lighten-1'])
  })

  it('the default brand darken1 resolves to the theme value', () => {
    expect(textSafePrimary(DEFAULT_BRAND_COLORS.darken1)).toBe(lightColors['primary-darken-1'])
  })
})

describe('textSafePrimary', () => {
  it('keeps a brand that is already dark enough', () => {
    expect(textSafePrimary('#21212B')).toBe('#21212B')
  })

  it('passes an invalid value through', () => {
    expect(textSafePrimary('nope')).toBe('nope')
    expect(textSafePrimary(undefined)).toBeUndefined()
  })
})
