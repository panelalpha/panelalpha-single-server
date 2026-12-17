import type { ConsoleSettingsState } from '@/entities/ai-console/ai-console-settings.api'
import { flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { VCombobox, VSelect } from 'vuetify/components'
import * as settingsApi from '@/entities/ai-console/ai-console-settings.api'
import { useAlertsStore } from '@/shared/alerts/alerts.store'
import { controlAfterLabel, formLabels, labelByText } from '@/test/field-shape'
import { mountKit } from '@/test/mount-kit'
import AiConsoleSettings from './AiConsoleSettings.vue'

vi.mock('@/entities/ai-console/ai-console-settings.api', () => ({
  getConsoleSettings: vi.fn(),
  updateConsoleSettings: vi.fn(),
  listModels: vi.fn(),
  getPanelAlphaAiUsage: vi.fn(),
  removeConsoleKey: vi.fn(),
}))

function state (overrides: Partial<ConsoleSettingsState> = {}, provider: Partial<ConsoleSettingsState['provider']> = {}): ConsoleSettingsState {
  return {
    provider: {
      driver: 'openai-compatible',
      model: 'gpt-5.5',
      compaction_model: null,
      url: 'https://llm.example.com/v1',
      has_key: true,
      configured: true,
      context_window: null,
      compaction_threshold: null,
      ...provider,
    },
    drivers: ['anthropic', 'openai', 'openai-compatible', 'gemini', 'mistral', 'ollama', 'openrouter', 'deepseek', 'xai', 'groq', 'azure'],
    url_required: ['openai-compatible', 'ollama', 'azure'],
    keyless: ['ollama'],
    can_configure: true,
    compaction: { enabled: true, context_window: 128_000, threshold: 0.75, compact_at: 96_000 },
    vision: true,
    ...overrides,
  }
}

async function mountTab (initial: ConsoleSettingsState = state()) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const wrapper = await mountKit(AiConsoleSettings, { props: { state: initial }, global: { plugins: [pinia] } })
  await flushPromises()
  return wrapper
}

type Wrapper = Awaited<ReturnType<typeof mountTab>>

function pickDriver (wrapper: Wrapper, driver: string): Promise<void> {
  wrapper.findComponent(VSelect).vm.$emit('update:modelValue', driver)
  return flushPromises()
}

const settled = () => vi.advanceTimersByTimeAsync(600)

describe('AiConsoleSettings', () => {
  beforeEach(() => {
    vi.resetAllMocks()
    vi.useFakeTimers({ shouldAdvanceTime: true })
    vi.mocked(settingsApi.listModels).mockResolvedValue([])
  })

  afterEach(() => {
    vi.useRealTimers()
  })

  it('asks for the provider, the API key, the URL, then the model, the context, the compaction model and the screenshots', async () => {
    const wrapper = await mountTab()

    expect(formLabels(wrapper.element).map(label => label.textContent?.trim())).toEqual([
      'heading.aiConsole.settings.driver',
      'heading.aiConsole.settings.apiKey',
      'heading.aiConsole.settings.url',
      'heading.aiConsole.settings.model',
      'heading.aiConsole.settings.contextWindow',
      'heading.aiConsole.settings.threshold',
      'heading.aiConsole.settings.compactionModel',
    ])
    const root = wrapper.element
    expect(controlAfterLabel(root, labelByText(root, 'heading.aiConsole.settings.driver')!, '[data-testid="ai-console-settings-driver"]')).not.toBeNull()
    expect(controlAfterLabel(root, labelByText(root, 'heading.aiConsole.settings.apiKey')!, '[data-testid="ai-console-settings-key"]')).not.toBeNull()
    expect(controlAfterLabel(root, labelByText(root, 'heading.aiConsole.settings.url')!, '[data-testid="ai-console-settings-url"]')).not.toBeNull()
    expect(controlAfterLabel(root, labelByText(root, 'heading.aiConsole.settings.model')!, '[data-testid="ai-console-settings-model"]')).not.toBeNull()
    // The switch comes last, under its own section.
    const text = wrapper.text()
    expect(text.indexOf('heading.aiConsole.settings.compactionModel')).toBeLessThan(text.indexOf('heading.aiConsole.settings.vision'))
    expect(wrapper.find('[data-testid="ai-console-settings-vision"] input').element).toHaveProperty('checked', true)
    // Readable provider names.
    expect(wrapper.findComponent(VSelect).props('items')).toContainEqual({ title: 'OpenAI-compatible (custom URL)', value: 'openai-compatible' })
    expect(wrapper.findComponent(VSelect).props('items')).toContainEqual({ title: 'Azure OpenAI', value: 'azure' })
  })

  it('starts with an empty key field that keeps the saved key', async () => {
    const wrapper = await mountTab()

    const key = wrapper.get('[data-testid="ai-console-settings-key"]')
    expect(key.get('input').attributes('type')).toBe('password')
    expect((key.get('input').element as HTMLInputElement).value).toBe('')
    expect(key.text()).toContain('heading.aiConsole.settings.apiKeyStored')
  })

  it('asks the URL of a driver that needs one and keeps it behind a link for the others', async () => {
    const wrapper = await mountTab(state({}, { driver: 'anthropic', url: null }))

    expect(wrapper.find('[data-testid="ai-console-settings-url"]').exists()).toBe(false)
    await wrapper.get('[data-testid="ai-console-settings-override"]').trigger('click')
    expect(wrapper.get('[data-testid="ai-console-settings-url"]').text()).toContain('heading.aiConsole.settings.overrideUrlHint')
    expect(labelByText(wrapper.element, 'heading.aiConsole.settings.overrideUrl')).not.toBeNull()

    await pickDriver(wrapper, 'ollama')
    expect(labelByText(wrapper.element, 'heading.aiConsole.settings.url')).not.toBeNull()
    expect(wrapper.find('[data-testid="ai-console-settings-override"]').exists()).toBe(false)
    // Ollama needs no key.
    expect(wrapper.get('[data-testid="ai-console-settings-key"]').text()).toContain('heading.aiConsole.settings.apiKeyOptional')

    await pickDriver(wrapper, 'openai')
    expect(wrapper.find('[data-testid="ai-console-settings-url"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="ai-console-settings-override"]').exists()).toBe(true)
  })

  it('does not carry the saved provider\'s URL and model over to another one, and brings them back with it', async () => {
    const wrapper = await mountTab()

    await pickDriver(wrapper, 'anthropic')
    expect(wrapper.find('[data-testid="ai-console-settings-url"]').exists()).toBe(false)
    expect(wrapper.findComponent(VCombobox).props('modelValue')).toBe('')

    await pickDriver(wrapper, 'openai-compatible')
    expect((wrapper.get('[data-testid="ai-console-settings-url"] input').element as HTMLInputElement).value).toBe('https://llm.example.com/v1')
    expect(wrapper.findComponent(VCombobox).props('modelValue')).toBe('gpt-5.5')

    // What was typed stays.
    await wrapper.get('[data-testid="ai-console-settings-url"] input').setValue('https://gw.example.com/v1')
    await pickDriver(wrapper, 'openai')
    expect((wrapper.get('[data-testid="ai-console-settings-url"] input').element as HTMLInputElement).value).toBe('https://gw.example.com/v1')
    expect(labelByText(wrapper.element, 'heading.aiConsole.settings.overrideUrl')).not.toBeNull()
  })

  it('lists the saved provider\'s models on its own once the form rests, and fills the context window from a picked one', async () => {
    vi.mocked(settingsApi.listModels).mockResolvedValue([{ id: 'gpt-5.5', context_length: 400_000 }, { id: 'gpt-5-mini', name: 'Mini' }])
    const wrapper = await mountTab()

    expect(settingsApi.listModels).not.toHaveBeenCalled()
    await settled()
    await flushPromises()
    expect(settingsApi.listModels).toHaveBeenCalledWith({ driver: 'openai-compatible', url: 'https://llm.example.com/v1' })
    const combobox = wrapper.findComponent(VCombobox)
    expect(combobox.props('items')).toEqual([
      { value: 'gpt-5.5', title: 'gpt-5.5' },
      { value: 'gpt-5-mini', title: 'gpt-5-mini · Mini' },
    ])
    expect(wrapper.get('[data-testid="ai-console-settings-model"]').text()).toContain('heading.aiConsole.settings.modelContext')

    combobox.vm.$emit('update:modelValue', 'gpt-5-mini')
    await flushPromises()
    expect((wrapper.get('[data-testid="ai-console-settings-context-window"] input').element as HTMLInputElement).value).toBe('')
    combobox.vm.$emit('update:modelValue', 'gpt-5.5')
    await flushPromises()
    expect((wrapper.get('[data-testid="ai-console-settings-context-window"] input').element as HTMLInputElement).value).toBe('400000')

    // Free text stays allowed.
    combobox.vm.$emit('update:modelValue', 'my-own-model')
    await flushPromises()
    expect(wrapper.findComponent(VCombobox).props('modelValue')).toBe('my-own-model')
  })

  it('waits for another provider\'s key (and URL) before it asks, debounced, and refreshes on request', async () => {
    const wrapper = await mountTab(state({}, { driver: 'anthropic', url: null }))
    await settled()
    vi.mocked(settingsApi.listModels).mockClear()

    await pickDriver(wrapper, 'openai')
    await settled()
    expect(settingsApi.listModels).not.toHaveBeenCalled()
    expect(wrapper.get('[data-testid="ai-console-settings-model"]').text()).toContain('heading.aiConsole.settings.modelsWaiting')

    await wrapper.get('[data-testid="ai-console-settings-key"] input').setValue('sk-o')
    await wrapper.get('[data-testid="ai-console-settings-key"] input').setValue('sk-op')
    expect(settingsApi.listModels).not.toHaveBeenCalled()
    await settled()
    await flushPromises()
    expect(settingsApi.listModels).toHaveBeenCalledTimes(1)
    expect(settingsApi.listModels).toHaveBeenCalledWith({ driver: 'openai', api_key: 'sk-op' })

    await wrapper.get('[data-testid="ai-console-settings-refresh-models"]').trigger('click')
    await flushPromises()
    expect(settingsApi.listModels).toHaveBeenLastCalledWith({ driver: 'openai', api_key: 'sk-op', refresh: true })

    // A gateway needs its URL too.
    vi.mocked(settingsApi.listModels).mockClear()
    await pickDriver(wrapper, 'openai-compatible')
    await settled()
    expect(settingsApi.listModels).not.toHaveBeenCalled()
    await wrapper.get('[data-testid="ai-console-settings-url"] input').setValue('https://gw.example.com/v1')
    await settled()
    await flushPromises()
    expect(settingsApi.listModels).toHaveBeenCalledWith({ driver: 'openai-compatible', api_key: 'sk-op', url: 'https://gw.example.com/v1' })
  })

  it('shows why the provider listed no models', async () => {
    vi.mocked(settingsApi.listModels).mockRejectedValue({ response: { status: 422, data: { message: 'The provider refused the key.' } } })
    const wrapper = await mountTab()
    await settled()
    await flushPromises()

    expect(wrapper.get('[data-testid="ai-console-settings-model"]').text()).toContain('The provider refused the key.')
  })

  it('saves the form: an empty key keeps the saved one, the screenshots switch goes along', async () => {
    const answer = state({ vision: false }, { model: 'gpt-5-mini' })
    vi.mocked(settingsApi.updateConsoleSettings).mockResolvedValue(answer)
    const wrapper = await mountTab()
    const save = wrapper.get('[data-testid="ai-console-settings-save"]')
    expect(save.attributes('disabled')).toBeDefined()

    wrapper.findComponent(VCombobox).vm.$emit('update:modelValue', 'gpt-5-mini')
    await wrapper.get('[data-testid="ai-console-settings-vision"] input').setValue(false)
    await flushPromises()
    expect(save.attributes('disabled')).toBeUndefined()
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(settingsApi.updateConsoleSettings).toHaveBeenCalledWith({
      driver: 'openai-compatible',
      url: 'https://llm.example.com/v1',
      model: 'gpt-5-mini',
      context_window: null,
      compaction_threshold: null,
      compaction_model: '',
      vision: false,
    })
    expect(wrapper.emitted('saved')).toEqual([[answer]])
    expect(useAlertsStore().activeAlerts.at(-1)).toMatchObject({ success: true, successMessage: 'settings.saved' })
    expect(save.attributes('disabled')).toBeDefined()
  })

  it('sends a typed key, the threshold as a share and the window as a number', async () => {
    vi.mocked(settingsApi.updateConsoleSettings).mockResolvedValue(state())
    const wrapper = await mountTab()

    await wrapper.get('[data-testid="ai-console-settings-key"] input').setValue(' sk-new ')
    await wrapper.get('[data-testid="ai-console-settings-context-window"] input').setValue('200000')
    await wrapper.get('[data-testid="ai-console-settings-threshold"] input').setValue('60')
    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(settingsApi.updateConsoleSettings).toHaveBeenCalledWith(expect.objectContaining({ api_key: 'sk-new', context_window: 200_000, compaction_threshold: 0.6 }))
  })

  it('does not save another provider without its own key or a gateway without its URL', async () => {
    const wrapper = await mountTab(state({}, { driver: 'anthropic', url: null, model: 'claude' }))

    await pickDriver(wrapper, 'openai')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(settingsApi.updateConsoleSettings).not.toHaveBeenCalled()
    expect(wrapper.get('[data-testid="ai-console-settings-key"]').text()).toContain('settings.validation.required')

    await wrapper.get('[data-testid="ai-console-settings-key"] input').setValue('sk-o')
    await pickDriver(wrapper, 'openai-compatible')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(settingsApi.updateConsoleSettings).not.toHaveBeenCalled()
    expect(wrapper.get('[data-testid="ai-console-settings-url"]').text()).toContain('settings.validation.required')
  })

  it('puts a 422 under its field and Cancel goes back to the saved settings', async () => {
    vi.mocked(settingsApi.updateConsoleSettings).mockRejectedValue({ response: { status: 422, data: { errors: { url: ['The url field must be a valid URL.'] } } } })
    const wrapper = await mountTab()

    await wrapper.get('[data-testid="ai-console-settings-url"] input').setValue('https://other.example.com/v1')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.get('[data-testid="ai-console-settings-url"]').text()).toContain('The url field must be a valid URL.')

    await wrapper.get('[data-testid="ai-console-settings-cancel"]').trigger('click')
    await flushPromises()
    expect((wrapper.get('[data-testid="ai-console-settings-url"] input').element as HTMLInputElement).value).toBe('https://llm.example.com/v1')
    expect(wrapper.get('[data-testid="ai-console-settings-url"]').text()).not.toContain('The url field must be a valid URL.')
    expect(wrapper.get('[data-testid="ai-console-settings-cancel"]').attributes('disabled')).toBeDefined()
  })

  describe('Remove key', () => {
    const q = (selector: string) => document.querySelector<HTMLElement>(selector)

    it('is offered only while a key is saved', async () => {
      const none = await mountTab(state({}, { has_saved_key: false }))
      expect(none.find('[data-testid="ai-console-settings-remove-key"]').exists()).toBe(false)
      none.unmount()

      const wrapper = await mountTab(state({}, { has_saved_key: true }))
      expect(wrapper.get('[data-testid="ai-console-settings-remove-key"]').text()).toBe('heading.aiConsole.settings.removeKey.action')
    })

    it('removes the key only after the confirmation, then starts the form again from the answer', async () => {
      const answer = state({}, { has_key: false, has_saved_key: false, configured: false })
      vi.mocked(settingsApi.removeConsoleKey).mockResolvedValue(answer)
      const wrapper = await mountTab(state({}, { has_saved_key: true }))
      await wrapper.get('[data-testid="ai-console-settings-url"] input').setValue('https://other.example.com/v1')

      await wrapper.get('[data-testid="ai-console-settings-remove-key"]').trigger('click')
      await flushPromises()
      expect(q('[data-testid="ai-console-remove-key-text"]')!.textContent).toContain('heading.aiConsole.settings.removeKey.text')
      expect(settingsApi.removeConsoleKey).not.toHaveBeenCalled()

      q('.ai-console-remove-key-confirm')!.click()
      await flushPromises()

      expect(settingsApi.removeConsoleKey).toHaveBeenCalledOnce()
      expect(wrapper.emitted('saved')).toEqual([[answer]])
      expect(useAlertsStore().activeAlerts.at(-1)).toMatchObject({ success: true, successMessage: 'heading.aiConsole.settings.removeKey.removed' })
      expect((wrapper.get('[data-testid="ai-console-settings-url"] input').element as HTMLInputElement).value).toBe('https://llm.example.com/v1')
      expect(settingsApi.updateConsoleSettings).not.toHaveBeenCalled()
    })

    it('does nothing on Cancel and shows a refusal', async () => {
      vi.mocked(settingsApi.removeConsoleKey).mockRejectedValue({ response: { status: 403, data: { message: 'The model settings are set by the administrator.' } } })
      const wrapper = await mountTab(state({}, { has_saved_key: true }))

      await wrapper.get('[data-testid="ai-console-settings-remove-key"]').trigger('click')
      await flushPromises()
      q('.ai-console-remove-key-cancel')!.click()
      await flushPromises()
      expect(settingsApi.removeConsoleKey).not.toHaveBeenCalled()

      await wrapper.get('[data-testid="ai-console-settings-remove-key"]').trigger('click')
      await flushPromises()
      q('.ai-console-remove-key-confirm')!.click()
      await flushPromises()
      expect(settingsApi.removeConsoleKey).toHaveBeenCalledOnce()
      expect(wrapper.emitted('saved')).toBeUndefined()
      expect(useAlertsStore().activeAlerts.at(-1)).toMatchObject({ success: false, errorMessage: 'The model settings are set by the administrator.' })
    })
  })

  describe('the free PanelAlpha AI', () => {
    function freeState (panelalpha: Partial<NonNullable<ConsoleSettingsState['panelalpha']>> = {}, provider: Partial<ConsoleSettingsState['provider']> = {}): ConsoleSettingsState {
      return state({
        drivers: ['panelalpha', 'anthropic', 'openai'],
        panelalpha: {
          available: true,
          paired: true,
          terms_accepted: false,
          terms_version: '2026-11-25',
          has_key: false,
          models: [{ id: 'panelalpha-default', name: 'PanelAlpha Default', context_length: 131_072 }, { id: 'panelalpha-fast' }],
          default_model: 'panelalpha-default',
          plan: 'free',
          limits: null,
          ...panelalpha,
        },
      }, { driver: 'anthropic', url: null, model: 'claude', ...provider })
    }

    it('asks no key, URL or window and saves only once the terms are ticked', async () => {
      vi.mocked(settingsApi.updateConsoleSettings).mockResolvedValue(freeState({ terms_accepted: true, has_key: true }, { driver: 'panelalpha', model: 'panelalpha-default' }))
      const wrapper = await mountTab(freeState())

      await pickDriver(wrapper, 'panelalpha')
      expect(wrapper.find('[data-testid="ai-console-settings-key"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="ai-console-settings-url"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="ai-console-settings-context-window"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="ai-console-settings-compaction"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="ai-console-settings-save"]').attributes('disabled')).toBeDefined()

      await wrapper.get('[data-testid="ai-console-settings-panelalpha-terms"] input').setValue(true)
      await flushPromises()
      expect(wrapper.get('[data-testid="ai-console-settings-save"]').attributes('disabled')).toBeUndefined()
      await wrapper.get('form').trigger('submit')
      await flushPromises()

      expect(settingsApi.updateConsoleSettings).toHaveBeenCalledWith({ driver: 'panelalpha', model: '', accept_terms: true, vision: true })
      expect(settingsApi.listModels).not.toHaveBeenCalled()
    })

    it('still offers to remove the own provider\'s saved key', async () => {
      const wrapper = await mountTab(freeState({ terms_accepted: true, has_key: true }, { driver: 'panelalpha', model: 'panelalpha-default', has_saved_key: true }))

      expect(wrapper.get('[data-testid="ai-console-settings-panelalpha"]').text()).toContain('heading.aiConsole.settings.removeKey.keptForSwitch')
      expect(wrapper.find('[data-testid="ai-console-settings-remove-key"]').exists()).toBe(true)
    })

    it('asks to connect the panel while it is not paired', async () => {
      const wrapper = await mountTab(freeState({ paired: false }))

      await pickDriver(wrapper, 'panelalpha')

      expect(wrapper.get('[data-testid="ai-console-settings-panelalpha-connect"]').text()).toBe('heading.aiConsole.settings.panelalpha.connect')
      expect(wrapper.find('[data-testid="ai-console-settings-panelalpha-terms"]').exists()).toBe(false)
      expect(wrapper.get('[data-testid="ai-console-settings-save"]').attributes('disabled')).toBeDefined()

      await wrapper.get('[data-testid="ai-console-settings-panelalpha-connect-link"]').trigger('click')
      expect(wrapper.emitted('connect')).toHaveLength(1)
    })

    it('shows the spend of the period once the panel holds the key', async () => {
      vi.mocked(settingsApi.getPanelAlphaAiUsage).mockResolvedValue({ spent_usd: 0.42, budget_usd: 2, resets_at: null })

      const wrapper = await mountTab(freeState({ terms_accepted: true, has_key: true }, { driver: 'panelalpha', model: 'panelalpha-default' }))

      expect(settingsApi.getPanelAlphaAiUsage).toHaveBeenCalledOnce()
      expect(wrapper.get('[data-testid="ai-console-settings-panelalpha-usage"]').text()).toBe('heading.aiConsole.settings.panelalpha.usage')
    })
  })
})
