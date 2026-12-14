import type { OpenApiDocument } from './api-docs.api'

/** The panel's accent and font in Scalar's own variables; its sticky sidebar starts under the fixed navbar (Vuetify's layout top). */
export function scalarCustomCss (): string {
  return [
    '.scalar-app {',
    '  --scalar-custom-header-height: var(--v-layout-top, 0px);',
    '  --scalar-font: inherit;',
    '}',
    '.light-mode, .dark-mode {',
    '  --scalar-color-accent: var(--v-primary-base);',
    '}',
  ].join('\n')
}

/** Scalar's configuration of the docs page: the document itself (never fetched by Scalar), the modern layout, the panel's theme and nothing that calls home. */
export function scalarConfiguration (document: OpenApiDocument, dark: boolean) {
  return {
    content: document,
    layout: 'modern' as const,
    darkMode: dark,
    forceDarkModeState: dark ? 'dark' as const : 'light' as const,
    hideDarkModeToggle: true,
    withDefaultFonts: false,
    telemetry: false,
    showDeveloperTools: 'never' as const,
    showToolbar: 'never' as const,
    documentDownloadType: 'json' as const,
    mcp: { disabled: true },
    agent: { disabled: true },
    customCss: scalarCustomCss(),
  }
}
