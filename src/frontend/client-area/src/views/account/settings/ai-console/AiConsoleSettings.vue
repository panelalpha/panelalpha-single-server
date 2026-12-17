<template>
  <v-form
    ref="form"
    data-testid="ai-console-settings"
    @submit.prevent="save"
  >
    <v-card-text class="pa-6 pb-0">
      <settings-section :title="t('heading.aiConsole.settings.sections.provider')">
        <v-row class="my-0">
          <v-col
            class="py-0"
            cols="12"
            sm="6"
          >
            <labeled-field :label="t('heading.aiConsole.settings.driver')">
              <settings-select
                v-model="values.driver"
                class="ai-settings-driver"
                data-testid="ai-console-settings-driver"
                :disabled="saving"
                :error-messages="fieldErrors.driver"
                :items="drivers"
                :rules="[requiredRule(t('heading.aiConsole.settings.driver'))]"
                @update:model-value="clearError('driver')"
              />
            </labeled-field>
          </v-col>

          <v-col
            v-if="!isFree"
            class="py-0"
            cols="12"
            sm="6"
          >
            <labeled-field :label="t('heading.aiConsole.settings.apiKey')">
              <v-text-field
                v-model="values.apiKey"
                autocomplete="new-password"
                class="v-input--md"
                data-testid="ai-console-settings-key"
                density="compact"
                :disabled="saving"
                :error-messages="fieldErrors.api_key"
                :hint="keyHint"
                name="api_key"
                :persistent-hint="keyHint !== ''"
                :rules="[keyRule]"
                single-line
                type="password"
                variant="outlined"
                @update:model-value="clearError('api_key')"
              />
            </labeled-field>

            <AppButton
              v-if="hasSavedKey"
              class="ai-settings-remove-key mb-4"
              data-testid="ai-console-settings-remove-key"
              :disabled="saving || removingKey"
              kind="link"
              type="button"
              @click="removeKeyOpen = true"
            >
              {{ t('heading.aiConsole.settings.removeKey.action') }}
            </AppButton>
          </v-col>

          <v-col
            v-if="isFree"
            class="py-0 mb-4"
            cols="12"
            data-testid="ai-console-settings-panelalpha"
          >
            <p class="ai-settings-hint p-3 mb-2">
              {{ t('heading.aiConsole.settings.panelalpha.about') }}
            </p>

            <template v-if="freeBlocked === 'not_paired'">
              <p
                class="p-3 mb-2"
                data-testid="ai-console-settings-panelalpha-connect"
              >
                {{ t('heading.aiConsole.settings.panelalpha.connect') }}
              </p>

              <AppButton
                class="ai-settings-connect"
                data-testid="ai-console-settings-panelalpha-connect-link"
                kind="link"
                type="button"
                @click="emit('connect')"
              >
                {{ t('heading.aiConsole.settings.panelalpha.connectLink') }}
              </AppButton>
            </template>

            <checkbox
              v-else-if="!freeState?.terms_accepted"
              v-model="values.acceptTerms"
              class="ai-settings-terms"
              data-testid="ai-console-settings-panelalpha-terms"
              :disabled="saving"
              :label="t('heading.aiConsole.settings.panelalpha.terms')"
            />

            <p
              v-if="usage"
              class="ai-settings-hint p-3 mb-0"
              data-testid="ai-console-settings-panelalpha-usage"
            >
              {{ usageLine(usage, t) }}
            </p>

            <template v-if="hasSavedKey">
              <p class="ai-settings-hint p-3 mt-2 mb-2">
                {{ t('heading.aiConsole.settings.removeKey.keptForSwitch') }}
              </p>

              <AppButton
                class="ai-settings-remove-key"
                data-testid="ai-console-settings-remove-key"
                :disabled="saving || removingKey"
                kind="link"
                type="button"
                @click="removeKeyOpen = true"
              >
                {{ t('heading.aiConsole.settings.removeKey.action') }}
              </AppButton>
            </template>
          </v-col>

          <v-col
            v-else-if="showUrl"
            class="py-0"
            cols="12"
          >
            <labeled-field :label="needsUrl ? t('heading.aiConsole.settings.url') : t('heading.aiConsole.settings.overrideUrl')">
              <v-text-field
                v-model="values.url"
                class="v-input--md"
                data-testid="ai-console-settings-url"
                density="compact"
                :disabled="saving"
                :error-messages="fieldErrors.url"
                :hint="needsUrl ? t('heading.aiConsole.settings.urlHint') : t('heading.aiConsole.settings.overrideUrlHint')"
                name="url"
                persistent-hint
                placeholder="https://"
                :rules="[urlRule]"
                single-line
                type="url"
                variant="outlined"
                @update:model-value="clearError('url')"
              />
            </labeled-field>
          </v-col>

          <v-col
            v-else
            class="py-0 mb-4"
            cols="12"
          >
            <AppButton
              class="ai-settings-override"
              data-testid="ai-console-settings-override"
              :disabled="saving || values.driver === ''"
              kind="link"
              type="button"
              @click="overrideOpen = true"
            >
              {{ t('heading.aiConsole.settings.overrideUrlToggle') }}
            </AppButton>
          </v-col>
        </v-row>
      </settings-section>

      <settings-section :title="t('heading.aiConsole.settings.sections.model')">
        <v-row class="my-0">
          <v-col
            class="py-0"
            cols="12"
          >
            <labeled-field :label="t('heading.aiConsole.settings.model')">
              <v-combobox
                class="v-input--md ai-settings-model"
                data-testid="ai-console-settings-model"
                density="compact"
                :disabled="saving"
                :error-messages="modelErrors"
                :hide-no-data="true"
                :hint="modelHint"
                item-title="title"
                item-value="value"
                :items="modelItems"
                :loading="modelsLoading"
                :model-value="values.model"
                :persistent-hint="modelHint !== ''"
                :placeholder="isFree ? (freeState?.default_model ?? '') : t('heading.aiConsole.settings.modelPlaceholder')"
                :return-object="false"
                :rules="isFree ? [] : [requiredRule(t('heading.aiConsole.settings.model'))]"
                variant="outlined"
                @update:model-value="setModel"
              >
                <template
                  v-if="listInput"
                  #append
                >
                  <AppButton
                    :aria-label="t('heading.aiConsole.settings.refreshModels')"
                    class="ai-settings-refresh"
                    data-testid="ai-console-settings-refresh-models"
                    :disabled="saving || modelsLoading"
                    kind="icon"
                    size="small"
                    :title="t('heading.aiConsole.settings.refreshModels')"
                    type="button"
                    @click="void loadModels(true)"
                  >
                    <v-icon
                      icon="$rotateRight"
                      :size="16"
                    />
                  </AppButton>
                </template>
              </v-combobox>
            </labeled-field>
          </v-col>

          <v-col
            v-if="!isFree"
            class="py-0"
            cols="12"
            sm="6"
          >
            <labeled-field :label="t('heading.aiConsole.settings.contextWindow')">
              <v-text-field
                v-model="values.contextWindow"
                class="v-input--md"
                data-testid="ai-console-settings-context-window"
                density="compact"
                :disabled="saving"
                :error-messages="fieldErrors.context_window"
                :hint="t('heading.aiConsole.settings.contextWindowHint')"
                inputmode="numeric"
                name="context_window"
                persistent-hint
                :placeholder="String(defaultWindow)"
                :rules="[windowCheck]"
                single-line
                variant="outlined"
                @update:model-value="clearError('context_window')"
              />
            </labeled-field>
          </v-col>

          <v-col
            v-if="!isFree"
            class="py-0"
            cols="12"
            sm="6"
          >
            <labeled-field :label="t('heading.aiConsole.settings.threshold')">
              <v-text-field
                v-model="values.threshold"
                class="v-input--md"
                data-testid="ai-console-settings-threshold"
                density="compact"
                :disabled="saving"
                :error-messages="fieldErrors.compaction_threshold"
                :hint="t('heading.aiConsole.settings.thresholdHint')"
                inputmode="numeric"
                name="compaction_threshold"
                persistent-hint
                :placeholder="String(defaultThreshold)"
                :rules="[thresholdCheck]"
                single-line
                suffix="%"
                variant="outlined"
                @update:model-value="clearError('compaction_threshold')"
              />
            </labeled-field>
          </v-col>

          <v-col
            v-if="!isFree"
            class="py-0"
            cols="12"
          >
            <labeled-field :label="t('heading.aiConsole.settings.compactionModel')">
              <v-combobox
                class="v-input--md"
                data-testid="ai-console-settings-compaction"
                density="compact"
                :disabled="saving"
                :error-messages="fieldErrors.compaction_model"
                :hide-no-data="true"
                :hint="t('heading.aiConsole.settings.compactionModelHint')"
                item-title="title"
                item-value="value"
                :items="modelItems"
                :model-value="values.compactionModel"
                persistent-hint
                :return-object="false"
                variant="outlined"
                @update:model-value="setCompactionModel"
              />
            </labeled-field>
          </v-col>
        </v-row>
      </settings-section>

      <settings-section
        :divider="false"
        :title="t('heading.aiConsole.settings.sections.vision')"
      >
        <AppSwitch
          v-model="values.vision"
          class="ai-settings-vision"
          data-testid="ai-console-settings-vision"
          :disabled="saving"
          kind="inset"
          :label="t('heading.aiConsole.settings.vision')"
        />

        <p class="ai-settings-vision-hint p-3 mb-0">
          {{ t('heading.aiConsole.settings.visionHint') }}
        </p>
      </settings-section>

      <!-- Server messages that belong to no field. -->
      <div
        v-if="messages.length > 0"
        class="pb-6"
      >
        <div
          v-for="(message, index) in messages"
          :key="index"
          class="settings-error text-error p-2 mb-1"
          data-testid="ai-console-settings-error"
        >
          {{ message }}
        </div>
      </div>
    </v-card-text>

    <v-card-actions class="d-flex justify-end ga-2">
      <AppButton
        data-testid="ai-console-settings-cancel"
        :disabled="saving || !changed"
        size="large"
        type="button"
        @click="cancel"
      >
        {{ t('button.cancel') }}
      </AppButton>

      <AppButton
        data-testid="ai-console-settings-save"
        :disabled="!changed || freeBlocked !== null"
        kind="primary"
        :loading="saving"
        size="large"
        type="submit"
      >
        {{ ` ${t('button.saveChanges')} ` }}
      </AppButton>
    </v-card-actions>

    <ai-console-remove-key-modal
      v-model="removeKeyOpen"
      :loading="removingKey"
      @confirm="removeKey"
    />
  </v-form>
</template>

<script lang="ts" setup>
  // Settings > AI Console: the console's language model (`PUT /ai-console/settings`), where the model may be set here (`can_configure`, a
  // single-user panel). Top to bottom in the order it is set up: the provider, its API key (empty keeps the saved one), its base URL
  // (required where the driver needs one, else an optional override behind a link), the model (listed from the provider as soon as the
  // fields above are filled, debounced; free text stays allowed), the context window and the compaction threshold (filled from a listed
  // model's context length), an optional compaction model and the screenshots switch. The free PanelAlpha AI (`panelalpha`, first where
  // the panel can be paired) takes no key, URL, window or compaction model: the Hub sets them. It asks to connect the panel while it is
  // not paired, for the terms once, offers the Hub's models (empty: its default) and shows the spend of the period. Saving an empty key
  // field keeps the saved key, so Remove key deletes it on its own request after a confirmation, also while the free PanelAlpha AI is
  // chosen (the own key stays saved for a switch back).
  import type { Translate } from '@/views/account/settings/settings-general'
  import type { ConsoleSettingsState, PanelAlphaAiUsage, ProviderModel } from '@/entities/ai-console/ai-console-settings.api'
  import { useTranslation } from 'i18next-vue'
  import { computed, nextTick, onBeforeUnmount, reactive, ref, useTemplateRef, watch } from 'vue'
  import {
    AI_CONSOLE_FIELDS,
    type AiConsoleForm,
    driverItems,
    driverName,
    fittedWindow,
    formatTokens,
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
    windowRule,
  } from '@/views/account/settings/ai-console/ai-console-settings'
  import AiConsoleRemoveKeyModal from '@/views/account/settings/ai-console/AiConsoleRemoveKeyModal.vue'
  import { saved } from '@/views/account/settings/settings-errors'
  import { getPanelAlphaAiUsage, listModels, removeConsoleKey, updateConsoleSettings } from '@/entities/ai-console/ai-console-settings.api'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import { splitSaveError } from '@/shared/api/save-error'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import AppSwitch from '@/shared/ui/buttons/AppSwitch.vue'
  import Checkbox from '@/shared/ui/form/Checkbox.vue'
  import LabeledField from '@/shared/ui/form/LabeledField.vue'
  import SettingsSelect from '@/shared/ui/form/SettingsSelect.vue'
  import SettingsSection from '@/shared/ui/settings-section/SettingsSection.vue'

  /** How long the fields above the model rest before the provider is asked for its models. */
  const LIST_DELAY = 600

  const props = defineProps<{
    state: ConsoleSettingsState
  }>()

  const emit = defineEmits<{
    saved: [state: ConsoleSettingsState]
    /** The free PanelAlpha AI asks to connect the panel: the PanelAlpha card is on the General tab. */
    connect: []
  }>()

  const { t: translate } = useTranslation()
  const t = translate as Translate
  const alerts = useAlertsStore()
  const formRef = useTemplateRef<{ validate: () => Promise<{ valid: boolean }>, resetValidation: () => void }>('form')

  const values = reactive<AiConsoleForm>(initialForm(props.state))
  const savedValues = ref<AiConsoleForm>(initialForm(props.state))
  const changed = computed(() => formChanged(values, savedValues.value))
  const saving = ref(false)
  const fieldErrors = ref<Record<string, string[]>>({})
  const messages = ref<string[]>([])
  // The optional URL of a driver that has its own address stays behind a link until asked for (or one is saved).
  const overrideOpen = ref(values.url.trim() !== '')

  const drivers = computed(() => driverItems(props.state.drivers))
  const isFree = computed(() => values.driver === PANELALPHA)
  const freeState = computed(() => props.state.panelalpha)
  const freeBlocked = computed(() => panelAlphaBlocked(values, props.state))
  const providerName = computed(() => driverName(values.driver))
  const needsUrl = computed(() => urlRequired(props.state, values.driver))
  const showUrl = computed(() => needsUrl.value || overrideOpen.value)
  const isKeyless = computed(() => keyless(props.state, values.driver))
  const keepsKey = computed(() => keepsSavedKey(props.state, values.driver))
  const keyHint = computed(() => {
    if (isKeyless.value) {
      return t('heading.aiConsole.settings.apiKeyOptional', { provider: providerName.value })
    }
    return keepsKey.value ? t('heading.aiConsole.settings.apiKeyStored') : ''
  })
  const hasSavedKey = computed(() => props.state.provider.has_saved_key === true)
  const removeKeyOpen = ref(false)
  const removingKey = ref(false)
  const defaultWindow = computed(() => props.state.compaction.context_window ?? 128_000)
  const defaultThreshold = computed(() => Math.round((props.state.compaction.threshold ?? 0.75) * 100))
  const windowCheck = windowRule(t)
  const thresholdCheck = thresholdRule(t)

  function requiredRule (field: string): (value: unknown) => true | string {
    return value => String(value ?? '').trim() !== '' || t('settings.validation.required', { field })
  }

  // A provider other than the saved one never gets the saved key: it needs its own.
  function keyRule (value: string | null | undefined): true | string {
    return isKeyless.value || keepsKey.value || String(value ?? '').trim() !== ''
      || t('settings.validation.required', { field: t('heading.aiConsole.settings.apiKey') })
  }

  function urlRule (value: string | null | undefined): true | string {
    const text = String(value ?? '').trim()
    if (text === '') {
      return !needsUrl.value || t('settings.validation.required', { field: t('heading.aiConsole.settings.url') })
    }
    return /^https?:\/\/\S+$/i.test(text) || t('heading.aiConsole.settings.urlInvalid')
  }

  // The model list: asked with what the form holds once the fields above the model are filled.
  const models = ref<ProviderModel[] | null>(null)
  const modelsLoading = ref(false)
  const modelsError = ref<string | null>(null)
  // Only the newest listing may write the list (the provider, the key or the URL may change while one runs).
  let listing = 0
  let timer: ReturnType<typeof setTimeout> | null = null

  const listInput = computed(() => modelListInput(values, props.state))
  const modelItems = computed(() => (isFree.value ? panelAlphaModels(props.state) : (models.value ?? [])).map(item => ({
    value: item.id,
    title: item.name && item.name !== item.id ? `${item.id} · ${item.name}` : item.id,
  })))
  const modelErrors = computed(() => [...(modelsError.value ? [modelsError.value] : []), ...(fieldErrors.value.model ?? [])])
  const modelHint = computed(() => {
    if (isFree.value) {
      const picked = panelAlphaModels(props.state).find(item => item.id === values.model.trim())
      return picked?.context_length
        ? t('heading.aiConsole.settings.modelContext', { tokens: formatTokens(picked.context_length) })
        : t('heading.aiConsole.settings.panelalpha.modelHint')
    }
    if (!listsModels(values.driver)) {
      return values.driver === '' ? '' : t('heading.aiConsole.settings.modelsDeployments', { provider: providerName.value })
    }
    if (!listInput.value) {
      return t('heading.aiConsole.settings.modelsWaiting')
    }
    if (modelsLoading.value) {
      return t('heading.aiConsole.settings.modelsLoading')
    }
    if (models.value === null || modelsError.value) {
      return ''
    }
    const picked = models.value.find(item => item.id === values.model.trim())
    if (picked?.context_length) {
      return t('heading.aiConsole.settings.modelContext', { tokens: formatTokens(picked.context_length) })
    }
    return t('heading.aiConsole.settings.modelsLoaded', { count: models.value.length })
  })

  async function loadModels (refresh = false): Promise<void> {
    cancelTimer()
    const input = listInput.value
    if (!input) {
      return
    }
    const read = ++listing
    modelsLoading.value = true
    modelsError.value = null
    try {
      const list = await listModels({ ...input, ...(refresh ? { refresh: true } : {}) })
      if (read === listing) {
        models.value = list
      }
    } catch (error) {
      if (read === listing) {
        models.value = null
        modelsError.value = getErrorMessage(error)
      }
    } finally {
      if (read === listing) {
        modelsLoading.value = false
      }
    }
  }

  function cancelTimer (): void {
    if (timer !== null) {
      clearTimeout(timer)
      timer = null
    }
  }

  // Another provider, key or address lists other models: the old list goes, and the new one is asked for once the fields rest.
  watch(() => JSON.stringify(listInput.value), () => {
    listing += 1
    cancelTimer()
    models.value = null
    modelsError.value = null
    modelsLoading.value = false
    if (listInput.value) {
      timer = setTimeout(() => void loadModels(), LIST_DELAY)
    }
  }, { immediate: true })

  // Another provider: the saved provider's URL and model do not carry over to it (back on the saved one, they return); what was typed
  // stays. The override goes back behind its link unless one is there.
  watch(() => values.driver, (driver, before) => {
    const saved = savedValues.value
    const untouched = (field: 'url' | 'model') => values[field].trim() === (before === saved.driver ? saved[field] : '').trim()
    for (const field of ['url', 'model'] as const) {
      if (untouched(field)) {
        values[field] = driver === saved.driver ? saved[field] : ''
      }
    }
    overrideOpen.value = values.url.trim() !== ''
    // The fields it emptied are not errors yet: Save checks them.
    void nextTick(() => formRef.value?.resetValidation())
  })

  /** The combobox answers `null` when it is cleared. */
  function setModel (value: unknown): void {
    values.model = typeof value === 'string' ? value : ''
    clearError('model')
    // A listed model with a known context length fills the context window.
    const picked = models.value?.find(item => item.id === values.model.trim())
    if (picked?.context_length) {
      values.contextWindow = String(fittedWindow(picked.context_length))
    }
  }

  // The free PanelAlpha AI's spend, once the panel holds its key (the Hub's answer; nothing is shown when it does not answer).
  const usage = ref<PanelAlphaAiUsage | null>(null)
  async function loadUsage (): Promise<void> {
    usage.value = null
    if (!isFree.value || !freeState.value?.has_key) {
      return
    }
    try {
      usage.value = await getPanelAlphaAiUsage()
    } catch {
      usage.value = null
    }
  }
  watch(() => [isFree.value, freeState.value?.has_key], () => void loadUsage(), { immediate: true })

  function setCompactionModel (value: unknown): void {
    values.compactionModel = typeof value === 'string' ? value : ''
    clearError('compaction_model')
  }

  function clearError (key: string): void {
    if (fieldErrors.value[key]) {
      const { [key]: _removed, ...rest } = fieldErrors.value
      fieldErrors.value = rest
    }
  }

  function reset (state: ConsoleSettingsState): void {
    Object.assign(values, initialForm(state))
    savedValues.value = initialForm(state)
    overrideOpen.value = values.url.trim() !== ''
    fieldErrors.value = {}
    messages.value = []
    formRef.value?.resetValidation()
  }

  function cancel (): void {
    reset(props.state)
  }

  async function save (): Promise<void> {
    if (saving.value || !changed.value) {
      return
    }
    if (formRef.value && !(await formRef.value.validate()).valid) {
      return
    }
    fieldErrors.value = {}
    messages.value = []
    saving.value = true
    try {
      const state = await updateConsoleSettings(settingsPayload(values))
      reset(state)
      saved(t)
      emit('saved', state)
    } catch (error) {
      const failure = splitSaveError(error, AI_CONSOLE_FIELDS)
      if (failure) {
        fieldErrors.value = failure.fields
        messages.value = failure.messages
      } else {
        alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
      }
    } finally {
      saving.value = false
    }
  }

  /** The answer is the whole state: the form starts again from it, as after a save. */
  async function removeKey (): Promise<void> {
    if (removingKey.value) {
      return
    }
    removingKey.value = true
    try {
      const state = await removeConsoleKey()
      reset(state)
      alerts.addAlert({ success: true, successMessage: t('heading.aiConsole.settings.removeKey.removed') })
      emit('saved', state)
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      removeKeyOpen.value = false
      removingKey.value = false
    }
  }

  onBeforeUnmount(cancelTimer)
</script>

<style lang="scss" scoped>
.ai-settings-vision-hint,
.ai-settings-hint {
  color: var(--v-gray-darken1);
}

.v-card-actions {
  border-top: 1px solid var(--v-gray-lighten5);
}
</style>
