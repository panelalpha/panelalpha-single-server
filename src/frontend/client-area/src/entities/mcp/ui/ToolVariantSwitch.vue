<template>
  <div
    :aria-label="label"
    class="variant-tabs"
    role="group"
  >
    <button
      v-for="variant in variants"
      :key="variant"
      :aria-pressed="variant === modelValue"
      class="variant-tabs__tab"
      :class="{ 'variant-tabs__tab--on': variant === modelValue }"
      :data-testid="`tool-variant-${variant}`"
      type="button"
      @click="emit('update:model-value', variant)"
    >
      {{ variantLabel(t, variant) }}
    </button>
  </div>
</template>

<script lang="ts" setup>
  import type { ToolKey } from '@/entities/mcp/connect-ai-tools'
  // Toggle buttons in the panel, below the tiles, for a tile that holds two tools ("Claude app" / "Claude Code", "ChatGPT app" / "Codex").
  import { useTranslation } from 'i18next-vue'
  import { variantLabel } from '@/entities/mcp/connect-ai-tools'

  defineProps<{
    variants: readonly ToolKey[]
    modelValue: ToolKey
    label: string
  }>()

  const emit = defineEmits<{ 'update:model-value': [key: ToolKey] }>()

  const { t } = useTranslation()
</script>

<style lang="scss" scoped>
  .variant-tabs {
    display: flex;
    align-self: stretch;
    width: 100%;
    margin: 0 0 20px;
    gap: 24px;
    border-bottom: 1px solid var(--v-gray-lighten3);

    &__tab {
      margin-bottom: -1px;
      padding: 8px 2px 10px;
      border: 0;
      border-bottom: 2px solid transparent;
      background: transparent;
      color: var(--v-gray-darken1);
      cursor: pointer;
      font-size: 14px;
      font-weight: 600;
      line-height: 20px;

      &:hover {
        color: var(--v-text-default);
      }

      &:focus-visible {
        outline: 2px solid rgb(var(--v-theme-primary));
        outline-offset: 2px;
      }

      &--on,
      &--on:hover {
        border-bottom-color: rgb(var(--v-theme-primary));
        color: rgb(var(--v-theme-primary));
      }
    }
  }
</style>
