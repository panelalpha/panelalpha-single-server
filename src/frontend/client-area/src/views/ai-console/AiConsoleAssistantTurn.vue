<template>
  <div
    class="ai-assistant-turn"
    data-testid="ai-console-assistant-turn"
  >
    <span
      aria-hidden="true"
      class="ai-assistant-turn__avatar"
    >
      <v-icon
        icon="$sparkles"
        size="14"
      />
    </span>

    <div class="ai-assistant-turn__body">
      <template
        v-for="block in blocks"
        :key="block.key"
      >
        <ai-console-reasoning
          v-if="block.kind === 'reasoning'"
          :streaming="block.streaming"
          :text="block.text"
        />

        <ai-console-markdown
          v-else-if="block.kind === 'text'"
          class="ai-assistant-turn__text"
          :class="{ 'ai-assistant-turn__text--streaming': block.streaming }"
          :source="block.text"
        />

        <ai-console-tool-group
          v-else
          :calls="block.calls"
          :images="block.images"
          @open-image="emit('open-image', $event)"
        />
      </template>

      <div
        v-if="stepLimit"
        class="ai-assistant-turn__note"
        data-testid="ai-console-step-limit"
      >
        <v-icon
          class="ai-assistant-turn__note-icon"
          icon="$infoCircle"
          size="16"
        />

        <span>{{ t('heading.aiConsole.turn.stepLimit') }}</span>

        <AppButton
          v-if="canContinue"
          class="ai-assistant-turn__continue"
          data-testid="ai-console-continue"
          kind="field"
          @click="emit('continue')"
        >
          {{ t('button.aiConsole.continue') }}
        </AppButton>
      </div>

      <p
        v-else-if="stoppedOnRejection"
        class="ai-assistant-turn__note"
        data-testid="ai-console-rejected-stop"
      >
        <v-icon
          class="ai-assistant-turn__note-icon"
          icon="$infoCircle"
          size="16"
        />
        {{ t('heading.aiConsole.tools.rejectedStop') }}
      </p>
    </div>
  </div>
</template>

<script lang="ts" setup>
  // One turn of the assistant: per step its text as Markdown (the prominent part) and its tool calls as quiet lines.
  import type { TurnBlock } from './ai-console-timeline'
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import AiConsoleMarkdown from './AiConsoleMarkdown.vue'
  import AiConsoleReasoning from './AiConsoleReasoning.vue'
  import AiConsoleToolGroup from './AiConsoleToolGroup.vue'

  const props = withDefaults(defineProps<{ blocks: TurnBlock[], stepLimit?: boolean, canContinue?: boolean }>(), { stepLimit: false, canContinue: false })

  const { t } = useTranslation()

  // A rejected call ends the turn (laravel/ai continues only after a rejection that carries a reason): say so where the turn stops.
  const stoppedOnRejection = computed(() => {
    const last = props.blocks.at(-1)
    return last?.kind === 'tools'
      && last.calls.some(call => call.state === 'denied')
      && !last.calls.some(call => call.state === 'pending' || call.state === 'running')
  })

  const emit = defineEmits<{ 'open-image': [url: string], 'continue': [] }>()
</script>

<style lang="scss" scoped>
// The shell paints every icon dark (`div:not(.status-indicator) .v-icon`); here an icon takes the colour of its text.
.ai-assistant-turn :deep(.v-icon) {
  color: inherit;
}

// An answer: the console's mark in the gutter, the blocks in the readable column next to it.
.ai-assistant-turn {
  display: flex;
  gap: 14px;
  margin: 24px 0;
}

.ai-assistant-turn__avatar {
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 28px;
  height: 28px;
  border-radius: 9px;
  background: var(--v-primary-lighten4);
  color: var(--v-primary-base);
}

.ai-assistant-turn__body {
  flex: 1 1 auto;
  min-width: 0;
  padding-top: 2px;
}

// Prose keeps a readable line; the tool groups, the thinking block and the cards take the whole column.
.ai-assistant-turn__text {
  max-width: 80ch;
  margin-bottom: 12px;

  &:last-child {
    margin-bottom: 0;
  }
}

.ai-assistant-turn__note {
  display: flex;
  align-items: flex-start;
  gap: 8px;
  margin: 8px 0 0;
  padding: 10px 12px;
  border-radius: 10px;
  background: var(--v-gray-lighten5);
  color: var(--v-text-base);
  font-size: 14px;
  line-height: 20px;
}

.ai-assistant-turn__continue {
  margin-inline-start: 4px;
}

.ai-assistant-turn__note-icon {
  flex-shrink: 0;
  margin-top: 2px;
  color: var(--v-gray-darken1);
}

// A blinking caret after the text that still streams.
.ai-assistant-turn__text--streaming :deep(.ai-console-markdown__html:last-child > :last-child)::after {
  content: '';
  display: inline-block;
  width: 8px;
  height: 1em;
  margin-inline-start: 2px;
  border-radius: 2px;
  vertical-align: text-bottom;
  background: var(--v-primary-base);
  animation: ai-caret 1s steps(2) infinite;
}

@keyframes ai-caret {
  50% {
    opacity: 0;
  }
}

// A phone: the mark above the answer, the answer full width.
@media (max-width: 575px) {
  .ai-assistant-turn {
    flex-direction: column;
    gap: 8px;
  }

  .ai-assistant-turn__body {
    padding-top: 0;
  }
}
</style>
