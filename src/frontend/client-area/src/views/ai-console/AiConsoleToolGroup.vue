<template>
  <div
    class="ai-tool-group"
    :class="`ai-tool-group--${summary.tone}`"
    data-testid="ai-console-tool-group"
  >
    <button
      :aria-expanded="expanded"
      class="ai-tool-group__line"
      data-testid="ai-console-tool-summary"
      type="button"
      @click="expanded = !expanded"
    >
      <span class="ai-tool-group__icon">
        <v-progress-circular
          v-if="summary.tone === 'running'"
          indeterminate
          size="14"
          width="2"
        />

        <v-icon
          v-else
          :icon="toneIcon"
          size="14"
        />
      </span>

      <span class="ai-tool-group__text">{{ summary.text }}</span>

      <v-icon
        class="ai-tool-group__chevron"
        :class="{ 'ai-tool-group__chevron--open': expanded }"
        icon="$chevrondown"
        size="16"
      />
    </button>

    <v-expand-transition>
      <div
        v-if="expanded"
        class="ai-tool-group__calls"
        data-testid="ai-console-tool-calls"
      >
        <ai-console-tool-call-row
          v-for="call in calls"
          :key="call.id"
          :call="call"
        />
      </div>
    </v-expand-transition>

    <div
      v-if="images.length > 0"
      class="ai-tool-group__images"
    >
      <button
        v-for="(image, index) in images"
        :key="image"
        :aria-label="t('heading.aiConsole.thread.openImage')"
        class="ai-tool-group__thumb"
        data-testid="ai-console-tool-image"
        type="button"
        @click="emit('open-image', image)"
      >
        <img
          :alt="t('heading.aiConsole.tools.image', { tool: imageTool(index) })"
          loading="lazy"
          :src="image"
        >
      </button>
    </div>
  </div>
</template>

<script lang="ts" setup>
  // All the tool calls between two texts of a turn, as ONE quiet line ("Checked 3 things: …"); a click lists the calls. A failed call keeps
  // the group closed and turns the line to the error colour. Images the tools returned stay visible under the line.
  import type { ToolCallView } from './ai-console-timeline'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref } from 'vue'
  import { summarizeToolGroup, toolLabel } from './ai-console-timeline'
  import AiConsoleToolCallRow from './AiConsoleToolCallRow.vue'

  const props = defineProps<{
    calls: ToolCallView[]
    images: string[]
  }>()

  const emit = defineEmits<{ 'open-image': [url: string] }>()

  const { t } = useTranslation()

  const expanded = ref(false)

  const summary = computed(() => summarizeToolGroup(props.calls, (key, options) => t(key, options)))

  const toneIcon = computed(() => {
    switch (summary.value.tone) {
      case 'error': {
        return '$alertwarning'
      }
      case 'waiting': {
        return '$hand'
      }
      default: {
        return '$check'
      }
    }
  })

  /** The label of the call an image came from (for its alt text). */
  function imageTool (index: number): string {
    const url = props.images[index]
    const call = props.calls.find(item => url !== undefined && item.images.includes(url))
    return call ? toolLabel(call.names[0] ?? call.tool, (key, options) => t(key, options)) : ''
  }
</script>

<style lang="scss" scoped>
// The shell paints every icon dark (`div:not(.status-indicator) .v-icon`); here an icon takes the colour of its text.
.ai-tool-group :deep(.v-icon) {
  color: inherit;
}

.ai-tool-group {
  margin: 4px 0 14px;

  &:last-child {
    margin-bottom: 0;
  }
}

.ai-tool-group__line {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  max-width: 100%;
  min-height: 32px;
  padding: 4px 10px 4px 6px;
  border-radius: 10px;
  color: var(--v-gray-darken1);
  font-size: 14px;
  line-height: 20px;
  text-align: start;
  cursor: pointer;
  transition: background-color 0.12s ease, color 0.12s ease;

  &:hover {
    background: var(--v-gray-lighten5);
    color: var(--v-text-base);
  }

  &:focus-visible {
    outline: 2px solid var(--v-primary-base);
    outline-offset: 1px;
  }

  &[aria-expanded='true'] {
    background: var(--v-gray-lighten5);
  }
}

.ai-tool-group__icon {
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 20px;
  height: 20px;
  border-radius: 50%;
  background: var(--v-success-lighten5);
  color: var(--v-success-base);
}

.ai-tool-group--running .ai-tool-group__icon {
  background: transparent;
  color: var(--v-primary-base);
}

.ai-tool-group--error .ai-tool-group__line {
  color: var(--v-error-base);
}

.ai-tool-group--error .ai-tool-group__icon {
  background: var(--v-error-lighten5);
  color: var(--v-error-base);
}

.ai-tool-group--waiting .ai-tool-group__line {
  color: var(--v-warning-base);
}

.ai-tool-group--waiting .ai-tool-group__icon {
  background: var(--v-warning-lighten5);
  color: var(--v-warning-base);
}

.ai-tool-group__text {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.ai-tool-group__chevron {
  flex-shrink: 0;
  transition: transform 0.15s ease;

  &--open {
    transform: rotate(180deg);
  }
}

.ai-tool-group__calls {
  margin: 6px 0 0;
  padding: 4px 14px;
  border: 1px solid var(--v-gray-lighten4);
  border-radius: 12px;
  background: var(--v-sheet-surface);
}

.ai-tool-group__images {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 8px;
}

.ai-tool-group__thumb {
  display: block;
  padding: 0;
  border: 1px solid var(--v-gray-lighten4);
  border-radius: 10px;
  overflow: hidden;
  cursor: zoom-in;
  transition: box-shadow 0.15s ease;

  img {
    display: block;
    width: 180px;
    height: 120px;
    object-fit: cover;
  }

  &:hover {
    box-shadow: var(--v-ai-console-composer-shadow);
  }

  &:focus-visible {
    outline: 2px solid var(--v-primary-base);
    outline-offset: 2px;
  }
}
</style>
