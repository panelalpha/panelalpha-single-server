import { beforeEach, describe, expect, it } from 'vitest'
import { DEFAULT_BRAND_COLORS } from '@/shared/theme/brand-theme'
import { brandTextColor, isHexColor, onBrandColor, PRIMARY_TEXT_CONTRAST, primaryVarsCss, textSafePrimary, toVuetifyPrimary, writePrimaryVars } from './primary-shades'

const colors = { base: '#111111', lighten1: '#222222', lighten2: '#333333', lighten4: '#444444', darken1: '#555555' }

beforeEach(() => {
  document.head.innerHTML = ''
})

describe('isHexColor', () => {
  it.each(['#abc', '#ABC', '#112233', '#1A2b3C', '#11223344', '#AABBCCDD'])('accepts %s', value => {
    expect(isHexColor(value)).toBe(true)
  })

  it.each([
    '',
    '#',
    '#ab',
    '#abcd',
    '#abcde',
    '#abcdefa',
    '#abcdefabc',
    'abcdef',
    'red',
    '#gggggg',
    ' #111111',
    '#111111 ',
    '#111111;',
    'red; } body { display: none',
    '#111111}body{}',
    'rgb(1, 2, 3)',
  ])('rejects %j', value => {
    expect(isHexColor(value)).toBe(false)
  })

  it.each([undefined, null, 0, 123_456, {}, ['#111111']])('rejects a non-string %j', value => {
    expect(isHexColor(value)).toBe(false)
  })
})

describe('toVuetifyPrimary', () => {
  it('maps only the base to the V4 primary key', () => {
    expect(toVuetifyPrimary(colors)).toEqual({ primary: '#111111' })
  })

  it('falls back to the default brand base when the base is not a hex color', () => {
    expect(toVuetifyPrimary({ base: 'red; } body { display: none' })).toEqual({ primary: '#07C07E' })
    expect(toVuetifyPrimary({ base: '' })).toEqual({ primary: '#07C07E' })
    expect(toVuetifyPrimary({ base: undefined as unknown as string })).toEqual({ primary: '#07C07E' })
  })
})

describe('onBrandColor', () => {
  it.each(['#07C07E', '#44AA92', '#448ED6', '#9D5EAD', '#EF9840', '#00BCD4', '#FF9800', '#abc'])('gives white on %s', value => {
    expect(onBrandColor(value)).toBe('#FFFFFF')
  })

  it.each(['#FFC107', '#FFCD51', '#CBCBDC', '#FFEB3B', '#FFEB3B80', '#ff0'])('gives the dark text on %s', value => {
    expect(onBrandColor(value)).toBe('#21212B')
  })

  it.each(['', 'red', 'red; } body { display: none', undefined as unknown as string])('gives white on the invalid %j', value => {
    expect(onBrandColor(value)).toBe('#FFFFFF')
  })
})

/** White contrast ratio of a `#rrggbb` color, written out here so the test does not reuse the code under test. */
function whiteContrast (hex: string): number {
  const [r, g, b] = [1, 3, 5].map(start => {
    const c = Number.parseInt(hex.slice(start, start + 2), 16) / 255
    return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
  })
  return 1.05 / (0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05)
}

describe('brandTextColor', () => {
  it.each(['#07C07E', '#44AA92', '#448ED6', '#9D5EAD', '#EF9840', '#111111', '#abc'])('keeps the base %s', value => {
    expect(brandTextColor(value)).toBe(value)
  })

  it.each(['#FFCD51', '#FFC107', '#CBCBDC', '#FFEB3B', '#FFEB3B80', '#ff0'])('darkens %s to a white contrast of at least 2.4', value => {
    const result = brandTextColor(value)
    expect(result).toMatch(/^#[0-9A-F]{6}$/)
    expect(result).not.toBe(value)
    expect(whiteContrast(result)).toBeGreaterThanOrEqual(2.4)
  })

  it('returns an invalid base unchanged', () => {
    expect(brandTextColor('red')).toBe('red')
  })
})

describe('primaryVarsCss', () => {
  const css = primaryVarsCss(colors)
  const light = css.slice(css.indexOf('.v-theme--light'), css.indexOf('.v-theme--dark'))
  const dark = css.slice(css.indexOf('.v-theme--dark'))

  it('declares all five shades in the light theme', () => {
    expect(light).toContain('--v-primary-base: #111111;')
    expect(light).toContain('--v-primary-lighten1: #222222;')
    expect(light).toContain('--v-primary-lighten2: #333333;')
    expect(light).toContain('--v-primary-lighten4: #444444;')
    expect(light).toContain('--v-primary-darken1: #555555;')
  })

  it('declares only base, lighten1 and darken1 in the dark theme', () => {
    expect(dark).toContain('--v-primary-base: #111111;')
    expect(dark).toContain('--v-primary-lighten1: #222222;')
    expect(dark).toContain('--v-primary-darken1: #555555;')
    expect(dark).not.toContain('lighten2')
    expect(dark).not.toContain('lighten4')
    expect(dark).not.toContain('lighten5')
  })

  it('declares the brand text color: darkened in light for a light brand, always the base in dark', () => {
    const pale = primaryVarsCss({ ...colors, base: '#FFCD51' })
    const paleLight = pale.slice(pale.indexOf('.v-theme--light'), pale.indexOf('.v-theme--dark'))
    const paleDark = pale.slice(pale.indexOf('.v-theme--dark'))
    expect(light).toContain('--v-primary-text: #111111;')
    expect(dark).toContain('--v-primary-text: #111111;')
    expect(paleLight).not.toContain('--v-primary-text: #FFCD51;')
    expect(paleLight).toMatch(/--v-primary-text: #[0-9A-F]{6};/)
    expect(paleDark).toContain('--v-primary-text: #FFCD51;')
  })
})

describe('primaryVarsCss with invalid values', () => {
  const injected = 'red; } body { display: none; } .x {'

  it('skips only the declaration whose value is not a hex color', () => {
    const css = primaryVarsCss({ ...colors, lighten2: injected })
    expect(css).not.toContain('injected')
    expect(css).not.toContain('display: none')
    expect(css).not.toContain('--v-primary-lighten2')
    expect(css).toContain('--v-primary-base: #111111;')
    expect(css).toContain('--v-primary-darken1: #555555;')
  })

  it('skips every invalid value across both themes and keeps the selectors', () => {
    const css = primaryVarsCss({ base: '', lighten1: 'nope', lighten2: '#12', lighten4: injected, darken1: undefined as unknown as string })
    expect(css).toBe('.v-theme--light {\n}\n.v-theme--dark {\n}')
  })

  it('keeps the output of valid colors unchanged', () => {
    expect(primaryVarsCss(colors)).toBe([
      '.v-theme--light {',
      '  --v-primary-base: #111111;',
      '  --v-primary-text: #111111;',
      '  --v-primary-lighten1: #222222;',
      '  --v-primary-lighten2: #333333;',
      '  --v-primary-lighten4: #444444;',
      '  --v-primary-darken1: #555555;',
      '}',
      '.v-theme--dark {',
      '  --v-primary-base: #111111;',
      '  --v-primary-text: #111111;',
      '  --v-primary-lighten1: #222222;',
      '  --v-primary-darken1: #555555;',
      '}',
    ].join('\n'))
  })
})

describe('writePrimaryVars', () => {
  it('keeps a single style element and updates it in place', () => {
    writePrimaryVars(document, { ...DEFAULT_BRAND_COLORS })
    writePrimaryVars(document, colors)
    const styles = document.head.querySelectorAll('style[id="brand-primary-vars"]')
    expect(styles).toHaveLength(1)
    expect(styles[0].textContent).toContain('#111111')
  })

  it('appends the element at the end of the head', () => {
    document.head.append(document.createElement('meta'))
    writePrimaryVars(document, colors)
    expect(document.head.lastElementChild?.id).toBe('brand-primary-vars')
  })
})

describe('textSafePrimary', () => {
  function whiteContrast (hex: string): number {
    const [r, g, b] = [1, 3, 5].map(i => {
      const c = Number.parseInt(hex.slice(i, i + 2), 16) / 255
      return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
    })
    return 1.05 / (0.2126 * r + 0.7152 * g + 0.0722 * b + 0.05)
  }

  // The `darken1` of the Style Manager presets (`views/style-manager/color-groups.ts`) and of the default brand.
  it.each(['#0AAA71', '#30927A', '#2B72B8', '#854495', '#E3903C'])('makes the preset %s readable as text on white', darken1 => {
    const safe = textSafePrimary(darken1) as string
    expect(isHexColor(safe)).toBe(true)
    expect(whiteContrast(safe)).toBeGreaterThanOrEqual(PRIMARY_TEXT_CONTRAST)
  })

  it('darkens the default brand to the light theme token', () => {
    expect(textSafePrimary(DEFAULT_BRAND_COLORS.darken1)).toBe('#117E5B')
  })

  it('keeps a darken1 that already reads on white', () => {
    expect(textSafePrimary('#854495')).toBe('#854495')
  })

  it('writes the text-safe shade only into the light theme', () => {
    const css = primaryVarsCss({ ...DEFAULT_BRAND_COLORS })
    const [light, dark] = css.split('.v-theme--dark')
    expect(light).toContain('--v-primary-darken1: #117E5B;')
    expect(dark).toContain('--v-primary-darken1: #0AAA71;')
  })
})
