import type { ButtonColors, ThemeName } from './support/brand-gallery'
import { mkdirSync } from 'node:fs'
import { join } from 'node:path'
import { expect, test } from '@playwright/test'
import { BRANDS, drawGallery, readGallery, setBrandAndTheme } from './support/brand-gallery'
import { installFakeTasksBackend } from './support/fake-tasks-api'

// Guards the label and icon colors of brand buttons: filled labels are white or dark by the brand, outlined labels and the disabled chip
// stay readable, and the hover, focus and loading states keep the label color. Table-driven over 3 brands and 2 themes.
// It installs the Tasks fake itself (not `support/fixtures.ts`, which picks the fake by spec file name) and fails on any unhandled /api call.
// The 1.8 and 2.4 limits are the ones of `primary-shades.ts` (legacy look, not WCAG levels); e2e cannot import `@/` paths.
// Run: `E2E_PORT=4181 npx playwright test e2e/brand-contrast.spec.ts`.
// Screenshots are evidence only: set `BRAND_SHOTS_DIR` to save `after-<brand>-<theme>-<desktop|mobile>.png`. No baseline image is compared.

const WHITE = 'rgb(255, 255, 255)'
const DARK = 'rgb(33, 33, 43)'
const SHOTS_DIR = process.env.BRAND_SHOTS_DIR

const viewports = [
  { name: 'desktop', width: 1440, height: 900 },
  { name: 'mobile', width: 375, height: 812 },
]

/** Parses `rgb(r, g, b)` or `rgba(r, g, b, a)` into channels. */
function parseRgb (value: string): number[] {
  const match = value.match(/\d+(?:\.\d+)?/g)
  if (!match || match.length < 3) {
    throw new Error(`Not a color: ${value}`)
  }
  return match.slice(0, 3).map(Number)
}

/** WCAG relative luminance of an `rgb(...)` string. */
function luminance (value: string): number {
  const [r, g, b] = parseRgb(value).map(part => {
    const c = part / 255
    return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4
  })
  return 0.2126 * r + 0.7152 * g + 0.0722 * b
}

/** Contrast ratio of white on the given `rgb(...)` color. */
function whiteContrast (value: string): number {
  return 1.05 / (luminance(value) + 0.05)
}

/** Contrast ratio of two `rgb(...)` colors. */
function contrast (a: string, b: string): number {
  const [la, lb] = [luminance(a), luminance(b)]
  return (Math.max(la, lb) + 0.05) / (Math.min(la, lb) + 0.05)
}

/** `#rrggbb` as `rgb(r, g, b)`. */
function hexToRgb (hex: string): string {
  const n = Number.parseInt(hex.slice(1), 16)
  return `rgb(${n >> 16}, ${(n >> 8) & 255}, ${n & 255})`
}

function byKind (colors: ButtonColors[], kind: string): ButtonColors {
  const found = colors.find(item => item.kind === kind)
  if (!found) {
    throw new Error(`No gallery button: ${kind}`)
  }
  return found
}

for (const viewport of viewports) {
  for (const brand of BRANDS) {
    for (const theme of ['light', 'dark'] as ThemeName[]) {
      test(`brand ${brand.name}, ${theme} theme, ${viewport.name}`, async ({ page }) => {
        await page.setViewportSize({ width: viewport.width, height: viewport.height })
        const backend = await installFakeTasksBackend(page)
        await setBrandAndTheme(page, brand, theme)
        await page.goto('/tasks')
        await expect(page.getByTestId('tasks-row').first()).toBeVisible()
        await drawGallery(page)
        const colors = await readGallery(page)

        if (SHOTS_DIR) {
          mkdirSync(SHOTS_DIR, { recursive: true })
          await page.screenshot({ path: join(SHOTS_DIR, `after-${brand.name}-${theme}-${viewport.name}.png`) })
        }

        const baseRgb = hexToRgb(brand.base)
        const darkLabel = whiteContrast(baseRgb) < 1.8
        const onBrand = darkLabel ? DARK : WHITE
        // Text in the brand color: the base, except in the light theme when the base is too light for white (then it is darkened).
        const darkenedText = theme === 'light' && darkLabel
        const expectBrandText = (value: string | null) => {
          if (darkenedText) {
            expect(whiteContrast(value ?? '')).toBeGreaterThanOrEqual(2.4)
          } else {
            expect(value).toBe(baseRgb)
          }
        }

        const filled = byKind(colors, 'filled')
        const flat = byKind(colors, 'filled-flat')
        const iconFilled = byKind(colors, 'icon-filled')
        for (const item of [filled, flat, iconFilled]) {
          // The theme variable has no spaces (`rgb(33,33,43)`); the computed color has.
          expect(item.onPrimary.replaceAll(',', ', ')).toBe(onBrand)
          expect(item.label).toBe(onBrand)
        }
        expect(filled.icon).toBe(filled.label)
        expect(iconFilled.icon).toBe(iconFilled.label)

        // Outlined: the label, the icon and the button itself (its loader, prepend/append and overlay take the button color).
        const outlined = byKind(colors, 'outlined')
        expectBrandText(outlined.label)
        expectBrandText(outlined.icon)
        expectBrandText(outlined.color)
        const outlinedLoading = byKind(colors, 'outlined-loading')
        expectBrandText(outlinedLoading.loader)

        const disabled = byKind(colors, 'disabled')
        expectBrandText(disabled.label)
        expectBrandText(disabled.icon)

        // Loading: the spinner follows the label color.
        const loading = byKind(colors, 'loading')
        expect(loading.loader).toBe(loading.label)
        expect(loading.label).toBe(onBrand)

        // Hover keeps the label color on the `lighten1` fill, and the label keeps the same contrast limit on it.
        const button = page.locator('#brand-gallery [data-brand-kind="filled"]')
        await button.hover()
        const hoverFill = hexToRgb(brand.lighten1)
        await expect.poll(async () => byKind(await readGallery(page), 'filled').background).toBe(hoverFill)
        const hovered = byKind(await readGallery(page), 'filled')
        expect(hovered.label).toBe(onBrand)
        expect(contrast(hovered.label, hoverFill)).toBeGreaterThanOrEqual(1.8)
        await page.mouse.move(0, 0)
        await button.focus()
        await expect(button).toBeFocused()
        expect(byKind(await readGallery(page), 'filled').label).toBe(onBrand)

        expect(backend.unhandled, 'unhandled /api requests').toEqual([])
      })
    }
  }
}
