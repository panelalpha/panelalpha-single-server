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
      custom-class="fm-new-item"
      :data-testid="copy.testid"
      :submitting="submitting"
      :title="t(copy.title)"
      @button-click="onButtonClick"
      @modal-close="onClose"
    >
      <template #custom>
        <v-text-field
          ref="field"
          v-model="name"
          autofocus
          class="v-input--md"
          :data-testid="`${copy.testid}-name`"
          density="compact"
          :disabled="submitting"
          :error-messages="fieldErrors"
          :label="t(copy.fieldName)"
          variant="outlined"
        />
      </template>
    </basic-modal>
  </app-dialog>
</template>

<script lang="ts" setup>
  // The New file and New folder dialogs. The name is checked against the items of the same kind in the open folder (basenames are
  // compared). An empty name or an existing one disables Submit; the existing one also shows the feedback.
  // The server's refusal (a 200 with `status: error`, or a failed request) is shown under the field: the toast is lost behind the dialog's overlay.
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import { useTranslation } from 'i18next-vue'
  import { computed, nextTick, onMounted, ref, useTemplateRef, watch } from 'vue'
  import { useFileManagerStore } from '@/views/hosting/file-manager/file-manager.store'
  import { validateItemName } from '@/views/hosting/file-manager/fm-path'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'

  const props = defineProps<{
    kind: 'file' | 'folder'
  }>()

  const emit = defineEmits<{
    close: []
  }>()

  const COPY = {
    file: {
      testid: 'fm-new-file',
      title: 'heading.hosting.fileManager.newFile.title',
      fieldName: 'message.fileManager.newFile.fieldName',
      fieldFeedback: 'message.fileManager.newFile.fieldFeedback',
    },
    folder: {
      testid: 'fm-new-folder',
      title: 'heading.hosting.fileManager.newFolder.title',
      fieldName: 'message.fileManager.newFolder.fieldName',
      fieldFeedback: 'message.fileManager.newFolder.fieldFeedback',
    },
  } as const

  const { t } = useTranslation()
  const store = useFileManagerStore()
  const copy = computed(() => COPY[props.kind])

  const field = useTemplateRef<{ focus: () => void }>('field')
  const name = ref('')
  const submitting = ref(false)
  /** The server's refusal of the last submit; a new name is a new attempt, so it is dropped. */
  const refusal = ref<string | null>(null)

  watch(name, () => {
    refusal.value = null
  })

  // The dialog content is mounted with the modal, so the focus is set once the field is in the DOM.
  onMounted(() => {
    void nextTick(() => field.value?.focus())
  })

  const nameError = computed(() => validateItemName(name.value, (props.kind === 'file' ? store.files : store.directories).map(item => item.basename)))
  const exists = computed(() => nameError.value === 'exists')
  const fieldErrors = computed(() => {
    if (nameError.value === 'invalid') {
      return [t('message.fileManager.invalidName')]
    }
    if (exists.value) {
      return [t(copy.value.fieldFeedback)]
    }
    return refusal.value === null ? [] : [refusal.value]
  })
  const canSubmit = computed(() => nameError.value === null)

  const buttons = computed<ModalButton[]>(() => [
    { id: 'submit', label: t('button.submit'), color: 'primary', disabled: !canSubmit.value },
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

  /** A second click while the request runs does nothing (`submitting`). The modal closes only on success. */
  async function submit (): Promise<void> {
    if (!canSubmit.value || submitting.value) {
      return
    }
    submitting.value = true
    try {
      const created = props.kind === 'file' ? await store.createFile(name.value) : await store.createDirectory(name.value)
      if (created) {
        emit('close')
        return
      }
      refusal.value = store.actionError
    } finally {
      submitting.value = false
    }
  }
</script>

<style lang="scss" scoped>
.fm-new-item {
  width: 560px;
  max-width: 100%;
}
</style>
