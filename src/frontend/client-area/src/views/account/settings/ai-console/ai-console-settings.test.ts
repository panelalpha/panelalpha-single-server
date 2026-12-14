import type { ConsoleSettingsState, PanelAlphaAiState } from '@/entities/ai-console/ai-console-settings.api'
import { describe, expect, it } from 'vitest'
import {
  type AiConsoleForm,
  driverItems,
  fittedWindow,
  formChanged,
  initialForm,
  keepsSavedKey,
  keyless,
  listsModels,
  modelListInput,
  PANELALPHA,
  panelAlphaBlocked,
  panelAlphaModels,
  settingsPayload,
  thresholdRule,
  urlRequired,
  usageLine,
  wholeNumber,
  windowRule,
} from './ai-console-settings'

const t = (key: string) => key

function state (overrides: Partial<ConsoleSettingsState> = {}, provider: Partial<ConsoleSettingsState['provider']> = {}): ConsoleSettingsState {
  return {
    provider: {
      driver: 'anthropic',
      model: 'claude-sonnet-5-5',
      compaction_model: null,
      url: null,
      has_key: true,
      configured: true,
      context_window: null,
      compaction_threshold: null,
      ...provider,
    },
    drivers: ['anthropic', 'openai', 'openai-compatible', 'ollama', 'azure'],
    url_required: ['openai-compatible', 'ollama', 'azure'],
    keyless: ['ollama'],
    can_configure: true,
    compaction: { enabled: true, context_window: 128_000, threshold: 0.75, compact_at: 96_000 },
    vision: true,
    ...overrides,
  }
}

function form (overrides: Partial<AiConsoleForm> = {}): AiConsoleForm {
  return { driver: 'anthropic', apiKey: '', url: '', model: '', contextWindow: '', threshold: '', compactionModel: '', vision: true, acceptTerms: false, ...overrides }
}

describe('ai-console-settings', () => {
  it('names the providers by their own names', () => {
    expect(driverItems(['anthropic', 'openai-compatible', 'gemini', 'xai', 'azure', 'future'])).toEqual([
      { title: 'Anthropic', value: 'anthropic' },
      { title: 'OpenAI-compatible (custom URL)', value: 'openai-compatible' },
      { title: 'Google Gemini', value: 'gemini' },
      { title: 'xAI', value: 'xai' },
      { title: 'Azure OpenAI', value: 'azure' },
      { title: 'future', value: 'future' },
    ])
  })

  it('asks a URL of the drivers that need one and no key of Ollama, as the backend says (or its defaults)', () => {
    expect(urlRequired(state(), 'openai-compatible')).toBe(true)
    expect(urlRequired(state(), 'ollama')).toBe(true)
    expect(urlRequired(state(), 'openai')).toBe(false)
    expect(urlRequired(state({ url_required: undefined }), 'azure')).toBe(true)
    expect(keyless(state(), 'ollama')).toBe(true)
    expect(keyless(state({ keyless: undefined }), 'anthropic')).toBe(false)
    expect(listsModels('azure')).toBe(false)
    expect(listsModels('')).toBe(false)
  })

  it('keeps the saved key only for the saved provider', () => {
    expect(keepsSavedKey(state(), 'anthropic')).toBe(true)
    expect(keepsSavedKey(state(), 'openai')).toBe(false)
    expect(keepsSavedKey(state({}, { has_key: false }), 'anthropic')).toBe(false)
  })

  it('lists the models once the provider, its key and its URL are there', () => {
    // The saved provider with its saved key.
    expect(modelListInput(form(), state())).toEqual({ driver: 'anthropic' })
    // Another provider needs its own key.
    expect(modelListInput(form({ driver: 'openai' }), state())).toBeNull()
    expect(modelListInput(form({ driver: 'openai', apiKey: ' sk-o ' }), state())).toEqual({ driver: 'openai', api_key: 'sk-o' })
    // A gateway needs its URL too.
    expect(modelListInput(form({ driver: 'openai-compatible', apiKey: 'k' }), state())).toBeNull()
    expect(modelListInput(form({ driver: 'openai-compatible', apiKey: 'k', url: 'https://llm.example.com/v1' }), state()))
      .toEqual({ driver: 'openai-compatible', api_key: 'k', url: 'https://llm.example.com/v1' })
    // Ollama: a URL, no key.
    expect(modelListInput(form({ driver: 'ollama', url: 'http://ollama:11434' }), state())).toEqual({ driver: 'ollama', url: 'http://ollama:11434' })
    // Azure lists deployments: none to ask for.
    expect(modelListInput(form({ driver: 'azure', apiKey: 'k', url: 'https://x.openai.azure.com' }), state())).toBeNull()
  })

  it('reads whole numbers and checks the window and the threshold against the backend range', () => {
    expect(wholeNumber('')).toBeNull()
    expect(wholeNumber('200 000')).toBe(200_000)
    expect(wholeNumber('1.5')).toBeNaN()
    expect(windowRule(t)('')).toBe(true)
    expect(windowRule(t)('4096')).toBe(true)
    expect(windowRule(t)('1000')).toBe('heading.aiConsole.settings.contextWindowRange')
    expect(thresholdRule(t)('75')).toBe(true)
    expect(thresholdRule(t)('99')).toBe('heading.aiConsole.settings.thresholdRange')
    expect(fittedWindow(10_000_000)).toBe(2_000_000)
    expect(fittedWindow(1000)).toBe(4096)
  })

  it('starts from the saved settings with an empty key', () => {
    expect(initialForm(state({ vision: false }, { url: 'https://x', context_window: 200_000, compaction_threshold: 0.5, compaction_model: 'haiku' }))).toEqual({
      driver: 'anthropic',
      apiKey: '',
      url: 'https://x',
      model: 'claude-sonnet-5-5',
      contextWindow: '200000',
      threshold: '50',
      compactionModel: 'haiku',
      vision: false,
      acceptTerms: false,
    })
  })

  it('sees a change in any field, a typed key included', () => {
    expect(formChanged(form(), form())).toBe(false)
    expect(formChanged(form({ model: ' m ' }), form({ model: 'm' }))).toBe(false)
    expect(formChanged(form({ apiKey: 'k' }), form())).toBe(true)
    expect(formChanged(form({ vision: false }), form())).toBe(true)
  })

  it('sends an empty key as none (the saved one stays) and empty numbers as the server default', () => {
    expect(settingsPayload(form({ model: ' m ', url: ' ', contextWindow: '', threshold: '' }))).toEqual({
      driver: 'anthropic',
      url: '',
      model: 'm',
      context_window: null,
      compaction_threshold: null,
      compaction_model: '',
      vision: true,
    })
    expect(settingsPayload(form({ apiKey: ' sk ', contextWindow: '200000', threshold: '60', vision: false }))).toMatchObject({
      api_key: 'sk',
      context_window: 200_000,
      compaction_threshold: 0.6,
      vision: false,
    })
  })

  describe('the free PanelAlpha AI', () => {
    function free (overrides: Partial<PanelAlphaAiState> = {}): PanelAlphaAiState {
      return {
        available: true,
        paired: true,
        terms_accepted: false,
        terms_version: '2026-11-25',
        has_key: false,
        models: [{ id: 'panelalpha-default', name: 'PanelAlpha Default', context_length: 131_072, vision: true }, { id: 'panelalpha-fast' }],
        default_model: 'panelalpha-default',
        plan: 'free',
        limits: null,
        ...overrides,
      }
    }

    it('is named, lists no models through the provider and offers the Hub\'s', () => {
      expect(driverItems([PANELALPHA])).toEqual([{ title: 'PanelAlpha AI (free)', value: PANELALPHA }])
      expect(listsModels(PANELALPHA)).toBe(false)
      expect(modelListInput(form({ driver: PANELALPHA }), state({ panelalpha: free() }))).toBeNull()
      expect(panelAlphaModels(state({ panelalpha: free() }))).toEqual([
        { id: 'panelalpha-default', name: 'PanelAlpha Default', context_length: 131_072 },
        { id: 'panelalpha-fast' },
      ])
    })

    it('waits for the pairing, then for the terms once', () => {
      const choose = form({ driver: PANELALPHA })
      expect(panelAlphaBlocked(form(), state({ panelalpha: free({ paired: false }) }))).toBeNull()
      expect(panelAlphaBlocked(choose, state({ panelalpha: free({ paired: false }) }))).toBe('not_paired')
      expect(panelAlphaBlocked(choose, state())).toBe('not_paired')
      expect(panelAlphaBlocked(choose, state({ panelalpha: free() }))).toBe('terms')
      expect(panelAlphaBlocked({ ...choose, acceptTerms: true }, state({ panelalpha: free() }))).toBeNull()
      expect(panelAlphaBlocked(choose, state({ panelalpha: free({ terms_accepted: true }) }))).toBeNull()
    })

    it('sends the model, the ticked terms and the screenshots, never a key or URL', () => {
      expect(settingsPayload(form({ driver: PANELALPHA, apiKey: 'sk', url: 'https://x', model: ' ', acceptTerms: true, contextWindow: '9000' }))).toEqual({
        driver: PANELALPHA,
        model: '',
        accept_terms: true,
        vision: true,
      })
      expect(settingsPayload(form({ driver: PANELALPHA, model: 'panelalpha-fast' }))).toEqual({ driver: PANELALPHA, model: 'panelalpha-fast', vision: true })
    })

    it('reads the spend of the period', () => {
      const tr = (key: string, values?: Record<string, unknown>) => `${key} ${JSON.stringify(values ?? {})}`
      expect(usageLine({ spent_usd: 0.42, budget_usd: 2, resets_at: null }, tr))
        .toBe('heading.aiConsole.settings.panelalpha.usage {"spent":"$0.42","budget":"$2.00"}')
      expect(usageLine({ spent_usd: 0.004, budget_usd: null, resets_at: '2026-12-01T00:00:00Z' }, tr))
        .toMatch(/^heading\.aiConsole\.settings\.panelalpha\.usageSpent \{"spent":"\$0\.004"\} heading\.aiConsole\.settings\.panelalpha\.renews \{"date":".*2026.*"\}$/)
    })
  })
})
