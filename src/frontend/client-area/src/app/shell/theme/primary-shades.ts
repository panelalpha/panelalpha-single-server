import type { BrandColors } from '@/shared/theme/brand-theme'
import { ON_BRAND_DARK, ON_BRAND_LIGHT } from '@/app/plugins/theme-colors'
import { DEFAULT_BRAND_COLORS } from '@/shared/theme/brand-theme'

/** Id of the `<style>` element with the `--v-primary-*` overrides. */
export const PRIMARY_VARS_STYLE_ID = 'brand-primary-vars'

/** The format that goes to `<style>` and to the theme: `#rgb`, `#rrggbb` or `#rrggbbaa`. Everything else (e.g. `red; } body {`) is dropped. */
const HEX_COLOR = /^#(?:[0-9a-f]{3}|[0-9a-f]{6}|[0-9a-f]{8})$/i

export function isHexColor (value: unknown): value is string {
  return typeof value === 'string' && HEX_COLOR.test(value)
}

/**
 * The brand base for the V4 `primary` key (both themes). Vuetify generates the `primary-lighten-N` / `primary-darken-N` variants
 * from the base and overrides explicit keys with them, so the brand shades are not passed this way (they go to `--v-primary-*`).
 * An invalid base (e.g. a hand-edited `localStorage.theme`) gives the default brand base, not junk in the theme.
 */
export function toVuetifyPrimary (colors: Pick<BrandColors, 'base'>): { primary: string } {
  return { primary: isHexColor(colors.base) ? colors.base : DEFAULT_BRAND_COLORS.base }
}

/**
 * A white label needs at least this contrast ratio on the brand, else the label turns dark.
 * Measured: the orange preset `#EF9840` is 2.27 (stays white), `#FFC107` is 1.63 and `#FFEB3B` is 1.22 (both go dark).
 * Not a WCAG level (AA asks 4.5 for text): it keeps the legacy white label on every preset and turns it dark only on a very light brand.
 */
const MIN_WHITE_CONTRAST = 1.8

/** `#rrggbb` digits of a valid hex (alpha is dropped). */
function sixDigits (hex: string): string {
  const digits = hex.slice(1)
  return digits.length === 3 ? [...digits].map(digit => digit + digit).join('') : digits.slice(0, 6)
}

/** Linear value of one sRGB channel (0 to 255). */
function channel (value: number): number {
  const c = value / 255
  return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
}

/** Relative luminance of a valid hex (`#rgb`, `#rrggbb` or `#rrggbbaa`; alpha is ignored). */
function luminance (hex: string): number {
  const digits = sixDigits(hex)
  const [r, g, b] = [0, 2, 4].map(start => channel(Number.parseInt(digits.slice(start, start + 2), 16)))
  return 0.2126 * r + 0.7152 * g + 0.0722 * b
}

/** Contrast ratio of white on a valid hex. */
function whiteContrast (hex: string): number {
  return 1.05 / (luminance(hex) + 0.05)
}

/**
 * The label color (`on-primary`) for a brand base: white, unless white has a contrast ratio below 1.8 on it, then the dark app text.
 * An invalid base gives white, as the default brand does.
 */
export function onBrandColor (base: string): string {
  if (!isHexColor(base)) {
    return ON_BRAND_LIGHT
  }
  return whiteContrast(base) < MIN_WHITE_CONTRAST ? ON_BRAND_DARK : ON_BRAND_LIGHT
}

/**
 * Brand color used as text (light theme): a brand that is too light for white labels is darkened until white has at least this contrast on it.
 * About the default green (2.37), the text level users see today. Not a WCAG level (AA asks 4.5 for text): it keeps the legacy look.
 */
const MIN_BRAND_TEXT_CONTRAST = 2.4

/** One darkening step: the share of `ON_BRAND_DARK` mixed into the base. */
const BRAND_TEXT_MIX_STEP = 0.05

/** The base mixed toward `ON_BRAND_DARK` by `share` (0 to 1), as `#rrggbb`. */
function mixToDark (base: string, share: number): string {
  const from = sixDigits(base)
  const to = sixDigits(ON_BRAND_DARK)
  return '#' + [0, 2, 4].map(start => {
    const a = Number.parseInt(from.slice(start, start + 2), 16)
    const b = Number.parseInt(to.slice(start, start + 2), 16)
    return Math.round(a + (b - a) * share).toString(16).padStart(2, '0')
  }).join('').toUpperCase()
}

/**
 * The brand color as text on a light surface (outlined label, disabled chip). The base itself, unless white has a contrast
 * ratio below 1.8 on it (same trigger as the label): then it is darkened in fixed steps until white has at least 2.4.
 * Built from the base only, never from the picked `darken1`, which can be stale after a custom base.
 */
export function brandTextColor (base: string): string {
  if (!isHexColor(base) || whiteContrast(base) >= MIN_WHITE_CONTRAST) {
    return base
  }
  for (let share = BRAND_TEXT_MIX_STEP; share < 1; share += BRAND_TEXT_MIX_STEP) {
    const mixed = mixToDark(base, share)
    if (whiteContrast(mixed) >= MIN_BRAND_TEXT_CONTRAST) {
      return mixed
    }
  }
  return ON_BRAND_DARK
}

/**
 * Contrast `--v-primary-darken1` keeps against white in the light theme. The token is the brand as text (the active project tab,
 * a selected sidebar item, links), so it meets WCAG AA's 4.5 with room to spare for the light grey surfaces (`#F2F2F7`) it also
 * sits on (the default `#0AAA71` is 3.00:1).
 */
export const PRIMARY_TEXT_CONTRAST = 5

/** Step of {@link textSafePrimary}: the share of `ON_BRAND_DARK` mixed in per try. */
const TEXT_SAFE_MIX_STEP = 0.02

/**
 * The brand's `darken1` as the light theme uses it, as text: unchanged when white already has {@link PRIMARY_TEXT_CONTRAST} on it,
 * else mixed toward the dark app text until it does. An invalid value is returned as it is (its declaration is skipped).
 */
export function textSafePrimary (darken1: unknown): unknown {
  if (!isHexColor(darken1) || whiteContrast(darken1) >= PRIMARY_TEXT_CONTRAST) {
    return darken1
  }
  for (let share = TEXT_SAFE_MIX_STEP; share < 1; share += TEXT_SAFE_MIX_STEP) {
    const mixed = mixToDark(darken1, share)
    if (whiteContrast(mixed) >= PRIMARY_TEXT_CONTRAST) {
      return mixed
    }
  }
  return ON_BRAND_DARK
}

/** A `--name: value;` declaration, or `null` when the value is not a valid hex (the variable falls back to `themes-variables.scss`). */
function declaration (name: string, value: unknown): string | null {
  return isHexColor(value) ? `  ${name}: ${value};` : null
}

/** A theme block with the valid declarations; an empty block stays, so the theme selector does not vanish from the text. */
function themeBlock (selector: string, declarations: Array<string | null>): string {
  return [selector + ' {', ...declarations.filter((line): line is string => line !== null), '}'].join('\n')
}

/**
 * The `<style>` text with `--v-primary-*` (as in legacy, here in both themes). In dark only `base`, `lighten1`
 * and `darken1` (the legacy dark palette), so `--v-primary-lighten2/4/5` stay from `themes-variables.scss`.
 * A value that is not a hex does not reach the CSS: only that declaration is skipped.
 */
export function primaryVarsCss (colors: BrandColors): string {
  return [
    themeBlock('.v-theme--light', [
      declaration('--v-primary-base', colors.base),
      declaration('--v-primary-text', brandTextColor(colors.base)),
      declaration('--v-primary-lighten1', colors.lighten1),
      declaration('--v-primary-lighten2', colors.lighten2),
      declaration('--v-primary-lighten4', colors.lighten4),
      declaration('--v-primary-darken1', textSafePrimary(colors.darken1)),
    ]),
    themeBlock('.v-theme--dark', [
      declaration('--v-primary-base', colors.base),
      declaration('--v-primary-text', colors.base),
      declaration('--v-primary-lighten1', colors.lighten1),
      declaration('--v-primary-darken1', colors.darken1),
    ]),
  ].join('\n')
}

/** One `<style id="brand-primary-vars">` element at the end of `<head>` (a later order wins over SCSS at the same specificity). */
export function writePrimaryVars (doc: Document, colors: BrandColors): void {
  let style = doc.querySelector(`#${PRIMARY_VARS_STYLE_ID}`)
  if (!style) {
    style = doc.createElement('style')
    style.id = PRIMARY_VARS_STYLE_ID
    doc.head.append(style)
  }
  style.textContent = primaryVarsCss(colors)
}
