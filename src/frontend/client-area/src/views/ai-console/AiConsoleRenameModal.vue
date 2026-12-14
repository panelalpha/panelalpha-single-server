<template>
  <ai-console-modal
    v-model="opened"
    :buttons="buttons"
    icon="$edit"
    :loading="saving"
    test-id="ai-console-modal-rename"
    :title="t('heading.aiConsole.rename.title')"
    @button-click="onButton"
  >
    <labeled-field
      class="mb-6"
      :label="t('heading.aiConsole.rename.label')"
    >
      <validated-text-field
        v-model="title"
        class="v-input--md"
        data-testid="ai-console-rename-input"
        density="compact"
        hide-details="auto"
        maxlength="200"
        variant="outlined"
        @keydown.enter.prevent="save"
      />
    </labeled-field>
  </ai-console-modal>
</template>

<script lang="ts" setup>
  // Renames a conversation (`PATCH /conversations/{id}`).
  import type { ConversationSummary } from './ai-console.api'
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref } from 'vue'
  import LabeledField from '@/shared/ui/form/LabeledField.vue'
  import ValidatedTextField from '@/shared/ui/form/ValidatedTextField.vue'
  import { cancelButton } from '@/shared/ui/modal/action-modal'
  import { useAiConsoleStore } from './ai-console.store'
  import AiConsoleModal from './AiConsoleModal.vue'

  const { t } = useTranslation()
  const store = useAiConsoleStore()

  const opened = ref(false)
  const target = ref<ConversationSummary | null>(null)
  const title = ref('')
  const saving = ref(false)

  const buttons = computed<ModalButton[]>(() => [
    { id: 'save', label: t('button.save'), color: 'primary', testId: 'ai-console-rename-submit', disabled: title.value.trim() === '' },
    cancelButton(t),
  ])

  function open (row: ConversationSummary): void {
    target.value = row
    title.value = row.title
    opened.value = true
  }

  async function save (): Promise<void> {
    if (!target.value || title.value.trim() === '' || saving.value) {
      return
    }
    saving.value = true
    try {
      if (await store.rename(target.value.id, title.value)) {
        opened.value = false
      }
    } finally {
      saving.value = false
    }
  }

  function onButton (id: string): void {
    if (id === 'save') {
      void save()
    } else if (!saving.value) {
      opened.value = false
    }
  }

  defineExpose({ open })
</script>
