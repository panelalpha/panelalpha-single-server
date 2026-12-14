<template>
  <AppDialog
    v-model="open"
    :overlay="!saving"
    :persistent="saving"
    scroll-lock="mobile"
    transition="custom-dialog-transition"
  >
    <basic-modal
      ref="modalRef"
      :buttons="buttons"
      class="backup-key-import-modal card-width-560"
      data-testid="backup-key-import-modal"
      icon="$lockoutline"
      :submitting="saving"
      :title="c('settings.backupKey.importModal.title')"
      @button-click="onButton"
      @modal-close="close"
    >
      <template #custom>
        <p class="p-2">
          {{ c('settings.backupKey.importModal.about') }}
        </p>
      </template>

      <basic-modal-field
        data-testid="backup-key-import-text"
        :field="field"
        :model-value="text"
        @update:model-value="onText"
      />

      <div class="last-child pb-4">
        <input
          ref="fileInput"
          accept=".json,application/json"
          class="d-none"
          data-testid="backup-key-import-file"
          type="file"
          @change="onFile"
        >

        <AppButton
          data-testid="backup-key-import-choose"
          :disabled="saving"
          kind="field"
          type="button"
          @click="fileInput?.click()"
        >
          {{ c('settings.backupKey.importModal.chooseFile') }}
        </AppButton>

        <div
          v-if="error"
          class="text-error p-2 mt-4"
          data-testid="backup-key-import-error"
        >
          {{ error }}
        </div>
      </div>
    </basic-modal>
  </AppDialog>
</template>

<script lang="ts" setup>
  import type { BackupKeyStatus } from './backup-key.api'
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import type { ModalTextareaField } from '@/shared/ui/modal/basic-modal.types'
  // Brings a key back into the panel: the pasted key or the whole text of a recovery file (a chosen file is read into the field, in the
  // browser). The text is a key, so it lives only here and is dropped when the dialog closes.
  import { useTranslation } from 'i18next-vue'
  import { computed, ref, useTemplateRef, watch } from 'vue'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'
  import BasicModalField from '@/shared/ui/modal/BasicModalField.vue'
  import { importedServerText, importedText } from './backup-key'
  import { backupKeyText } from './backup-key-copy'
  import { importBackupKey } from './backup-key.api'

  const emit = defineEmits<{
    imported: [status: BackupKeyStatus]
  }>()

  const open = defineModel<boolean>({ default: false })

  const { t } = useTranslation()
  const c = backupKeyText(t)
  const alerts = useAlertsStore()

  // A recovery file of 16 keys is a few kilobytes; anything far larger is not one.
  const MAX_FILE_BYTES = 256 * 1024

  const text = ref('')
  const saving = ref(false)
  const error = ref('')
  const modalInstance = useTemplateRef<{ validate: () => Promise<{ valid: boolean }> }>('modalRef')
  const fileInput = useTemplateRef<HTMLInputElement>('fileInput')

  const field = computed<ModalTextareaField>(() => ({
    type: 'textarea',
    name: 'key',
    label: c('settings.backupKey.importModal.field'),
    rules: [value => !!String(value ?? '').trim() || c('settings.backupKey.importModal.required')],
  }))

  const buttons = computed<ModalButton[]>(() => [
    { id: 'confirm', label: c('settings.backupKey.importModal.confirm'), color: 'primary', testId: 'backup-key-import-confirm', disabled: saving.value },
    { id: 'cancel', label: t('button.cancel'), color: 'normal', type: 'cancel', testId: 'backup-key-import-cancel', disabled: saving.value },
  ])

  function onText (value: unknown): void {
    text.value = String(value ?? '')
    error.value = ''
  }

  async function onFile (event: Event): Promise<void> {
    const input = event.target as HTMLInputElement
    const chosen = input.files?.[0]
    // The same file can be chosen again.
    input.value = ''
    if (!chosen) {
      return
    }
    error.value = ''
    try {
      if (chosen.size > MAX_FILE_BYTES) {
        throw new Error('too large')
      }
      text.value = await chosen.text()
    } catch {
      error.value = c('settings.backupKey.importModal.fileUnreadable')
    }
  }

  function onButton (id: string): void {
    if (id === 'confirm') {
      void submit()
      return
    }
    close()
  }

  function close (): void {
    if (!saving.value) {
      open.value = false
    }
  }

  watch(open, () => {
    text.value = ''
    saving.value = false
    error.value = ''
  }, { immediate: true })

  async function submit (): Promise<void> {
    if (saving.value) {
      return
    }
    if ((await modalInstance.value?.validate())?.valid !== true) {
      return
    }
    error.value = ''
    saving.value = true
    try {
      const { status, imported } = await importBackupKey(text.value.trim())
      const server = importedServerText(imported)
      const what = c(importedText(imported), { fingerprint: imported.fingerprint })
      alerts.addAlert({ success: true, successMessage: server ? `${what} ${c(server)}` : what })
      emit('imported', status)
      saving.value = false
      open.value = false
    } catch (error_) {
      error.value = getErrorMessage(error_)
      saving.value = false
    }
  }
</script>
