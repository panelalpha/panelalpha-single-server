<template>
  <app-dialog
    :model-value="true"
    overlay
    scroll-lock="mobile"
    transition="custom-dialog-transition"
    @close="onClose"
  >
    <basic-modal
      :buttons="buttons"
      custom-class="fm-permissions"
      data-testid="fm-permissions"
      :submitting="submitting"
      :title="t('heading.hosting.fileManager.permissions.title')"
      @button-click="onButtonClick"
      @modal-close="onClose"
    >
      <template #custom>
        <FmModalFileName :name="item.basename" />

        <v-text-field
          ref="field"
          v-model="mode"
          autofocus
          class="v-input--md"
          data-testid="fm-permissions-mode"
          density="compact"
          :disabled="submitting"
          :error-messages="errorMessages"
          :hint="t('message.fileManager.permissions.hint')"
          :label="t('message.fileManager.permissions.fieldMode')"
          persistent-hint
          variant="outlined"
        />
      </template>
    </basic-modal>
  </app-dialog>
</template>

<script lang="ts" setup>
  // Opened from the context menu for one item. The field starts with the current mode (read with `files/stat`; a failed read leaves it empty).
  // The modal closes only after a success; a failure keeps it open with the alert.
  import type { FmDirectory, FmFile } from '@/views/hosting/file-manager/file-manager.types'
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import { useTranslation } from 'i18next-vue'
  import { computed, nextTick, onMounted, ref, useTemplateRef } from 'vue'
  import { changeMode, fileMode } from '@/views/hosting/file-manager/file-manager.api'
  import { isValidMode } from '@/views/hosting/file-manager/fm-permissions'
  import FmModalFileName from '@/views/hosting/file-manager/modals/FmModalFileName.vue'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'

  const props = defineProps<{
    item: FmDirectory | FmFile
    accountId: number
  }>()

  const emit = defineEmits<{
    close: []
  }>()

  const { t } = useTranslation()

  const field = useTemplateRef<{ focus: () => void }>('field')
  const mode = ref('')
  const submitting = ref(false)

  onMounted(() => {
    void nextTick(() => field.value?.focus())
    void loadMode()
  })

  /** Fills the field with the current mode, unless the user has typed already. */
  async function loadMode (): Promise<void> {
    try {
      const current = await fileMode(props.accountId, props.item.path)
      if (current !== null && mode.value === '') {
        mode.value = current
      }
    } catch {
      // The field stays empty: the user can still type a mode.
    }
  }

  const valid = computed(() => isValidMode(mode.value))
  const errorMessages = computed(() => (mode.value !== '' && !valid.value ? [t('message.fileManager.permissions.invalid')] : []))

  const buttons = computed<ModalButton[]>(() => [
    { id: 'submit', label: t('button.submit'), color: 'primary', disabled: !valid.value },
    { id: 'cancel', label: t('button.cancel'), color: 'normal', type: 'cancel' },
  ])

  function onClose (): void {
    if (!submitting.value) {
      emit('close')
    }
  }

  function onButtonClick (id: string): void {
    if (id === 'submit') {
      void submit()
    } else if (id === 'cancel') {
      onClose()
    }
  }

  async function submit (): Promise<void> {
    if (!valid.value || submitting.value) {
      return
    }
    submitting.value = true
    try {
      await changeMode(props.accountId, props.item.path, mode.value.trim())
      useAlertsStore().addAlert({ success: true, successMessage: t('message.fileManager.permissions.success') })
      emit('close')
    } catch (error) {
      useAlertsStore().addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      submitting.value = false
    }
  }
</script>

<style lang="scss" scoped>
.fm-permissions {
  width: 560px;
  max-width: 100%;
}

.fm-permissions :deep(.fm-modal-file-name) {
  margin-bottom: 12px;
}
</style>
