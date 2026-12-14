<template>
  <app-dialog
    :model-value="modelValue"
    scroll-lock="mobile"
    :width="width"
    @after-leave="emit('after-leave')"
    @update:model-value="emit('update:model-value', $event)"
  >
    <basic-modal
      :buttons="buttons"
      :close-visible="!loading"
      :color="variant === 'danger' ? 'error' : 'primary'"
      :data-testid="testId"
      :icon="icon"
      :loading="loading"
      :title="title"
      @button-click="emit('button-click', $event)"
      @modal-close="emit('update:model-value', false)"
    >
      <template #custom>
        <slot />
      </template>
    </basic-modal>
  </app-dialog>
</template>

<script lang="ts" setup>
  // Shell of the AI Console modals (model settings, rename, delete, image): `AppDialog` with the kit card `BasicModal`. The body is the
  // default slot, the footer comes as `buttons` (`button-click`). `title` is HTML for the card (`v-safe-html`): pass translated copy only.
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'

  withDefaults(defineProps<{
    modelValue: boolean
    title: string
    testId: string
    variant?: 'default' | 'danger'
    icon?: string
    buttons?: ModalButton[]
    loading?: boolean
    width?: number | string
  }>(), {
    variant: 'default',
    icon: undefined,
    buttons: () => [],
    loading: false,
    width: 560,
  })

  const emit = defineEmits<{
    'update:model-value': [value: boolean]
    'after-leave': []
    'button-click': [id: string]
  }>()
</script>
