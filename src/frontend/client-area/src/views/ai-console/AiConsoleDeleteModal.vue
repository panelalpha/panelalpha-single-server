<template>
  <ai-console-modal
    v-model="opened"
    :buttons="buttons"
    icon="$alertwarning"
    :loading="deleting"
    test-id="ai-console-modal-delete"
    :title="t('heading.aiConsole.delete.title')"
    variant="danger"
    @button-click="onButton"
  >
    <p
      class="p-2 mb-6"
      data-testid="ai-console-delete-text"
    >
      {{ t('heading.aiConsole.delete.confirm', { title: target?.title || t('heading.aiConsole.untitled') }) }}
    </p>
  </ai-console-modal>
</template>

<script lang="ts" setup>
  // Deletes a conversation (`DELETE /conversations/{id}`) after a confirmation; the page leaves it when it was open.
  import type { ConversationSummary } from './ai-console.api'
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref } from 'vue'
  import { cancelButton } from '@/shared/ui/modal/action-modal'
  import { useAiConsoleStore } from './ai-console.store'
  import AiConsoleModal from './AiConsoleModal.vue'

  const emit = defineEmits<{ deleted: [id: string] }>()

  const { t } = useTranslation()
  const store = useAiConsoleStore()

  const opened = ref(false)
  const target = ref<ConversationSummary | null>(null)
  const deleting = ref(false)

  const buttons = computed<ModalButton[]>(() => [
    { id: 'delete', label: t('button.delete'), color: 'error', testId: 'ai-console-delete-submit' },
    cancelButton(t),
  ])

  function open (row: ConversationSummary): void {
    target.value = row
    opened.value = true
  }

  async function remove (): Promise<void> {
    if (!target.value || deleting.value) {
      return
    }
    deleting.value = true
    const id = target.value.id
    try {
      if (await store.remove(id)) {
        opened.value = false
        emit('deleted', id)
      }
    } finally {
      deleting.value = false
    }
  }

  function onButton (id: string): void {
    if (id === 'delete') {
      void remove()
    } else if (!deleting.value) {
      opened.value = false
    }
  }

  defineExpose({ open })
</script>
