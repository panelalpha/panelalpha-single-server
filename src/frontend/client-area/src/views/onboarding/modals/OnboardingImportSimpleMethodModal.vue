<template>
  <OnboardingDialog
    data-testid="onboarding-import-simple-modal"
    :model-value="isOpen"
  >
    <OnboardingCard
      v-if="isOpen"
      :close-disabled="loading"
      @close="closeModal"
    >
      <v-card-text class="px-8 pt-8">
        <div class="mb-8 d-flex align-start">
          <div class="d-flex flex-column">
            <span class="font-weight-light p-1 base--text">
              {{ t('heading.onboarding.import.url.title') }}
            </span>

            <h4>{{ t('heading.onboarding.import.url.subtitle') }}</h4>
          </div>
        </div>

        <v-scale-transition>
          <AppMessage
            v-if="formError && !connectionTestLoading"
            class="mb-4"
            variant="error"
          >
            <b>
              <i18next :translation="t('message.alert.failed')">
                <template #message>
                  <span class="font-weight-medium">{{ formError }}</span>
                </template>
              </i18next>
            </b>
          </AppMessage>

          <AppMessage
            v-if="formWarning && !connectionTestLoading"
            class="mb-4"
            variant="warning"
          >
            <b>
              <i18next :translation="t('message.alert.warning')">
                <template #message>
                  <span class="font-weight-medium">{{ formWarning }}</span>
                </template>
              </i18next>
            </b>
          </AppMessage>
        </v-scale-transition>

        <v-form
          ref="form"
          @submit.prevent="handleContinueButtonClick"
        >
          <!-- The old site's WordPress admin login: the only import method. The Engine installs PanelAlpha Migrator there itself. -->
          <div
            class="simple-import-login pa-6"
            data-testid="import-admin-login"
          >
            <div class="h6 text--heading font-weight-bold mb-4">
              {{ t('heading.onboarding.simpleImportMethod.adminLoginDetails.title') }}
            </div>

            <div class="body-1 text-gray-darken-2 font-weight-light mb-4">
              <div class="mb-2">
                {{ t('heading.onboarding.simpleImportMethod.adminLoginDetails.description') }}
              </div>

              <div>
                <span class="font-weight-600 me-1">{{ t('heading.onboarding.simpleImportMethod.adminLoginDetails.please_note') }}:</span>
                <span>{{ t('heading.onboarding.simpleImportMethod.adminLoginDetails.note') }}</span>
              </div>
            </div>

            <label class="base--text p-3">
              {{ t('form.label.url') }}
            </label>

            <validated-text-field
              v-model="loginUrl"
              class="mt-1 mb-3"
              hide-details
              placeholder="https://example.com/wp-login.php"
              :rules="urlRules"
              validate-on="blur"
              variant="outlined"
              @blur="normalizeLoginUrlOnBlur"
              @keydown.enter.prevent="handleContinueButtonClick"
            />

            <label class="base--text p-3">
              {{ t('form.label.username') }}
            </label>

            <validated-text-field
              v-model="username"
              class="mt-1 mb-3"
              hide-details
              placeholder="admin"
              :rules="usernameRules"
              validate-on="blur"
              variant="outlined"
              @keydown.enter.prevent="handleContinueButtonClick"
            />

            <label class="base--text p-3">
              {{ t('form.label.password') }}
            </label>

            <validated-text-field
              v-model="password"
              class="mt-1"
              hide-details
              :rules="passwordRules"
              type="password"
              validate-on="blur"
              variant="outlined"
              @keydown.enter.prevent="handleContinueButtonClick"
            />
          </div>
        </v-form>
      </v-card-text>

      <OnboardingStepFooter
        :back-disabled="loading"
        :back-label="t('button.cancel')"
        :loading="loading || connectionTestLoading"
        :max-steps="maxSteps"
        :next-label="t('button.continue')"
        :step="maxSteps"
        @back="closeModal"
        @next="handleContinueButtonClick"
      />
    </OnboardingCard>
  </OnboardingDialog>
</template>

<script lang="ts" setup>
  // The request body, the login url and the outcome rules are in `import-simple.ts` and `import-connection.ts`. The old site's
  // wp-admin login is the only method: the Engine installs PanelAlpha Migrator there itself, so there is no manual plugin panel.
  // The dead demo branch is not ported.
  import { useTranslation } from 'i18next-vue'
  import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
  import { connectionFailureMessage, pluginOutcome } from '@/views/onboarding/import-connection'
  import { buildPluginTestBody, handOnDetails, initialLoginUrl, normalizeLoginUrl } from '@/views/onboarding/import-simple'
  import { testWordpressConnection, type WordpressConnectionResult } from '@/views/onboarding/onboarding.api'
  import OnboardingDialog from '@/views/onboarding/ui/OnboardingDialog.vue'
  import OnboardingStepFooter from '@/views/onboarding/ui/OnboardingStepFooter.vue'
  import { getErrorMessage } from '@/shared/api/error-message'
  import { useFormRules } from '@/shared/ui/form/use-form-rules'
  import ValidatedTextField from '@/shared/ui/form/ValidatedTextField.vue'
  import AppMessage from '@/shared/ui/message/AppMessage.vue'
  import OnboardingCard from '@/shared/ui/modal/OnboardingCard.vue'

  const props = withDefaults(defineProps<{
    isOpen: boolean
    /** The flow's `submitting`. The cancel and continue buttons show it, and the modal cannot close meanwhile. */
    loading?: boolean
    /** The step count of the import flow. */
    maxSteps?: number
    /** The WordPress url the URL step kept. */
    importUrl?: string | null
    /** The optional server ip the URL step kept. */
    importIp?: string | null
    /** The service the import runs on. */
    serviceId?: number | string | null
  }>(), {
    loading: false,
    maxSteps: 0,
    importUrl: null,
    importIp: null,
    serviceId: null,
  })

  const emit = defineEmits<{
    'remove-modal': []
    /** The connection test succeeded: the import details the import step (later phase) reads. */
    'import-instance': [details: Record<string, unknown>]
  }>()

  const { t } = useTranslation()
  const { urlRules, usernameRules, passwordRules } = useFormRules()

  const form = ref<{ validate: () => Promise<{ valid: boolean }> } | null>(null)
  const loginUrl = ref('')
  const username = ref('')
  const password = ref('')
  const formError = ref('')
  const formWarning = ref('')
  const connectionTestLoading = ref(false)

  /** The form starts again on every open and close. */
  function resetData (): void {
    loginUrl.value = ''
    username.value = ''
    password.value = ''
    formError.value = ''
    formWarning.value = ''
    connectionTestLoading.value = false
  }

  // Reset on every change, and the login url starts from the site url on open.
  watch(() => props.isOpen, open => {
    resetData()
    if (open) {
      loginUrl.value = initialLoginUrl(props.importUrl)
    }
  })

  function closeModal (): void {
    if (!props.loading) {
      emit('remove-modal')
    }
  }

  /** Normalizes the protocol on the login url's blur. */
  function normalizeLoginUrlOnBlur (): void {
    loginUrl.value = normalizeLoginUrl(loginUrl.value)
  }

  /**
   * The error and the warning are shown inline, a success hands the import details on. An older panel's `connection_error`
   * (it meant "switch to the manual plugin", which is gone) is an error like the others.
   */
  function applyConnectionResult (result: WordpressConnectionResult): void {
    switch (pluginOutcome(result)) {
      case 'error':
      case 'connection_error': {
        formError.value = connectionFailureMessage(result, t('notification.connectionFailed'), t)
        return
      }
      case 'warning': {
        formWarning.value = connectionFailureMessage(result, t('notification.connectionFailed'), t)
        return
      }
      case 'success': {
        emit('import-instance', handOnDetails(result, password.value))
        return
      }
      default: {
        formError.value = t('notification.connectionFailed')
      }
    }
  }

  async function handleContinueButtonClick (): Promise<void> {
    if (props.loading || connectionTestLoading.value) {
      return
    }

    formError.value = ''
    formWarning.value = ''

    const { valid } = (await form.value?.validate()) ?? { valid: true }
    // An invalid form with an empty required field.
    if (!valid && (loginUrl.value === '' || username.value === '' || password.value === '')) {
      formError.value = t('notification.emptyFields')
      return
    }

    connectionTestLoading.value = true
    try {
      const result = await testWordpressConnection(buildPluginTestBody(
        {
          importUrl: props.importUrl,
          importIp: props.importIp,
          loginUrl: loginUrl.value,
          username: username.value,
          password: password.value,
        },
        props.serviceId ?? '',
      ))
      applyConnectionResult(result)
    } catch (error) {
      formError.value = getErrorMessage(error)
    } finally {
      connectionTestLoading.value = false
    }
  }

  /** Leaving while the import runs asks first. The message is read at the event, so a language change applies. */
  function handleBeforeUnload (event: BeforeUnloadEvent): string | undefined {
    if (!props.loading) {
      return undefined
    }
    const message = t('heading.onboarding.simpleImportMethod.importInProgress')
    event.returnValue = message
    return message
  }

  onMounted(() => {
    window.addEventListener('beforeunload', handleBeforeUnload)
  })

  onBeforeUnmount(() => {
    window.removeEventListener('beforeunload', handleBeforeUnload)
  })
</script>

<style lang="scss" scoped>
  // The one method keeps the bordered box the selected method row had (the V2 panel's active border).
  .simple-import-login {
    border: 1px solid var(--v-primary-base);
    border-radius: 4px;
  }
</style>
