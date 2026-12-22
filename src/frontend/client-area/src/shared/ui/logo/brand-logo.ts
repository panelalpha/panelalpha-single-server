import defaultLogoLightUrl from '@/shared/ui/assets/brand/panelalpha-logo-black.svg'
import defaultLogoDarkUrl from '@/shared/ui/assets/brand/panelalpha-logo-white.svg'

export interface BrandLogoValues {
  logo?: string | false | null
  darkLogo?: string | false | null
}

const defaultBrandLogos = {
  light: defaultLogoLightUrl,
  dark: defaultLogoDarkUrl,
} as const

function customLogoValue (values: BrandLogoValues | undefined, dark: boolean): string | null {
  const raw = dark ? values?.darkLogo : values?.logo
  if (typeof raw !== 'string') {
    return null
  }

  const trimmed = raw.trim()
  return trimmed.length > 0 ? trimmed : null
}

/** The address of a branding image. Raw SVG markup, which the branding API accepts, becomes a data URL. */
export function brandImageUrl (image: string): string {
  const trimmed = image.trim()
  return trimmed.startsWith('<') ? `data:image/svg+xml;charset=utf-8,${encodeURIComponent(trimmed)}` : trimmed
}

/**
 * Resolve brand logo `img` src: custom theme logo/darkLogo, else default PanelAlpha SVG.
 * Raw SVG markup becomes a data URL (prefer img over v-html).
 */
export function resolveBrandLogoSrc (
  values: BrandLogoValues | undefined,
  dark: boolean,
  defaults: { light: string, dark: string } = defaultBrandLogos,
): string {
  const custom = customLogoValue(values, dark)
  if (!custom) {
    return dark ? defaults.dark : defaults.light
  }

  return brandImageUrl(custom)
}
