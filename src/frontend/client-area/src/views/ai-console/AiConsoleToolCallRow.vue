<template>
  <div
    class="ai-tool-call"
    :class="`ai-tool-call--${call.state}`"
    data-testid="ai-console-tool-call"
  >
    <button
      :aria-expanded="open"
      class="ai-tool-call__head"
      data-testid="ai-console-tool-call-details"
      type="button"
      @click="open = !open"
    >
      <span
        :aria-label="t(`heading.aiConsole.tools.state.${call.state}`)"
        class="ai-tool-call__state"
        data-testid="ai-console-tool-call-state"
        role="img"
        :title="t(`heading.aiConsole.tools.state.${call.state}`)"
      >
        <v-progress-circular
          v-if="call.state === 'running'"
          indeterminate
          size="12"
          width="2"
        />

        <v-icon
          v-else
          :icon="stateIcon"
          size="12"
        />
      </span>

      <span
        class="ai-tool-call__name"
        :title="call.tool"
      >{{ names }}</span>

      <span
        v-if="preview"
        class="ai-tool-call__preview"
      >{{ preview }}</span>

      <span class="ai-tool-call__toggle">
        {{ open ? t('heading.aiConsole.tools.hideDetails') : t('heading.aiConsole.tools.showDetails') }}
        <v-icon
          class="ai-tool-call__chevron"
          :class="{ 'ai-tool-call__chevron--open': open }"
          icon="$chevrondown"
          size="14"
        />
      </span>
    </button>

    <ai-console-tool-call-details
      v-if="opened"
      v-show="open"
      :call="call"
      :open="open"
    />
  </div>
</template>

<script lang="ts" setup>
  // One tool call of an open tool group: its state as an icon (spinner, check, red cross, struck-through gray, amber hand), the tool
  // name, the first line of its result; a click on the row adds its details (`AiConsoleToolCallDetails`: the arguments and the whole
  // result, read once when a stored one came clipped). The details stay once opened, so a second opening reads nothing.
  import type { ToolCallView } from './ai-console-timeline'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref, watch } from 'vue'
  import { resultPreview } from './ai-console-timeline'
  import AiConsoleToolCallDetails from './AiConsoleToolCallDetails.vue'

  const props = defineProps<{ call: ToolCallView }>()

  const { t } = useTranslation()

  const open = ref(false)
  const opened = ref(false)

  watch(open, isOpen => {
    if (isOpen) {
      opened.value = true
    }
  })

  const names = computed(() => props.call.names.join(', '))
  const preview = computed(() => resultPreview(props.call.result))

  const stateIcon = computed(() => {
    switch (props.call.state) {
      case 'done': {
        return '$check'
      }
      case 'failed': {
        return '$close'
      }
      case 'pending': {
        return '$hand'
      }
      default: {
        return '$minus'
      }
    }
  })
</script>

<style lang="scss" scoped>
// The shell paints every icon dark (`div:not(.status-indicator) .v-icon`); here an icon takes the colour of its text.
.ai-tool-call :deep(.v-icon) {
  color: inherit;
}

.ai-tool-call {
  font-size: 13px;

  & + & {
    border-top: 1px solid var(--v-gray-lighten4);
  }
}

.ai-tool-call__head {
  display: flex;
  align-items: center;
  gap: 10px;
  width: 100%;
  min-width: 0;
  min-height: 40px;
  padding: 6px 0;
  color: var(--v-text-base);
  text-align: start;
  cursor: pointer;

  &:focus-visible {
    outline: 2px solid var(--v-primary-base);
    border-radius: 6px;
  }

  &:hover .ai-tool-call__toggle {
    color: var(--v-primary-base);
  }
}

.ai-tool-call__state {
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 20px;
  height: 20px;
  border-radius: 50%;
  background: var(--v-gray-lighten5);
  color: var(--v-gray-darken1);
}

.ai-tool-call--running .ai-tool-call__state {
  background: transparent;
  color: var(--v-primary-base);
}

.ai-tool-call--done .ai-tool-call__state {
  background: var(--v-success-lighten5);
  color: var(--v-success-base);
}

.ai-tool-call--failed .ai-tool-call__state {
  background: var(--v-error-lighten5);
  color: var(--v-error-base);
}

.ai-tool-call--pending .ai-tool-call__state {
  background: var(--v-warning-lighten5);
  color: var(--v-warning-base);
}

.ai-tool-call__name {
  flex-shrink: 0;
  max-width: 45%;
  overflow: hidden;
  color: var(--v-text-darken1);
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 12.5px;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.ai-tool-call--denied .ai-tool-call__name {
  color: var(--v-gray-darken1);
  text-decoration: line-through;
}

.ai-tool-call__preview {
  flex: 1 1 auto;
  min-width: 0;
  overflow: hidden;
  color: var(--v-gray-darken1);
  text-overflow: ellipsis;
  white-space: nowrap;
}

.ai-tool-call--failed .ai-tool-call__preview {
  color: var(--v-error-base);
}

.ai-tool-call__toggle {
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  gap: 2px;
  margin-inline-start: auto;
  color: var(--v-gray-darken1);
  font-size: 12px;
  transition: color 0.12s ease;
}

.ai-tool-call__chevron {
  transition: transform 0.15s ease;

  &--open {
    transform: rotate(180deg);
  }
}

@media (max-width: 575px) {
  .ai-tool-call__preview {
    display: none;
  }
}
</style>
