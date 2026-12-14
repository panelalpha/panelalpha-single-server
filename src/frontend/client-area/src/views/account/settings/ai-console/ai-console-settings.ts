// The pure half of Settings > AI Console: the console's language model, asked top to bottom in the order it is set up (the provider, its
// API key, its address, then the model the provider lists, the context window, the compaction model and the screenshots).
import type { SelectItem, Translate } from '@/views/account/settings/settings-general'
import type {
  ConsoleSettingsInput,
  ConsoleSettingsState,
  ModelListInput,
  PanelAlphaAiUsage,
  ProviderModel,
} from '@/entities/ai-console/ai-console-settings.api'

/** The request keys whose 422 errors show under a field of the form. */
export const AI_CONSOLE_FIELDS = ['driver', 'api_key', 'url', 'model', 'context_window', 'compaction_threshold', 'compaction_model', 'vision', 'accept_terms']

/** The free PanelAlpha AI: a key the PanelAlpha Hub issues to a paired panel, with its own models and limits. */
export const PANELALPHA = 'panelalpha'

/** The providers by their own names (laravel/ai's driver keys are not words to translate). */
export const DRIVER_NAMES: Readonly<Record<string, string>> = {
  [PANELALPHA]: 'PanelAlpha AI (free)',
  'anthropic': 'Anthropic',
  'openai': 'OpenAI',
  'openai-compatible': 'OpenAI-compatible (custom URL)',
  'gemini': 'Google Gemini',
  'mistral': 'Mistral',
  'ollama': 'Ollama',
  'openrouter': 'OpenRouter',
  'deepseek': 'DeepSeek',
  'xai': 'xAI',
  'groq': 'Groq',
  'azure': 'Azure OpenAI',
}

/** The backend's lists (`url_required`, `keyless`), for an answer without them. */
const URL_REQUIRED = ['openai-compatible', 'ollama', 'azure']
const KEYLESS = ['ollama']
/** Azure lists deployments, not models (`ProviderModels::supports`). */
const NO_MODEL_LIST = new Set(['azure'])

/** The context windows and thresholds the backend accepts (`ConsoleProvider::MIN_CONTEXT_WINDOW` …), the threshold in percent. */
export const MIN_WINDOW = 4096
export const MAX_WINDOW = 2_000_000
export const MIN_THRESHOLD = 10
export const MAX_THRESHOLD = 95

export interface AiConsoleForm {
  driver: string
  /** Empty keeps the saved key. */
  apiKey: string
  url: string
  model: string
  /** Tokens as typed; empty: the server's default. */
  contextWindow: string
  /** Percent as typed; empty: the server's default. */
  threshold: string
  compactionModel: string
  vision: boolean
  /** The free PanelAlpha AI's terms, ticked in this form (once accepted, they stay). */
  acceptTerms: boolean
}

export function driverItems (drivers: readonly string[]): SelectItem[] {
  return drivers.map(name => ({ title: DRIVER_NAMES[name] ?? name, value: name }))
}

export function driverName (driver: string): string {
  return DRIVER_NAMES[driver] ?? driver
}

/** The driver cannot run without a base URL here (an OpenAI-compatible gateway, Ollama, Azure). */
export function urlRequired (state: ConsoleSettingsState, driver: string): boolean {
  return (state.url_required ?? URL_REQUIRED).includes(driver)
}

export function keyless (state: ConsoleSettingsState, driver: string): boolean {
  return (state.keyless ?? KEYLESS).includes(driver)
}

/** The saved API key belongs to this driver: an empty key field keeps it (the backend sends it to no other provider). */
export function keepsSavedKey (state: ConsoleSettingsState, driver: string): boolean {
  return state.provider.has_key && state.provider.driver === driver
}

/** The provider lists its models through `POST /models`: not the free PanelAlpha AI, whose models come with the page. */
export function listsModels (driver: string): boolean {
  return driver !== '' && driver !== PANELALPHA && !NO_MODEL_LIST.has(driver)
}

/** The free PanelAlpha AI's models, in the shape the model field lists. */
export function panelAlphaModels (state: ConsoleSettingsState): ProviderModel[] {
  return (state.panelalpha?.models ?? []).map(({ id, name, context_length }) => ({
    id,
    ...(name ? { name } : {}),
    ...(context_length ? { context_length } : {}),
  }))
}

/** What keeps Save off for the free PanelAlpha AI: the panel is not paired, or the terms are neither accepted nor ticked. */
export function panelAlphaBlocked (form: AiConsoleForm, state: ConsoleSettingsState): 'not_paired' | 'terms' | null {
  const ai = state.panelalpha
  if (form.driver !== PANELALPHA) {
    return null
  }
  if (!ai?.paired) {
    return 'not_paired'
  }
  return ai.terms_accepted || form.acceptTerms ? null : 'terms'
}

/** Dollars as the Hub counts them: cents, or a tenth of a cent below one cent. */
export function formatUsd (value: number): string {
  const digits = value > 0 && value < 0.01 ? 3 : 2
  return new Intl.NumberFormat(undefined, { style: 'currency', currency: 'USD', minimumFractionDigits: digits, maximumFractionDigits: digits })
    .format(value)
}

export function formatDay (iso: string): string {
  const date = new Date(iso)
  return Number.isNaN(date.getTime()) ? iso : new Intl.DateTimeFormat(undefined, { dateStyle: 'medium', timeZone: 'UTC' }).format(date)
}

/** "$0.42 of $2.00 used, renews on Dec 1, 2026", or the spend alone when the Hub names no budget. */
export function usageLine (usage: PanelAlphaAiUsage, t: Translate): string {
  const spent = formatUsd(usage.spent_usd)
  const used = usage.budget_usd === null
    ? t('heading.aiConsole.settings.panelalpha.usageSpent', { spent })
    : t('heading.aiConsole.settings.panelalpha.usage', { spent, budget: formatUsd(usage.budget_usd) })
  return usage.resets_at ? `${used} ${t('heading.aiConsole.settings.panelalpha.renews', { date: formatDay(usage.resets_at) })}` : used
}

/**
 * What `POST /models` is asked with, once the fields above the model are filled: the provider, its key (typed, or the saved one of the
 * saved provider, or none for a keyless one) and its URL where it needs one. `null` while one is missing.
 */
export function modelListInput (form: AiConsoleForm, state: ConsoleSettingsState): ModelListInput | null {
  if (!listsModels(form.driver)) {
    return null
  }
  const key = form.apiKey.trim()
  const url = form.url.trim()
  if (key === '' && !keyless(state, form.driver) && !keepsSavedKey(state, form.driver)) {
    return null
  }
  if (url === '' && urlRequired(state, form.driver)) {
    return null
  }
  return {
    driver: form.driver,
    ...(url === '' ? {} : { url }),
    ...(key === '' ? {} : { api_key: key }),
  }
}

/** The whole number a field holds, `null` when empty, `NaN` when it is not one. */
export function wholeNumber (value: string): number | null {
  const text = value.replaceAll(/[\s,_]/g, '')
  if (text === '') {
    return null
  }
  return /^\d+$/.test(text) ? Number(text) : Number.NaN
}

export function formatTokens (value: number): string {
  return new Intl.NumberFormat().format(value)
}

/** A listed model's context length, within what the backend accepts. */
export function fittedWindow (contextLength: number): number {
  return Math.min(MAX_WINDOW, Math.max(MIN_WINDOW, contextLength))
}

export function windowRule (t: Translate): (value: string | null | undefined) => true | string {
  return value => {
    const number = wholeNumber(String(value ?? ''))
    return number === null || (number >= MIN_WINDOW && number <= MAX_WINDOW)
      ? true
      : t('heading.aiConsole.settings.contextWindowRange', { min: formatTokens(MIN_WINDOW), max: formatTokens(MAX_WINDOW) })
  }
}

export function thresholdRule (t: Translate): (value: string | null | undefined) => true | string {
  return value => {
    const number = wholeNumber(String(value ?? ''))
    return number === null || (number >= MIN_THRESHOLD && number <= MAX_THRESHOLD)
      ? true
      : t('heading.aiConsole.settings.thresholdRange', { min: MIN_THRESHOLD, max: MAX_THRESHOLD })
  }
}

/** The form of the saved settings: the key field starts empty (the page never sees the key). */
export function initialForm (state: ConsoleSettingsState): AiConsoleForm {
  const provider = state.provider
  return {
    driver: provider.driver || '',
    apiKey: '',
    url: provider.url ?? '',
    model: provider.model ?? '',
    contextWindow: provider.context_window ? String(provider.context_window) : '',
    threshold: typeof provider.compaction_threshold === 'number' ? String(Math.round(provider.compaction_threshold * 100)) : '',
    compactionModel: provider.compaction_model ?? '',
    vision: state.vision !== false,
    acceptTerms: false,
  }
}

/** Save is active only while some field differs from the last load or save (a typed key always does). */
export function formChanged (form: AiConsoleForm, saved: AiConsoleForm): boolean {
  return (Object.keys(form) as Array<keyof AiConsoleForm>).some(key => {
    const value = form[key]
    return typeof value === 'string' ? value.trim() !== String(saved[key]).trim() : value !== saved[key]
  })
}

/**
 * `PUT /settings`: an empty key keeps the saved one, an empty URL, compaction model, window or threshold clears it. The free PanelAlpha
 * AI sends its model (empty: the Hub's default), the terms when ticked and the screenshots switch: the Hub sets the rest, and the own
 * provider's key and URL stay saved for a switch back.
 */
export function settingsPayload (form: AiConsoleForm): ConsoleSettingsInput {
  if (form.driver === PANELALPHA) {
    return {
      driver: PANELALPHA,
      model: form.model.trim(),
      ...(form.acceptTerms ? { accept_terms: true } : {}),
      vision: form.vision,
    }
  }
  const percent = wholeNumber(form.threshold)
  const key = form.apiKey.trim()
  return {
    driver: form.driver,
    ...(key === '' ? {} : { api_key: key }),
    url: form.url.trim(),
    model: form.model.trim(),
    context_window: wholeNumber(form.contextWindow),
    compaction_threshold: percent === null ? null : percent / 100,
    compaction_model: form.compactionModel.trim(),
    vision: form.vision,
  }
}
