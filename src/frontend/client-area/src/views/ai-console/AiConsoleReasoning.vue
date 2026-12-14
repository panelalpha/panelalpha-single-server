<template>
  <div
    class="ai-reasoning"
    data-testid="ai-console-reasoning"
  >
    <button
      :aria-expanded="open"
      class="ai-reasoning__line"
      type="button"
      @click="open = !open"
    >
      <span class="ai-reasoning__icon">
        <v-icon
          icon="$bolt"
          size="14"
        />
      </span>

      <span>{{ streaming ? t('heading.aiConsole.reasoning.streaming') : t('heading.aiConsole.reasoning.done') }}</span>

      <v-icon
        class="ai-reasoning__chevron"
        :class="{ 'ai-reasoning__chevron--open': open }"
        icon="$chevrondown"
        size="14"
      />
    </button>

    <v-expand-transition>
      <p
        v-if="open && text"
        class="ai-reasoning__text"
      >
        {{ text }}
      </p>
    </v-expand-transition>
  </div>
</template>

<script lang="ts" setup>
  // The model's reasoning of a step: one muted line ("Thinking…" while it streams), the text on a click.
  import { useTranslation } from 'i18next-vue'
  import { ref } from 'vue'

  defineProps<{
    text: string
    streaming: boolean
  }>()

  const { t } = useTranslation()

  const open = ref(false)
</script>

<style lang="scss" scoped>
// The shell paints every icon dark (`div:not(.status-indicator) .v-icon`); here an icon takes the colour of its text.
.ai-reasoning :deep(.v-icon) {
  color: inherit;
}

.ai-reasoning {
  margin: 0 0 10px;
}

.ai-reasoning__line {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  min-height: 32px;
  padding: 4px 10px 4px 6px;
  border-radius: 10px;
  color: var(--v-gray-darken1);
  font-size: 14px;
  line-height: 20px;
  cursor: pointer;
  transition: background-color 0.12s ease, color 0.12s ease;

  &:hover,
  &[aria-expanded='true'] {
    background: var(--v-gray-lighten5);
    color: var(--v-text-base);
  }

  &:focus-visible {
    outline: 2px solid var(--v-primary-base);
    outline-offset: 1px;
  }
}

.ai-reasoning__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 20px;
  height: 20px;
}

.ai-reasoning__chevron {
  transition: transform 0.15s ease;

  &--open {
    transform: rotate(180deg);
  }
}

.ai-reasoning__text {
  margin: 8px 0 4px 15px;
  padding: 2px 0 2px 16px;
  border-inline-start: 2px solid var(--v-gray-lighten4);
  color: var(--v-gray-darken1);
  font-size: 14px;
  line-height: 1.6;
  white-space: pre-wrap;
}
</style>
