<template>
  <div class="source-info-row">
    <div class="source-info-row__text">
      <div class="p-2 source-info-row__label">
        {{ label }}
      </div>

      <v-skeleton-loader
        v-if="loading"
        class="source-info-row__skeleton"
        type="text"
      />

      <div
        v-else
        class="p-4 source-info-row__value"
        :title="title"
      >
        <slot>{{ value || empty }}</slot>
      </div>
    </div>

    <div
      v-if="$slots.action && !loading"
      class="source-info-row__action"
    >
      <slot name="action" />
    </div>
  </div>
</template>

<script lang="ts" setup>
  // One row of the source card list (mockup B): a label over a grey one-line value and an optional small button at the right.
  // The default slot replaces the value text (deploy time with its tooltip), `action` holds the row button and is hidden while
  // the value loads. Shared by the Git, Files and WordPress cards.
  withDefaults(defineProps<{
    label: string
    value?: string
    /** Native tooltip with the full value. */
    title?: string
    /** Shown when `value` is empty. */
    empty?: string
    loading?: boolean
  }>(), {
    value: '',
    title: undefined,
    empty: '',
    loading: false,
  })
</script>

<style lang="scss" scoped>
@use 'sass:map';
@use '@/app/styles/legacy/tokens/variables' as v;

.source-info-row {
  display: flex;
  align-items: center;
  gap: 12px;
}

.source-info-row__text {
  flex: auto;
  min-width: 0;
}

.source-info-row__label {
  color: var(--v-text-darken2);
}

.source-info-row__value {
  color: var(--v-gray-lighten1);
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

// Vuetify 4 gives the text bone a 16px margin on every side, which moved the bar out of the line (base#421 note 618082).
// The line height follows `.p-4`, so the loading row and the loaded row are the same height.
.source-info-row__skeleton {
  width: 110px;
  height: map.get(v.$paragraphs, xs, line-height);
  background: transparent;
}

.source-info-row__skeleton :deep(.v-skeleton-loader__text) {
  margin: 0;
  height: 12px;
}

.source-info-row__action {
  --v-btn-height: 32px;

  flex: none;
}
</style>
