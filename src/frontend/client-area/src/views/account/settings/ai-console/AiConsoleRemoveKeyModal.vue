<template>
  <AppDialog
    v-model="open"
    :overlay="!loading"
    :persistent="loading"
    scroll-lock="mobile"
    transition="custom-dialog-transition"
  >
    <basic-modal
      :buttons="buttons"
      class="ai-console-remove-key-modal card-width-560"
      color="error"
      data-testid="ai-console-remove-key-modal"
      icon="$alertwarning"
      :submitting="loading"
      :title="t('heading.aiConsole.settings.removeKey.title')"
      @button-click="onButton"
      @modal-close="close"
    >
      <template #custom>
        <p
          class="ai-console-remove-key-text"
          data-testid="ai-console-remove-key-text"
        >
          {{ t('heading.aiConsole.settings.removeKey.text') }}
        </p>
      </template>
    </basic-modal>
  </AppDialog>
</template>

<script lang="ts" setup>
  // The confirmation of Remove key. No API call here: the settings form sends it and handles the answer.
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'

  const props = defineProps<{
    loading?: boolean
  }>()

  const emit = defineEmits<{
    confirm: []
  }>()

  const open = defineModel<boolean>({ default: false })

  const { t } = useTranslation()

  const buttons = computed<ModalButton[]>(() => [
    {
      id: 'confirm',
      label: t('heading.aiConsole.settings.removeKey.confirm'),
      color: 'error',
      buttonClass: 'ai-console-remove-key-confirm',
      testId: 'ai-console-remove-key-confirm',
      loadingLabel: t('heading.aiConsole.settings.removeKey.removing'),
    },
    {
      id: 'cancel',
      label: t('button.cancel'),
      color: 'normal',
      type: 'cancel',
      buttonClass: 'ai-console-remove-key-cancel',
      testId: 'ai-console-remove-key-cancel',
      disabled: props.loading,
    },
  ])

  function onButton (id: string): void {
    if (id === 'confirm') {
      emit('confirm')
      return
    }
    close()
  }

  function close (): void {
    if (!props.loading) {
      open.value = false
    }
  }
</script>
