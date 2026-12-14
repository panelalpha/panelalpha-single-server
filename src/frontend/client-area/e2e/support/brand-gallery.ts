import type { Page, Route } from '@playwright/test'
import { readFileSync } from 'node:fs'
import { shellHome } from '../../parity/states/shell'

// Brand check helpers (`e2e/brand-contrast.spec.ts`): open a screen of the Tasks fake with a brand and a theme, then draw a gallery of
// the button kinds on top of it. The gallery uses the markup Vuetify renders (`v-btn` classes), so the app styles apply as on a real screen.
// The brand is set through `localStorage.theme` (`{ colors: { base, lighten1 } }`); the dark theme only comes from `/home` (`style.darkMode`).

export interface Brand {
  name: string
  base: string
  /** The hover fill of a filled button (`--v-primary-lighten1`); the Style Manager has one picker per shade, so it is set with the base. */
  lighten1: string
}

/** The default green, the orange preset (its own `lighten1`) and a light yellow with a lighter yellow hover (the cases of the plan). */
export const BRANDS: Brand[] = [
  { name: 'green', base: '#07C07E', lighten1: '#1FD895' },
  { name: 'orange', base: '#EF9840', lighten1: '#F9AB5D' },
  { name: 'yellow', base: '#FFCD51', lighten1: '#FFDA7A' },
]

export type ThemeName = 'light' | 'dark'

const FIXTURES = new URL('../../parity/fixtures/lite/', import.meta.url)

/**
 * Sets the brand and the theme before the first load. Call it after `installFakeTasksBackend`: a later route wins, so this `/home`
 * answer replaces the one of the fake.
 */
export async function setBrandAndTheme (page: Page, brand: Brand, theme: ThemeName): Promise<void> {
  const home = JSON.parse(readFileSync(new URL('home.json', FIXTURES), 'utf8'))
  home.app.theme.style = { ...home.app.theme.style, darkMode: theme === 'dark' }
  await page.addInitScript((colors: { base: string, lighten1: string }) => {
    try {
      window.localStorage.setItem('theme', JSON.stringify({ colors }))
    } catch {
      // No storage: the brand stays from `/home`.
    }
  }, { base: brand.base, lighten1: brand.lighten1 })
  await page.route('**/api/home', (route: Route) => route.fulfill({
    status: 200,
    contentType: 'application/json',
    body: JSON.stringify(shellHome({ app: home.app, user: { is_ss_default: true, has_hosting_access: true } })),
  }))
  await page.route('**/www.gravatar.com/**', route => route.abort())
}

/** One pencil icon as the app draws it (an `svg` that takes `currentColor`). */
const ICON = '<i class="v-icon notranslate" style="font-size:20px;height:20px;width:20px"><svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path fill="currentColor" d="M20.71 7.04c.39-.39.39-1.04 0-1.41l-2.34-2.34a1 1 0 0 0-1.41 0l-1.83 1.83 3.75 3.75M3 17.25V21h3.75L17.81 9.93l-3.75-3.75z"/></svg></i>'

/** The loader as VBtn renders it: a `v-btn__loader` span with an indeterminate progress circle (it takes `currentColor`). */
const LOADER = '<span class="v-btn__loader"><span class="v-progress-circular v-progress-circular--indeterminate" role="progressbar"><svg viewBox="0 0 24 24"><circle class="v-progress-circular__overlay" cx="50%" cy="50%" r="20" fill="transparent" stroke-width="4"/></svg></span></span>'

const kinds: Array<{ id: string, classes: string, text: string, icon: boolean, loader?: boolean }> = [
  { id: 'filled', classes: 'v-btn--elevated bg-primary v-btn--variant-elevated', text: 'Filled', icon: true },
  { id: 'filled-flat', classes: 'v-btn--flat bg-primary v-btn--variant-flat', text: 'Flat', icon: false },
  // `text-primary` as on a real outlined primary button (`AppButton kind="outlined"`): the loader outside the label takes the button color.
  { id: 'outlined', classes: 'v-btn--variant-outlined text-primary', text: 'Outlined', icon: true },
  { id: 'outlined-loading', classes: 'v-btn--variant-outlined text-primary v-btn--loading', text: 'Outlined', icon: false, loader: true },
  { id: 'disabled', classes: 'v-btn--elevated bg-primary v-btn--disabled v-btn--variant-elevated', text: 'Disabled', icon: true },
  { id: 'icon-filled', classes: 'v-btn--icon bg-primary v-btn--variant-elevated', text: '', icon: true },
  { id: 'loading', classes: 'v-btn--elevated bg-primary v-btn--loading v-btn--variant-elevated', text: 'Loading', icon: false, loader: true },
]

/** Draws the gallery over the page and returns nothing; each button has `data-brand-kind="<id>"`. */
export async function drawGallery (page: Page): Promise<void> {
  await page.evaluate(({ kinds: list, icon, loader }) => {
    const host = document.querySelector('.v-application') ?? document.body
    const wrap = document.createElement('div')
    wrap.id = 'brand-gallery'
    wrap.style.cssText = 'position:fixed;inset:0;z-index:99999;padding:24px;display:flex;flex-wrap:wrap;gap:16px;align-content:flex-start;background:rgb(var(--v-theme-background));'
    const theme = host.className.match(/v-theme--(light|dark)/)?.[1] ?? 'light'
    for (const kind of list) {
      const button = document.createElement('button')
      button.type = 'button'
      button.dataset.brandKind = kind.id
      button.className = `v-btn v-theme--${theme} v-btn--density-default elevation-0 v-btn--size-large ${kind.classes}`
      button.innerHTML = `<span class="v-btn__overlay"></span><span class="v-btn__underlay"></span><span class="v-btn__content">${kind.text}${kind.icon ? icon : ''}</span>${kind.loader ? loader : ''}`
      wrap.append(button)
    }
    host.append(wrap)
  }, { kinds, icon: ICON, loader: LOADER })
}

export interface ButtonColors {
  kind: string
  /** Computed `color` of the button. */
  color: string
  /** Computed `color` of the `.v-btn__content` (the label). */
  label: string
  /** Computed `color` of the icon (the `svg` takes `currentColor`). */
  icon: string | null
  /** Computed `color` of the `.v-btn__loader` (null when the button has none). */
  loader: string | null
  /** Computed `background-color` of the button. */
  background: string
  /** `rgb(<--v-theme-on-primary>)` as the theme defines it, for comparison with `label`. */
  onPrimary: string
}

/** Computed colors of every gallery button. */
export async function readGallery (page: Page): Promise<ButtonColors[]> {
  return page.evaluate(() => {
    const host = document.querySelector('.v-application') ?? document.body
    const raw = getComputedStyle(host).getPropertyValue('--v-theme-on-primary').trim()
    const onPrimary = raw === '' ? '(unset)' : `rgb(${raw})`
    return Array.from(document.querySelectorAll<HTMLElement>('#brand-gallery [data-brand-kind]')).map(button => {
      const style = getComputedStyle(button)
      const content = button.querySelector<HTMLElement>('.v-btn__content')
      const svg = button.querySelector<SVGElement>('.v-btn__content svg')
      const loader = button.querySelector<HTMLElement>('.v-btn__loader')
      return {
        kind: button.dataset.brandKind ?? '',
        color: style.color,
        label: content ? getComputedStyle(content).color : '',
        icon: svg ? getComputedStyle(svg).color : null,
        loader: loader ? getComputedStyle(loader).color : null,
        background: style.backgroundColor,
        onPrimary,
      }
    })
  })
}
