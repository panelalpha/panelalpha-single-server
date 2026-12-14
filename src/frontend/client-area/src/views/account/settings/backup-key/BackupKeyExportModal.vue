<template>
  <AppDialog
    v-model="open"
    overlay
    scroll-lock="mobile"
    transition="custom-dialog-transition"
  >
    <!-- The export answered 423: the same password confirmation as a project's secrets, then the export again. -->
    <password-confirm-modal
      v-if="step === 'password'"
      @confirmed="load()"
      @modal-close="open = false"
    />

    <!-- The owner has two-factor authentication: the export answered 422 on `code`, so the authenticator's code is asked for. -->
    <basic-modal
      v-else-if="step === 'code'"
      :buttons="codeButtons"
      class="backup-key-export-modal card-width-560"
      data-testid="backup-key-export-code-modal"
      icon="$lockoutline"
      :title="c('settings.backupKey.exportModal.title')"
      @button-click="onCodeButton"
      @modal-close="open = false"
    >
      <template #custom>
        <div class="pb-4">
          <p class="p-2">
            {{ c('settings.backupKey.exportModal.codeAbout') }}
          </p>

          <labeled-field :label="c('settings.backupKey.exportModal.code')">
            <v-text-field
              v-model="code"
              autocomplete="one-time-code"
              class="v-input--md"
              data-testid="backup-key-export-code"
              density="compact"
              :disabled="sending"
              :error-messages="codeError ? [codeError] : []"
              hide-details="auto"
              inputmode="numeric"
              type="text"
              variant="outlined"
              @keydown.enter.prevent="sendCode"
            />
          </labeled-field>
        </div>
      </template>
    </basic-modal>

    <basic-modal
      v-else
      :buttons="buttons"
      class="backup-key-export-modal card-width-560"
      data-testid="backup-key-export-modal"
      icon="$lockoutline"
      :title="c('settings.backupKey.exportModal.title')"
      @button-click="open = false"
      @modal-close="open = false"
    >
      <template #custom>
        <div
          v-if="!file"
          class="pb-4"
          data-testid="backup-key-export-loading"
        >
          <v-skeleton-loader type="text@3" />
        </div>

        <div
          v-else
          class="pb-4"
        >
          <p class="p-2">
            {{ c('settings.backupKey.exportModal.about') }}
          </p>

          <labeled-field :label="c('settings.backupKey.fingerprint')">
            <div class="well well--gray py-2 px-4 d-flex align-center mb-4">
              <span
                class="backup-key-mono flex-grow-1"
                data-testid="backup-key-export-fingerprint"
              >{{ file.current.fingerprint }}</span>
            </div>
          </labeled-field>

          <labeled-field :label="c('settings.backupKey.exportModal.key')">
            <div class="well well--gray py-2 px-4 d-flex align-center mb-4">
              <span
                class="backup-key-mono flex-grow-1"
                data-testid="backup-key-export-key"
              >{{ shown ? file.current.key : MASK }}</span>

              <AppButton
                class="ml-2 flex-shrink-0"
                data-testid="backup-key-export-toggle"
                kind="link"
                size="small"
                type="button"
                @click="shown = !shown"
              >
                {{ c(shown ? 'settings.backupKey.exportModal.hide' : 'settings.backupKey.exportModal.show') }}
              </AppButton>

              <copy-text-button
                :aria-label="c('settings.backupKey.exportModal.copy')"
                class="flex-shrink-0"
                color="gray"
                data-testid="backup-key-export-copy"
                size="16"
                :text="file.current.key"
              />
            </div>
          </labeled-field>

          <p
            v-if="file.earlier.length > 0"
            class="p-3 text--gray-darken1"
            data-testid="backup-key-export-earlier"
          >
            {{ count('settings.backupKey.exportModal.earlier', file.earlier.length) }}
          </p>

          <AppButton
            block
            data-testid="backup-key-export-download"
            kind="primary"
            size="large"
            type="button"
            @click="download"
          >
            {{ c('settings.backupKey.exportModal.download') }}
          </AppButton>
        </div>
      </template>
    </basic-modal>
  </AppDialog>
</template>

<script lang="ts" setup>
  import type { BackupKeyRecoveryFile } from './backup-key.api'
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  // The recovery file: the one answer of the panel that holds the key. It is asked for when the dialog opens, behind the password
  // confirmation of the session (423, as a project's secrets) and, for an owner with two-factor authentication, the authenticator's code
  // (422 on `code`), lives only in this component and is dropped when the dialog closes.
  import { useTranslation } from 'i18next-vue'
  import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue'
  import PasswordConfirmModal from '@/entities/project/ui/secrets/PasswordConfirmModal.vue'
  import { apiErrorStatus } from '@/entities/project/ui/secrets/secret.api'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import CopyTextButton from '@/shared/ui/buttons/CopyTextButton.vue'
  import LabeledField from '@/shared/ui/form/LabeledField.vue'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'
  import { saveRecoveryFile } from './backup-key'
  import { backupKeyCount, backupKeyText } from './backup-key-copy'
  import { exportBackupKey, exportCodeRefusal } from './backup-key.api'

  const emit = defineEmits<{
    /** The recovery file arrived: the panel has recorded the export. */
    exported: []
  }>()

  const open = defineModel<boolean>({ default: false })

  const { t } = useTranslation()
  const c = backupKeyText(t)
  const count = backupKeyCount(t)
  const alerts = useAlertsStore()

  const MASK = '••••••••••••••••••••••••'

  const step = ref<'key' | 'password' | 'code'>('key')
  // The authenticator's code of an owner with two-factor authentication, and why the last one was refused.
  const code = ref('')
  const codeError = ref('')
  const sending = ref(false)
  const file = shallowRef<BackupKeyRecoveryFile | null>(null)
  const shown = ref(false)
  // A dialog closed and opened again while its export is on the way takes only the answer of its own request.
  let request = 0

  const buttons = computed<ModalButton[]>(() => [
    { id: 'close', label: t('button.close'), color: 'normal', type: 'cancel', testId: 'backup-key-export-close' },
  ])

  const codeButtons = computed<ModalButton[]>(() => [
    { id: 'export', label: c('settings.backupKey.exportModal.codeSubmit'), color: 'primary', testId: 'backup-key-export-code-submit', disabled: sending.value || code.value.trim() === '' },
    { id: 'cancel', label: t('button.cancel'), color: 'normal', type: 'cancel', testId: 'backup-key-export-code-cancel', disabled: sending.value },
  ])

  function forget (): void {
    request += 1
    file.value = null
    shown.value = false
    step.value = 'key'
    code.value = ''
    codeError.value = ''
    sending.value = false
  }

  /**
   * A 423 asks for the password first; the confirmation then calls `load` again. A 422 on `code` asks for the authenticator's code: the
   * first time without an error (none was sent), after a sent code with the server's refusal.
   */
  async function load (sent?: string): Promise<void> {
    const mine = ++request
    if (sent === undefined) {
      step.value = 'key'
    }
    file.value = null
    try {
      const data = await exportBackupKey(sent)
      if (mine === request) {
        file.value = data
        code.value = ''
        step.value = 'key'
        emit('exported')
      }
    } catch (error) {
      if (mine !== request) {
        return
      }
      if (apiErrorStatus(error) === 423) {
        step.value = 'password'
        return
      }
      const refused = exportCodeRefusal(error)
      if (refused !== null) {
        codeError.value = sent === undefined ? '' : refused
        code.value = ''
        step.value = 'code'
        return
      }
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
      open.value = false
    } finally {
      if (mine === request) {
        sending.value = false
      }
    }
  }

  function sendCode (): void {
    const typed = code.value.trim()
    if (sending.value || typed === '') {
      return
    }
    sending.value = true
    codeError.value = ''
    void load(typed)
  }

  function onCodeButton (id: string): void {
    if (id === 'export') {
      sendCode()
      return
    }
    open.value = false
  }

  function download (): void {
    if (file.value) {
      saveRecoveryFile(file.value)
    }
  }

  watch(open, isOpen => {
    forget()
    if (isOpen) {
      void load()
    }
  }, { immediate: true })

  onBeforeUnmount(forget)
</script>

<style lang="scss" scoped>
.backup-key-mono {
  min-width: 0;
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, 'Liberation Mono', monospace;
  word-break: break-all;
}
</style>
