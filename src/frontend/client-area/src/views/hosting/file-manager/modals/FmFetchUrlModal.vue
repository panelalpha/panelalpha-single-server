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
      custom-class="fm-fetch-url"
      data-testid="fm-fetch-url"
      :submitting="submitting"
      :title="t('heading.hosting.fileManager.fetchUrl.title')"
      @button-click="onButtonClick"
      @modal-close="onClose"
    >
      <template #custom>
        <v-text-field
          ref="field"
          v-model="url"
          autofocus
          class="v-input--md"
          data-testid="fm-fetch-url-url"
          density="compact"
          :disabled="submitting"
          :error-messages="urlErrors"
          :hint="t('message.fileManager.fetchUrl.hint')"
          :label="t('message.fileManager.fetchUrl.fieldUrl')"
          persistent-hint
          variant="outlined"
        />

        <v-text-field
          v-model="filename"
          class="v-input--md fm-fetch-url__filename"
          data-testid="fm-fetch-url-filename"
          density="compact"
          :disabled="submitting"
          :label="t('message.fileManager.fetchUrl.fieldFilename')"
          variant="outlined"
          @update:model-value="filenameTouched = true"
        />

        <p
          v-if="refusal !== null"
          class="mt-2 text-error"
          data-testid="fm-fetch-url-refusal"
        >
          {{ refusal }}
        </p>
      </template>
    </basic-modal>
  </app-dialog>
</template>

<script lang="ts" setup>
  // Downloads a public file into the open folder. The file name follows the last segment of the URL until the user edits it.
  // A fetch can run for up to 50 s, so a 503, a 504 or no answer reads as "it may still be running" (`getLongCallErrorMessage`).
  // The top folder is `''` in the store, which the panel reads as a missing path and refuses; `.` is the home for the Engine (it drops `.`).
  // A refusal is also written in the dialog: the toast alone is lost behind the dialog's overlay.
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import { useTranslation } from 'i18next-vue'
  import { computed, nextTick, onMounted, ref, useTemplateRef, watch } from 'vue'
  import { fetchUrl } from '@/views/hosting/file-manager/file-manager.api'
  import { useFileManagerStore } from '@/views/hosting/file-manager/file-manager.store'
  import { filenameFromUrl, isHttpUrl } from '@/views/hosting/file-manager/fm-permissions'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getLongCallErrorMessage } from '@/shared/api/error-message'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'

  const emit = defineEmits<{
    close: []
  }>()

  const { t } = useTranslation()
  const store = useFileManagerStore()

  const field = useTemplateRef<{ focus: () => void }>('field')
  const url = ref('')
  const filename = ref('')
  const filenameTouched = ref(false)
  const submitting = ref(false)
  /** The refusal of the last submit; it belongs to that URL and name, so an edit drops it. */
  const refusal = ref<string | null>(null)

  onMounted(() => {
    void nextTick(() => field.value?.focus())
  })

  watch([url, filename], () => {
    refusal.value = null
  })

  watch(url, value => {
    if (!filenameTouched.value) {
      filename.value = filenameFromUrl(value)
    }
  })

  const validUrl = computed(() => isHttpUrl(url.value))
  const urlErrors = computed(() => (url.value.trim() !== '' && !validUrl.value ? [t('message.fileManager.fetchUrl.invalidUrl')] : []))

  const buttons = computed<ModalButton[]>(() => [
    { id: 'submit', label: t('button.submit'), color: 'primary', disabled: !validUrl.value },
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

  /** The modal closes only after a success; a failure keeps it open with the alert. The folder is read again after a success. */
  async function submit (): Promise<void> {
    const id = store.accountId
    if (id === null || !validUrl.value || submitting.value) {
      return
    }
    submitting.value = true
    const name = filename.value.trim()
    try {
      await fetchUrl(id, { url: url.value.trim(), path: store.path === '' ? '.' : store.path, ...(name === '' ? {} : { filename: name }) })
      useAlertsStore().addAlert({ success: true, successMessage: t('message.fileManager.fetchUrl.success') })
      emit('close')
      await store.refresh()
    } catch (error) {
      refusal.value = getLongCallErrorMessage(error, key => t(key))
      useAlertsStore().addAlert({ success: false, errorMessage: refusal.value })
    } finally {
      submitting.value = false
    }
  }
</script>

<style lang="scss" scoped>
.fm-fetch-url {
  width: 560px;
  max-width: 100%;
}

.fm-fetch-url__filename {
  margin-top: 16px;
}
</style>
