<template>
  <basic-modal
    ref="modalRef"
    :buttons="buttons"
    class="card-width-560"
    :close-visible="!submitting"
    data-testid="env-confirm-identity"
    icon="$lockoutline"
    :message="message"
    :submitting="submitting"
    :title="t(`${T}.confirmIdentity.title`, { defaultValue: 'Confirm It Is You' })"
    @button-click="onButton"
    @modal-close="close"
  >
    <template #default>
      <div
        v-if="method === 'code'"
        data-testid="env-confirm-identity-code"
      >
        <otp-code-input
          ref="otpRef"
          v-model="secret"
          :aria-label="t(`${T}.confirmIdentity.codeLabel`, { defaultValue: 'Authentication Code' })"
          :disabled="submitting"
          :error-message="errorText"
          @complete="submit"
        />
      </div>

      <basic-modal-field
        v-else
        data-testid="env-confirm-identity-password"
        :field="field"
        :last="true"
        :model-value="secret"
        @update:model-value="secret = String($event ?? '')"
      />
    </template>
  </basic-modal>
</template>

<script lang="ts" setup>
  // What an env value needs before it is shown or changed: the authenticator code with two-factor authentication on (six cells, sent by
  // itself after the 6th digit), or the password.
  // The caller whose request answered 423 opens it and sends the request again on `confirmed`. A refused code or password is shown
  // under its input, not as a toast.
  import type { EnvConfirmMethod } from './env-file.api'
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import type { ModalPasswordField } from '@/shared/ui/modal/basic-modal.types'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref, useTemplateRef, watch } from 'vue'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import OtpCodeInput from '@/shared/ui/form/OtpCodeInput.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'
  import BasicModalField from '@/shared/ui/modal/BasicModalField.vue'
  import { confirmEnvFile } from './env-file.api'

  const props = defineProps<{
    hostingId: number
    instanceId: number | string
    method: EnvConfirmMethod
  }>()

  const emit = defineEmits<{
    'confirmed': []
    'modal-close': []
  }>()

  const { t } = useTranslation()
  const T = 'heading.instance.advanced.envFile'
  const alerts = useAlertsStore()

  const secret = ref('')
  const submitting = ref(false)
  const errorText = ref('')
  const modalInstance = useTemplateRef<{ validate: () => Promise<{ valid: boolean }> }>('modalRef')
  const otp = useTemplateRef<{ clear: () => Promise<void> }>('otpRef')

  // Typing again takes the refusal away.
  watch(secret, () => {
    errorText.value = ''
  })

  const message = computed(() => {
    if (props.method === 'code') {
      return t(`${T}.confirmIdentity.code`, { defaultValue: 'Enter the code from your authenticator app to see or change the values of environment variables.' })
    }
    return t(`${T}.confirmIdentity.password`, { defaultValue: 'Enter your password to see or change the values of environment variables.' })
  })

  const field = computed<ModalPasswordField>(() => {
    const label = t('form.label.password')
    return {
      type: 'password',
      name: 'password',
      label,
      rules: [(value: unknown) => !!value || t('form.validation.required', { field: label })],
      errorMessages: errorText.value ? [errorText.value] : undefined,
    }
  })

  const buttons = computed<ModalButton[]>(() => {
    const cancel: ModalButton = { id: 'cancel', label: t('button.cancel'), color: 'normal', type: 'cancel', testId: 'env-confirm-identity-cancel' }
    return [
      {
        id: 'confirm',
        label: t('button.confirm'),
        color: 'primary',
        testId: 'env-confirm-identity-submit',
        loading: submitting.value,
        disabled: props.method === 'code' && !/^\d{6}$/.test(secret.value),
      },
      cancel,
    ]
  })

  function close (): void {
    if (!submitting.value) {
      emit('modal-close')
    }
  }

  /** The first message the backend gives for a field of a 422. */
  function fieldError (error: unknown, name: string): string | null {
    const errors = (error as { response?: { data?: { errors?: Record<string, unknown> } } }).response?.data?.errors
    const first = Array.isArray(errors?.[name]) ? errors[name][0] : null
    return typeof first === 'string' && first !== '' ? first : null
  }

  async function onButton (id: string): Promise<void> {
    if (id === 'confirm') {
      await submit()
    } else {
      close()
    }
  }

  async function submit (): Promise<void> {
    // Once at a time: the 6th digit and the Confirm button must not send the same code twice (an accepted code is refused again).
    if (submitting.value) {
      return
    }
    const code = props.method === 'code'
    if (code) {
      if (!/^\d{6}$/.test(secret.value)) {
        return
      }
    } else if ((await modalInstance.value?.validate())?.valid !== true) {
      return
    }
    let refusal: string | null = null
    submitting.value = true
    try {
      await confirmEnvFile(props.hostingId, props.instanceId, code ? 'code' : 'password', secret.value)
      emit('confirmed')
    } catch (error) {
      refusal = refused(error, code ? 'code' : 'password')
    } finally {
      submitting.value = false
    }
    if (refusal === null) {
      return
    }
    // After `submitting` is false: the cells are disabled while the code is sent, and a disabled input cannot take the focus.
    // The text comes last: emptying the cells is a change of the secret, which takes the error away.
    if (code) {
      await otp.value?.clear()
    }
    errorText.value = refusal
  }

  /**
   * A wrong code or password (422) and too many tries (429) show under the input; anything else is a toast.
   * Returns the text to show under the input, or null when it went to a toast.
   */
  function refused (error: unknown, name: 'code' | 'password'): string | null {
    const status = (error as { response?: { status?: unknown } } | null)?.response?.status
    let text: string | null = null
    if (status === 429) {
      text = t(`${T}.confirmIdentity.tooManyAttempts`, { defaultValue: 'Too many tries. Wait a minute and try again.' })
    } else if (status === 422) {
      text = fieldError(error, name)
    }
    if (text === null) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
      return null
    }
    return text
  }
</script>
