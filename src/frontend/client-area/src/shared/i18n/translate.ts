/** The i18next `t` as the pure helpers take it, so they need no i18n instance. */
export type Translate = (key: string, options?: Record<string, unknown>) => string
