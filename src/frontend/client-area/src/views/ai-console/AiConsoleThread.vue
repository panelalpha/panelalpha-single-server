<template>
  <div class="ai-thread">
    <div
      ref="scroller"
      class="ai-thread__scroller"
      data-testid="ai-console-thread"
      @scroll.passive="onScroll"
    >
      <div class="ai-thread__content">
        <div
          v-if="hasMore"
          class="ai-thread__older"
          data-testid="ai-console-older"
          role="status"
        >
          <template v-if="loadingOlder">
            <v-progress-circular
              indeterminate
              size="14"
              width="2"
            />

            <span>{{ t('heading.aiConsole.thread.loadingOlder') }}</span>
          </template>
        </div>

        <template
          v-for="item in items"
          :key="item.key"
        >
          <ai-console-compaction-divider
            v-if="item.kind === 'compaction'"
            :compaction="item.compaction"
          />

          <ai-console-user-message
            v-else-if="item.kind === 'user'"
            :content="item.content"
            :images="item.images"
            @open-image="emit('open-image', $event)"
          />

          <ai-console-assistant-turn
            v-else
            :blocks="item.blocks"
            :can-continue="item.key === lastAssistantKey && !busy"
            :step-limit="item.stepLimit === true"
            @continue="emit('continue')"
            @open-image="emit('open-image', $event)"
          />
        </template>

        <ai-console-choices-card
          v-if="questions"
          :disabled="sending"
          :questions="questions"
          @answer="emit('answer', $event)"
        />

        <div
          v-if="compacting || working"
          class="ai-thread__status"
          :class="{ 'ai-thread__status--follows': lastIsAssistant }"
          :data-testid="compacting ? 'ai-console-compacting' : 'ai-console-working'"
          role="status"
        >
          <span
            v-if="!lastIsAssistant"
            aria-hidden="true"
            class="ai-thread__avatar"
          >
            <v-icon
              icon="$sparkles"
              size="14"
            />
          </span>

          <span
            aria-hidden="true"
            class="ai-thread__dots"
          >
            <span />
            <span />
            <span />
          </span>

          <span class="ai-thread__status-text">{{ compacting ? t('heading.aiConsole.compaction.running') : t('heading.aiConsole.turn.working') }}</span>
        </div>

        <ai-console-approval-card
          v-if="status === 'awaiting_approval' && approvals.length > 0"
          :approvals="approvals"
          :busy="approving"
          @decide="(decisions, reasons, allow) => emit('decide', decisions, reasons, allow)"
        />

        <div
          v-if="status === 'failed'"
          class="ai-thread__failure"
          data-testid="ai-console-turn-failed"
          role="alert"
        >
          <span class="ai-thread__failure-icon">
            <v-icon
              icon="$alertwarning"
              size="18"
            />
          </span>

          <div class="ai-thread__failure-text">
            <p class="ai-thread__failure-title">
              {{ t('heading.aiConsole.turn.failed') }}
            </p>

            <p class="ai-thread__failure-desc">
              {{ error || t('heading.aiConsole.turn.failedHint') }}
            </p>

            <AiConsoleLimitUpgrade v-if="limitUpgrade" />
          </div>

          <AppButton
            class="ai-thread__retry"
            data-testid="ai-console-retry"
            kind="text"
            size="small"
            @click="emit('retry')"
          >
            <v-icon
              class="mr-1"
              icon="$rotateLeft"
              size="14"
            />
            {{ t('button.retry') }}
          </AppButton>
        </div>
      </div>
    </div>

    <v-fade-transition>
      <AppButton
        v-if="!stuck"
        :aria-label="t('heading.aiConsole.thread.jumpToLatest')"
        class="ai-thread__jump"
        data-testid="ai-console-jump"
        icon
        kind="surface"
        size="small"
        :tooltip="t('heading.aiConsole.thread.jumpToLatest')"
        @click="scrollToBottom(true)"
      >
        <v-icon
          icon="$arrowdown"
          size="18"
        />
      </AppButton>
    </v-fade-transition>
  </div>
</template>

<script lang="ts" setup>
  import type { LiveTurn } from './ai-console-live'
  // The thread of the open conversation: the stored messages with the compaction dividers, the message just sent, the live turn,
  // and at the end what the turn waits for (approvals) or how it ended (failure). It follows new content unless the user scrolled up;
  // then a "Jump to latest" pill shows.
  import type { ConversationCompaction, ConversationMessage, ConversationStatus, PendingApproval } from './ai-console.api'
  import type { OptimisticMessage } from './ai-console.store'
  import { useTranslation } from 'i18next-vue'
  import { computed, nextTick, onMounted, ref, useTemplateRef, watch } from 'vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import { buildTurnBlocks, isBusyStatus, openQuestions, placeCompactions, type StepInput, toolCallView, type TurnBlock } from './ai-console-timeline'
  import { LIMIT_REACHED } from './ai-console.api'
  import AiConsoleApprovalCard from './AiConsoleApprovalCard.vue'
  import AiConsoleAssistantTurn from './AiConsoleAssistantTurn.vue'
  import AiConsoleChoicesCard from './AiConsoleChoicesCard.vue'
  import AiConsoleCompactionDivider from './AiConsoleCompactionDivider.vue'
  import AiConsoleLimitUpgrade from './AiConsoleLimitUpgrade.vue'
  import AiConsoleUserMessage from './AiConsoleUserMessage.vue'

  const props = withDefaults(defineProps<{
    messages: ConversationMessage[]
    compactions?: ConversationCompaction[]
    optimistic?: OptimisticMessage | null
    live?: LiveTurn | null
    status?: ConversationStatus | null
    error?: string | null
    /** The failed turn's code (`LIMIT_REACHED`) and whether its message offers the upgrade (the backend's `upgrade`). */
    errorCode?: string | null
    upgrade?: boolean
    approvals?: PendingApproval[]
    approving?: boolean
    compacting?: boolean
    /** The open conversation: its stored tool calls read their whole result from it. */
    conversationId?: string | null
    /** Older messages exist above the first one; scrolling to the top asks for them (`load-older`). */
    hasMore?: boolean
    loadingOlder?: boolean
    /** A message is being sent: the choices wait. */
    sending?: boolean
  }>(), {
    conversationId: null,
    hasMore: false,
    loadingOlder: false,
    sending: false,
    compactions: () => [],
    optimistic: null,
    live: null,
    status: null,
    error: null,
    errorCode: null,
    upgrade: false,
    approvals: () => [],
    approving: false,
    compacting: false,
  })

  const emit = defineEmits<{
    'decide': [decisions: Record<string, boolean>, reasons: Record<string, string>, allow: string[]]
    'retry': []
    'continue': []
    'open-image': [url: string]
    'load-older': []
    'answer': [text: string]
  }>()

  const { t } = useTranslation()

  // The free PanelAlpha AI's limit is used up and the backend offers the upgrade: the Upgrade (itself shown only where the shell offers it).
  const limitUpgrade = computed(() => props.upgrade && props.errorCode === LIMIT_REACHED)

  type Item
    = | { kind: 'compaction', key: string, compaction: ConversationCompaction }
      | { kind: 'user', key: string, content: string, images: string[] }
      | { kind: 'assistant', key: string, blocks: TurnBlock[], stepLimit?: boolean }

  function storedSteps (message: ConversationMessage): StepInput[] {
    if (message.steps.length === 0) {
      return message.content ? [{ content: message.content, reasoning: '', calls: [] }] : []
    }
    const source = props.conversationId ? { conversationId: props.conversationId, messageId: message.id } : undefined
    return message.steps.map(step => ({ content: step.content, reasoning: step.reasoning, calls: step.tool_calls.map(call => toolCallView(call, source)) }))
  }

  const items = computed<Item[]>(() => {
    const list: Item[] = []
    const { top, after } = placeCompactions(props.messages, props.compactions)
    const dividers = (compactions: ConversationCompaction[]) => {
      for (const compaction of compactions) {
        list.push({ kind: 'compaction', key: `compaction-${compaction.id}`, compaction })
      }
    }
    dividers(top)
    for (const message of props.messages) {
      if (message.role === 'user') {
        list.push({ kind: 'user', key: message.id, content: message.content, images: message.attachments.map(file => file.url) })
      } else {
        const blocks = buildTurnBlocks(storedSteps(message))
        if (blocks.length > 0) {
          list.push({ kind: 'assistant', key: message.id, blocks, stepLimit: message.step_limit === true })
        }
      }
      dividers(after[message.id] ?? [])
    }
    if (props.optimistic) {
      list.push({ kind: 'user', key: 'optimistic', content: props.optimistic.content, images: props.optimistic.images })
    }
    const liveBlocks = props.live ? buildTurnBlocks(props.live.steps) : []
    if (liveBlocks.length > 0) {
      list.push({ kind: 'assistant', key: 'live', blocks: liveBlocks })
    }
    return list
  })

  // "Working…" while the turn runs and nothing streams at the end of it (between steps, before the first token, while a tool runs).
  const working = computed(() => {
    if (!isBusyStatus(props.status)) {
      return false
    }
    const last = props.live?.steps.at(-1)
    return !last || !(last.streamingText || last.streamingReasoning)
  })

  const lastIsAssistant = computed(() => items.value.at(-1)?.kind === 'assistant')

  // Continue is offered on the newest answer only, and only while nothing runs.
  const lastAssistantKey = computed(() => {
    const last = items.value.at(-1)
    return last?.kind === 'assistant' ? last.key : null
  })
  const busy = computed(() => isBusyStatus(props.status) || props.status === 'awaiting_approval')

  // The agent's `ask_user` questions under its newest answer, while nothing runs and nothing newer was sent.
  const questions = computed(() => {
    if (busy.value || props.status === 'failed' || props.optimistic || (props.live && props.live.steps.length > 0)) {
      return null
    }
    return openQuestions(props.messages)
  })

  const scroller = useTemplateRef<HTMLElement>('scroller')
  const stuck = ref(true)

  // Older messages load once the thread is shown at its end (the first scroll to the bottom), never while it opens.
  const ready = ref(false)
  /** How close to the top a scroll asks for the older messages. */
  const OLDER_AT = 160

  function onScroll (): void {
    const element = scroller.value
    if (element) {
      stuck.value = element.scrollHeight - element.scrollTop - element.clientHeight < 80
      if (element.scrollTop < OLDER_AT) {
        askOlder()
      }
    }
  }

  function askOlder (): void {
    if (ready.value && props.hasMore && !props.loadingOlder) {
      emit('load-older')
    }
  }

  // A thread shorter than its box cannot be scrolled: it asks for the older messages until it fills the box (or there are none).
  function fillIfShort (): void {
    const element = scroller.value
    if (element && element.scrollHeight <= element.clientHeight + OLDER_AT) {
      askOlder()
    }
  }

  watch(() => [props.hasMore, props.loadingOlder, props.messages.length] as const, () => {
    void nextTick(fillIfShort)
  })

  // Older messages put above: the thread keeps what the user looks at in place (the content grows above it, not below).
  let anchor: { height: number, top: number } | null = null
  watch(() => props.messages[0]?.id, (first, previous) => {
    const element = scroller.value
    if (element && previous !== undefined && first !== previous && props.messages.some(message => message.id === previous)) {
      anchor = { height: element.scrollHeight, top: element.scrollTop }
    }
  }, { flush: 'pre' })
  watch(() => props.messages[0]?.id, () => {
    const element = scroller.value
    if (element && anchor) {
      element.scrollTop = anchor.top + (element.scrollHeight - anchor.height)
    }
    anchor = null
  }, { flush: 'post' })

  function scrollToBottom (smooth = false): void {
    const element = scroller.value
    if (!element) {
      return
    }
    if (typeof element.scrollTo === 'function') {
      element.scrollTo({ top: element.scrollHeight, behavior: smooth ? 'smooth' : 'auto' })
    } else {
      element.scrollTop = element.scrollHeight
    }
    stuck.value = true
    ready.value = true
  }

  // Anything that makes the thread longer: a message, a block, streamed text, a state of a call.
  const signature = computed(() => {
    const live = props.live?.steps.map(step => `${step.content.length}:${step.reasoning.length}:${step.calls.map(call => call.state).join(',')}`).join('|') ?? ''
    return `${items.value.length}/${live}/${props.status}/${props.approvals.length}/${props.compacting}`
  })

  // A new message or block glides into view; streamed text follows at once (a smooth scroll per token would lag behind).
  watch(signature, (next, previous) => {
    if (stuck.value) {
      const grew = next.split('/', 1)[0] !== previous?.split('/', 1)[0]
      void nextTick(() => scrollToBottom(grew && !reducedMotion()))
    }
  })

  function reducedMotion (): boolean {
    return typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches
  }

  // A conversation opened (or another one): start at its end.
  watch(() => props.conversationId, () => {
    ready.value = false
    void nextTick(() => scrollToBottom())
  })

  onMounted(() => {
    void nextTick(() => scrollToBottom())
  })

  defineExpose({ scrollToBottom })
</script>

<style lang="scss" scoped>
// The shell paints every icon dark (`div:not(.status-indicator) .v-icon`); here an icon takes the colour of its text.
.ai-thread :deep(.v-icon) {
  color: inherit;
}

.ai-thread {
  position: relative;
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  min-height: 0;
}

.ai-thread__scroller {
  flex: 1 1 auto;
  min-height: 0;
  overflow-y: auto;
  overscroll-behavior: contain;
  // Both edges: the centred column keeps the composer's centre beside the scrollbar.
  scrollbar-gutter: stable both-edges;
}

// The conversation column, as wide as the composer under it (`--ai-console-column`, set by the page) and centred in the full-width
// scroller; `--ai-gutter` is the indent of an answer (its avatar sits in it), shared by the cards that belong to a turn.
.ai-thread__content {
  --ai-gutter: 42px;

  max-width: var(--ai-console-column, 960px);
  margin: 0 auto;
  padding: 16px 0 32px;
}

.ai-thread__older {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  min-height: 32px;
  margin-bottom: 8px;
  color: var(--v-gray-darken1);
  font-size: 13px;
}

.ai-thread__status {
  display: flex;
  align-items: center;
  gap: 14px;
  min-height: 28px;
  margin: 8px 0 20px;
  color: var(--v-gray-darken1);
  font-size: 14px;

  &--follows {
    margin-top: -4px;
    padding-inline-start: var(--ai-gutter);
  }
}

.ai-thread__avatar {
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

.ai-thread__status--follows .ai-thread__dots {
  margin-inline-start: 0;
}

.ai-thread__dots {
  display: inline-flex;
  gap: 4px;

  span {
    width: 6px;
    height: 6px;
    border-radius: 50%;
    background: var(--v-primary-base);
    animation: ai-thread-dot 1.2s ease-in-out infinite;
  }

  span:nth-child(2) {
    animation-delay: 0.15s;
  }

  span:nth-child(3) {
    animation-delay: 0.3s;
  }
}

.ai-thread__status-text {
  margin-inline-start: -6px;
}

@keyframes ai-thread-dot {
  0%,
  80%,
  100% {
    opacity: 0.25;
    transform: translateY(0);
  }

  40% {
    opacity: 1;
    transform: translateY(-3px);
  }
}

.ai-thread__failure {
  display: flex;
  align-items: flex-start;
  gap: 12px;
  margin: 8px 0 20px var(--ai-gutter);
  padding: 14px 16px;
  border: 1px solid var(--v-error-lighten5);
  border-radius: 14px;
  background: var(--v-error-lighten5);
}

.ai-thread__failure-icon {
  display: inline-flex;
  flex-shrink: 0;
  color: var(--v-error-base);
  padding-top: 1px;
}

.ai-thread__failure-text {
  flex: 1 1 auto;
  min-width: 0;
}

.ai-thread__failure-title {
  margin: 0;
  color: var(--v-text-darken1);
  font-size: 15px;
  font-weight: 700;
  line-height: 22px;
}

.ai-thread__failure-desc {
  margin: 2px 0 0;
  color: var(--v-text-base);
  font-size: 14px;
  line-height: 20px;
  overflow-wrap: anywhere;
}

.ai-thread__retry.v-btn {
  flex-shrink: 0;
  border: 1px solid var(--v-gray-lighten3);
  background: var(--v-sheet-surface);
}

.ai-thread__jump.v-btn {
  position: absolute;
  bottom: 20px;
  left: 50%;
  z-index: 2;
  width: 36px;
  height: 36px;
  border: 1px solid var(--v-gray-lighten4);
  border-radius: 50%;
  background: var(--v-sheet-surface);
  color: var(--v-text-darken1);
  box-shadow: var(--v-ai-console-composer-shadow);
  transform: translateX(-50%);
}

@media (max-width: 575px) {
  // A phone has no room for a gutter on both sides (its scrollbar floats over the page anyway).
  .ai-thread__scroller {
    scrollbar-gutter: auto;
  }

  .ai-thread__content {
    --ai-gutter: 0;

    padding: 12px 0 24px;
  }

  .ai-thread__failure {
    flex-wrap: wrap;
  }
}

@media (prefers-reduced-motion: reduce) {
  .ai-thread__dots span {
    animation: none;
    opacity: 0.6;
  }
}
</style>
