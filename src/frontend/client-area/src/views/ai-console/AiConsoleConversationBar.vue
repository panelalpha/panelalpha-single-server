<template>
  <PageTitle
    data-testid="ai-console-conversation-bar"
    :title="t('heading.aiConsole.conversation.title')"
    variant="project"
  >
    <template #filters>
      <div class="d-flex align-center flex-wrap ai-conversation-bar">
        <div
          class="d-flex align-center ai-conversation-bar__switch"
          data-testid="ai-console-auto-approve-row"
        >
          <label
            class="p-3 gray-text mr-2"
            :for="switchId"
          >{{ t('heading.aiConsole.autoApprove.short') }}</label>

          <AppSwitch
            :id="switchId"
            class="flex-grow-0"
            data-testid="ai-console-auto-approve"
            :disabled="saving"
            kind="toggle"
            :model-value="autoApprove"
            @update:model-value="emit('update:auto-approve', Boolean($event))"
          />
        </div>

        <template v-if="conversation">
          <AppButton
            class="ai-conversation-bar__tools"
            data-testid="ai-console-allowed"
            kind="field"
            size="small"
            @click="emit('permissions')"
          >
            <v-icon
              class="mr-1"
              icon="$keyIcon"
              size="16"
            />

            <span class="text--heading p-4 font-weight-bold text-no-wrap">{{ toolsChip }}</span>
          </AppButton>

          <v-tooltip
            v-if="context && context.window > 0"
            location="bottom"
            open-delay="150"
          >
            <template #activator="{ props: tooltipProps }">
              <div
                v-bind="tooltipProps"
                :aria-label="tooltipText"
                class="ai-conversation-bar__context"
                :class="{ 'ai-conversation-bar__context--high': high }"
                data-testid="ai-console-context"
                role="img"
                tabindex="0"
              >
                <v-progress-circular
                  :color="high ? 'warning' : 'primary'"
                  :model-value="percent"
                  size="20"
                  width="3"
                />

                <span>{{ percent }}%</span>
              </div>
            </template>

            <div class="ai-conversation-bar__tooltip">
              <strong>{{ tooltipText }}</strong>
              <div>{{ t('heading.aiConsole.context.tokens', { tokens: format(context.tokens), window: format(context.window) }) }}</div>
            </div>
          </v-tooltip>
        </template>
      </div>
    </template>
  </PageTitle>
</template>

<script lang="ts" setup>
  // The Chat tab's section row, as a project tab's ("Backup History" with its Automatic Backups switch): "Conversation", then the
  // user's Auto-approve switch, the tools allowed in this chat (a click opens the Permissions tab) and how full the context is ("62%",
  // the tokens and where it compacts in the tooltip). A new chat shows only the switch.
  import type { ConversationContext } from './ai-console.api'
  import { useTranslation } from 'i18next-vue'
  import { computed, useId } from 'vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import AppSwitch from '@/shared/ui/buttons/AppSwitch.vue'
  import PageTitle from '@/shared/ui/title-row/PageTitle.vue'

  const props = withDefaults(defineProps<{
    autoApprove: boolean
    /** The preference is being saved (the switch waits). */
    saving?: boolean
    /** A stored conversation is open (its tools and context apply). */
    conversation?: boolean
    allowedCount?: number
    context?: ConversationContext | null
  }>(), {
    saving: false,
    conversation: true,
    allowedCount: 0,
    context: null,
  })

  const emit = defineEmits<{
    'update:auto-approve': [value: boolean]
    'permissions': []
  }>()

  const { t } = useTranslation()
  const switchId = `ai-console-auto-approve-${useId()}`

  const toolsChip = computed(() => props.allowedCount > 0
    ? t('heading.aiConsole.allowed.chip', { count: props.allowedCount })
    : t('heading.aiConsole.allowed.none'))

  const percent = computed(() => Math.max(0, Math.min(100, Math.round(props.context?.percent ?? 0))))
  const compactAt = computed(() => {
    const context = props.context
    return context && context.window > 0 ? Math.round((context.compact_at / context.window) * 100) : 0
  })
  const high = computed(() => Boolean(props.context && props.context.tokens >= props.context.compact_at))
  const tooltipText = computed(() => t('heading.aiConsole.context.tooltip', { percent: percent.value, compactAt: compactAt.value }))

  function format (value: number): string {
    return Number(value || 0).toLocaleString()
  }
</script>

<style lang="scss" scoped>
.ai-conversation-bar {
  gap: 12px 20px;

  // The shell paints every icon dark (`div:not(.status-indicator) .v-icon`); here an icon takes the colour of its text.
  :deep(.v-icon) {
    color: inherit;
  }
}

.ai-conversation-bar__switch label {
  cursor: pointer;
  white-space: nowrap;
}

.ai-conversation-bar__context {
  display: flex;
  align-items: center;
  gap: 6px;
  height: 32px;
  color: var(--v-gray-darken1);
  font-size: 13px;
  font-weight: 600;
  font-variant-numeric: tabular-nums;
  cursor: default;
  white-space: nowrap;

  &:focus-visible {
    outline: 2px solid var(--v-primary-base);
  }

  &--high {
    color: var(--v-warning-base);
  }
}

.ai-conversation-bar__tooltip {
  font-size: 12px;
  line-height: 18px;
}
</style>
