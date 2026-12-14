<template>
  <div
    class="ai-tool-call-details"
    data-testid="ai-console-tool-call-body"
  >
    <p class="ai-tool-call-details__label">
      {{ t('heading.aiConsole.tools.arguments') }}
    </p>

    <pre
      class="ai-tool-call-details__pre"
      data-testid="ai-console-tool-call-arguments"
    >{{ argumentsText }}</pre>

    <p class="ai-tool-call-details__label">
      {{ t('heading.aiConsole.tools.result') }}
    </p>

    <pre
      class="ai-tool-call-details__pre"
      data-testid="ai-console-tool-call-result"
    >{{ resultText ?? t('heading.aiConsole.tools.noResult') }}</pre>

    <div
      v-if="images.length > 0"
      class="ai-tool-call-details__images"
    >
      <a
        v-for="(url, index) in images"
        :key="url"
        :aria-label="t('heading.aiConsole.thread.openImage')"
        class="ai-tool-call-details__image"
        :href="url"
        rel="noopener"
        target="_blank"
      >
        <img
          :alt="t('heading.aiConsole.tools.image', { tool: call.names.join(', ') }) + ` ${index + 1}`"
          loading="lazy"
          :src="url"
        >
      </a>
    </div>

    <p
      v-if="note"
      class="ai-tool-call-details__note"
      data-testid="ai-console-tool-call-note"
      :role="loadingFull ? 'status' : undefined"
    >
      <v-progress-circular
        v-if="loadingFull"
        class="mr-1"
        indeterminate
        size="10"
        width="2"
      />
      {{ note }}
    </p>
  </div>
</template>

<script lang="ts" setup>
  // The details of one tool call: its pretty printed arguments and its result in scrollable boxes, and the images it answered with
  // (`withImages`, the Activity tab; the thread shows them under its group). A stored call that came clipped (its result, or its
  // arguments in the Activity tab) is read whole once, when the details first open (`GET …/tool-calls/{call}`); a failed read is tried
  // again at the next opening.
  import type { ToolCallView } from './ai-console-timeline'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref, watch } from 'vue'
  import { prettyArguments, stripImageMarkers } from './ai-console-timeline'
  import { getToolCall } from './ai-console.api'

  const props = withDefaults(defineProps<{
    call: ToolCallView
    /** The details show: the first opening reads a clipped call whole. */
    open?: boolean
    /** The call's arguments came cut (the Activity tab): read them whole with the result. */
    argumentsClipped?: boolean
    /** Show the images the result names. */
    withImages?: boolean
  }>(), {
    open: true,
    argumentsClipped: false,
    withImages: false,
  })

  const { t } = useTranslation()

  const full = ref<string | null>(null)
  const fullArguments = ref<Record<string, unknown> | null>(null)
  const fullImages = ref<string[] | null>(null)
  const fullCut = ref(false)
  const loaded = ref(false)
  const loadingFull = ref(false)
  const fullFailed = ref(false)

  const canLoadFull = computed(() => (props.call.resultTruncated === true || props.argumentsClipped || props.withImages) && props.call.source !== undefined)
  const resultText = computed(() => full.value ?? props.call.result)
  const argumentsText = computed(() => prettyArguments(fullArguments.value ?? props.call.arguments))
  const images = computed(() => (props.withImages ? (fullImages.value ?? props.call.images) : []))

  const note = computed(() => {
    if (props.call.truncated) {
      return t('heading.aiConsole.tools.truncated')
    }
    if (loadingFull.value) {
      return t('heading.aiConsole.tools.loadingFull')
    }
    if (fullFailed.value) {
      return t('heading.aiConsole.tools.loadFullFailed')
    }
    if (fullCut.value) {
      return t('heading.aiConsole.tools.resultCut')
    }
    return props.call.resultTruncated === true && full.value === null ? t('heading.aiConsole.tools.resultStart') : ''
  })

  async function loadFull (): Promise<void> {
    const source = props.call.source
    if (!source || loadingFull.value) {
      return
    }
    loadingFull.value = true
    fullFailed.value = false
    try {
      const answer = await getToolCall(source.conversationId, source.messageId, props.call.id)
      full.value = answer.result === null ? null : stripImageMarkers(answer.result)
      fullCut.value = answer.result_truncated
      fullImages.value = answer.images
      if (answer.arguments) {
        fullArguments.value = answer.arguments
      }
      loaded.value = true
    } catch {
      fullFailed.value = true
    } finally {
      loadingFull.value = false
    }
  }

  watch(() => props.open, isOpen => {
    if (isOpen && canLoadFull.value && !loaded.value) {
      void loadFull()
    }
  }, { immediate: true })
</script>

<style lang="scss" scoped>
.ai-tool-call-details {
  padding: 0 0 12px 30px;
  font-size: 13px;
}

.ai-tool-call-details__label {
  margin: 6px 0 4px;
  color: var(--v-gray-darken1);
  font-size: 11px;
  font-weight: 700;
  letter-spacing: 0.05em;
  text-transform: uppercase;
}

.ai-tool-call-details__pre {
  max-height: 260px;
  margin: 0;
  padding: 10px 12px;
  border-radius: 8px;
  background: var(--v-gray-lighten5);
  color: var(--v-text-darken1);
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 12px;
  line-height: 1.55;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  overflow-y: auto;
}

.ai-tool-call-details__images {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  margin-top: 8px;
}

.ai-tool-call-details__image img {
  display: block;
  max-width: 240px;
  max-height: 160px;
  border: 1px solid var(--v-gray-lighten4);
  border-radius: 8px;
  object-fit: cover;
}

.ai-tool-call-details__note {
  margin: 6px 0 0;
  color: var(--v-gray-darken1);
  font-size: 12px;
}

@media (max-width: 575px) {
  .ai-tool-call-details {
    padding-inline-start: 0;
  }
}
</style>
