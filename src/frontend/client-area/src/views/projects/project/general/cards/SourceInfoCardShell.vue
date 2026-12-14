<template>
  <info-card :title="title ?? t('heading.instance.siteDetails.source.title')">
    <template
      v-if="chip"
      #title-append
    >
      <StatusLabel
        :icon="chip.icon"
        :status="chip.status"
        :value="chip.text"
      />
    </template>

    <v-card-text class="source-list">
      <slot />
    </v-card-text>

    <template
      v-if="$slots.actions"
      #actions
    >
      <slot name="actions" />
    </template>
  </info-card>
</template>

<script lang="ts" setup>
  // Shared frame of the source cards (Git, Files, WordPress), the list layout of the mockup: the title with a status chip,
  // a column of `SourceInfoRow`s (label over a grey value, an optional small row button) and one action row. The action row only
  // shows when the card fills the `actions` slot (the condition goes on the card's `<template v-if #actions>`).
  // The column, the card, the title and the action row are the kit pattern `InfoCard`.
  import type { StatusLabelStatus } from '@/shared/ui/status-label/status-label'
  import { useTranslation } from 'i18next-vue'
  import InfoCard from '@/views/projects/project/general/ui/InfoCard.vue'
  import StatusLabel from '@/shared/ui/status-label/StatusLabel.vue'

  defineProps<{
    /** Already translated; the default is the Source title. */
    title?: string
    /** The status chip in the title row, `text` already translated. */
    chip?: { status: StatusLabelStatus, icon?: string, text: string } | null
  }>()

  const { t } = useTranslation()
</script>

<style lang="scss" scoped>
.source-list {
  display: flex;
  flex-direction: column;
  gap: 12px;
}
</style>
