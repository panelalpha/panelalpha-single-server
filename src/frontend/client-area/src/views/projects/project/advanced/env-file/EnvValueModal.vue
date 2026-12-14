<template>
  <basic-modal
    :buttons="buttons"
    class="card-width-560"
    data-testid="env-value-modal"
    icon="$eye"
    :message="t(`${T}.reveal.notice`, { defaultValue: 'The project log records that you viewed this variable. The value is not logged.' })"
    :title="title"
    @button-click="emit('modal-close')"
    @modal-close="emit('modal-close')"
  >
    <template #custom>
      <div class="d-flex align-center env-reveal">
        <code
          class="env-reveal__value"
          data-testid="env-value-modal-value"
        >{{ value === '' ? '---' : value }}</code>

        <CopyTextButton
          v-if="value !== ''"
          data-testid="env-value-modal-copy"
          :text="value"
        />
      </div>
    </template>
  </basic-modal>
</template>

<script lang="ts" setup>
  // One revealed value, only inside this dialog: the table and the raw text keep the mask. Copy takes the value without retyping it.
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import { escapeHtml } from '@/shared/format/escape-html'
  import CopyTextButton from '@/shared/ui/buttons/CopyTextButton.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'

  const props = defineProps<{
    name: string
    value: string
  }>()

  const emit = defineEmits<{
    'modal-close': []
  }>()

  const { t } = useTranslation()
  const T = 'heading.instance.advanced.envFile'

  // The title is HTML (`BasicModal`), so the key is escaped.
  const title = computed(() => t(`${T}.reveal.title`, { key: escapeHtml(props.name), defaultValue: 'Value of {{key}}' }))

  const buttons = computed<ModalButton[]>(() => [
    { id: 'close', label: t('button.close'), color: 'normal', type: 'cancel', testId: 'env-value-modal-close' },
  ])
</script>

<style lang="scss" scoped>
.env-reveal {
  gap: 8px;
  margin-top: 8px;
}

.env-reveal__value {
  flex: 1 1 auto;
  font-family: 'Roboto Mono', monospace;
  font-size: 13px;
  white-space: pre-wrap;
  word-break: break-all;
}
</style>
