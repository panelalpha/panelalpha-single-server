<template>
  <div
    class="ai-compaction"
    data-testid="ai-console-compaction"
  >
    <button
      :aria-expanded="open"
      class="ai-compaction__line"
      :title="t('heading.aiConsole.compaction.showSummary')"
      type="button"
      @click="open = !open"
    >
      <span class="ai-compaction__rule" />

      <span class="ai-compaction__label">
        <v-icon
          icon="$archive"
          size="14"
        />
        {{ t('heading.aiConsole.compaction.divider') }}
        <v-icon
          class="ai-compaction__chevron"
          :class="{ 'ai-compaction__chevron--open': open }"
          icon="$chevrondown"
          size="14"
        />
      </span>

      <span class="ai-compaction__rule" />
    </button>

    <v-expand-transition>
      <div
        v-if="open"
        class="ai-compaction__summary"
        data-testid="ai-console-compaction-summary"
      >
        <ai-console-markdown :source="compaction.summary" />
      </div>
    </v-expand-transition>
  </div>
</template>

<script lang="ts" setup>
  // "Earlier messages summarized": a thin dashed rule where a compaction ran through; a click shows the summary the model kept.
  import type { ConversationCompaction } from './ai-console.api'
  import { useTranslation } from 'i18next-vue'
  import { ref } from 'vue'
  import AiConsoleMarkdown from './AiConsoleMarkdown.vue'

  defineProps<{ compaction: ConversationCompaction }>()

  const { t } = useTranslation()

  const open = ref(false)
</script>

<style lang="scss" scoped>
// The shell paints every icon dark (`div:not(.status-indicator) .v-icon`); here an icon takes the colour of its text.
.ai-compaction :deep(.v-icon) {
  color: inherit;
}

.ai-compaction {
  margin: 28px 0;
}

.ai-compaction__line {
  display: flex;
  align-items: center;
  gap: 12px;
  width: 100%;
  color: var(--v-gray-darken1);
  font-size: 13px;
  cursor: pointer;

  &:focus-visible {
    outline: none;
  }

  &:focus-visible .ai-compaction__label {
    outline: 2px solid var(--v-primary-base);
  }
}

.ai-compaction__rule {
  flex: 1 1 auto;
  border-top: 1px dashed var(--v-gray-lighten3);
}

.ai-compaction__label {
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  gap: 6px;
  padding: 4px 12px;
  border: 1px solid var(--v-gray-lighten4);
  border-radius: 999px;
  background: var(--v-body-base);
  font-weight: 600;
  transition: background-color 0.12s ease, color 0.12s ease;

  .ai-compaction__line:hover & {
    background: var(--v-gray-lighten5);
    color: var(--v-text-base);
  }
}

.ai-compaction__chevron {
  transition: transform 0.15s ease;

  &--open {
    transform: rotate(180deg);
  }
}

.ai-compaction__summary {
  margin-top: 12px;
  padding: 14px 18px;
  border: 1px dashed var(--v-gray-lighten3);
  border-radius: 12px;
  background: var(--v-sheet-surface);

  :deep(.ai-console-markdown) {
    color: var(--v-text-base);
    font-size: 14px;
  }
}
</style>
