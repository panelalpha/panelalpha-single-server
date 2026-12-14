<template>
  <ai-console-modal
    v-model="opened"
    icon="$clock"
    test-id="ai-console-modal-history"
    :title="t('heading.aiConsole.conversations')"
    :width="560"
  >
    <ai-console-history
      :active-id="activeId"
      class="ai-history-modal"
      :conversations="conversations"
      :loading="loading"
      @delete="pick('delete', $event)"
      @open="openConversation"
      @rename="pick('rename', $event)"
    />
  </ai-console-modal>
</template>

<script lang="ts" setup>
  // "See all chats" of the chat switcher: every conversation (`AiConsoleHistory`: its search, the date groups, a row's rename and delete)
  // in a dialog.
  import type { ConversationSummary } from './ai-console.api'
  import { useTranslation } from 'i18next-vue'
  import { ref } from 'vue'
  import AiConsoleHistory from './AiConsoleHistory.vue'
  import AiConsoleModal from './AiConsoleModal.vue'

  withDefaults(defineProps<{
    conversations: ConversationSummary[]
    activeId?: string | null
    loading?: boolean
  }>(), {
    activeId: null,
    loading: false,
  })

  const emit = defineEmits<{
    open: [id: string]
    rename: [row: ConversationSummary]
    delete: [row: ConversationSummary]
  }>()

  const { t } = useTranslation()

  const opened = ref(false)

  function open (): void {
    opened.value = true
  }

  function openConversation (id: string): void {
    opened.value = false
    emit('open', id)
  }

  function pick (action: 'rename' | 'delete', row: ConversationSummary): void {
    opened.value = false
    if (action === 'rename') {
      emit('rename', row)
    } else {
      emit('delete', row)
    }
  }

  defineExpose({ open })
</script>

<style lang="scss" scoped>
// The history is its own card elsewhere; in the dialog the dialog is the card, and its title the heading.
.ai-history-modal.ai-history {
  border: 0;
  box-shadow: none;

  :deep(.ai-history__heading) {
    display: none;
  }
}
</style>
