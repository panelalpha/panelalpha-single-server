<template>
  <div
    class="ai-permissions"
    data-testid="ai-console-permissions"
  >
    <PageTitle
      :title="t('heading.aiConsole.permissions.title')"
      variant="project"
    />

    <v-container class="pt-0">
      <section class="ai-permissions__card">
        <div class="ai-permissions__row">
          <div class="ai-permissions__text">
            <label
              class="ai-permissions__label"
              :for="switchId"
            >{{ t('heading.aiConsole.autoApprove.label') }}</label>

            <p
              class="ai-permissions__hint"
              :class="{ 'ai-permissions__hint--on': autoApprove }"
              data-testid="ai-console-auto-approve-hint"
            >
              <v-icon
                v-if="autoApprove"
                class="mr-1"
                icon="$alertwarning"
                size="16"
              />
              {{ t('heading.aiConsole.autoApprove.hint') }}
            </p>
          </div>

          <AppSwitch
            :id="switchId"
            class="flex-grow-0"
            data-testid="ai-console-permissions-auto-approve"
            :disabled="saving"
            kind="toggle"
            :model-value="autoApprove"
            @update:model-value="emit('update:auto-approve', Boolean($event))"
          />
        </div>
      </section>

      <section
        class="ai-permissions__card mt-6"
        data-testid="ai-console-allowed-list"
      >
        <h6 class="ai-permissions__heading">
          {{ t('heading.aiConsole.allowed.title') }}
        </h6>

        <p class="ai-permissions__hint">
          {{ t('heading.aiConsole.allowed.desc') }}
        </p>

        <p
          v-if="grants.length === 0"
          class="ai-permissions__empty p-3 gray-text"
          data-testid="ai-console-allowed-empty"
        >
          {{ t('heading.aiConsole.allowed.empty') }}
        </p>

        <ul
          v-else
          class="ai-permissions__list"
        >
          <li
            v-for="grant in grants"
            :key="grant.tool"
            class="ai-permissions__grant"
            :data-testid="`ai-console-allowed-row-${stripMcpPrefix(grant.tool)}`"
          >
            <span class="ai-permissions__tool">
              {{ labelOf(grant.tool) }}
              <code>{{ stripMcpPrefix(grant.tool) }}</code>
            </span>

            <span
              class="ai-permissions__when p-4 gray-text"
              :title="grant.granted_at ? formatDate(grant.granted_at, { time: true }) : undefined"
            >{{ grantedText(grant) }}</span>

            <AppButton
              :aria-label="t('heading.aiConsole.allowed.revoke', { label: labelOf(grant.tool) })"
              :data-testid="`ai-console-allowed-revoke-${stripMcpPrefix(grant.tool)}`"
              :disabled="revoking === grant.tool"
              kind="row-action"
              size="x-small"
              :tooltip="t('heading.aiConsole.allowed.revoke', { label: labelOf(grant.tool) })"
              @click="emit('revoke', grant.tool)"
            >
              <v-icon
                icon="$close"
                size="16"
              />
            </AppButton>
          </li>
        </ul>
      </section>
    </v-container>
  </div>
</template>

<script lang="ts" setup>
  // The Permissions tab of a conversation: the user's Auto-approve switch (every chat of theirs: deletes and shell commands run without
  // asking) and the tools allowed in this chat ("Allow for this chat" on an approval card), each with when it was allowed and × to stop
  // allowing it (the agent asks again before it runs it). A grant from before the times were kept shows "–".
  import type { ToolGrant } from './ai-console.api'
  import { useTranslation } from 'i18next-vue'
  import { useId } from 'vue'
  import { fromNow } from '@/shared/time/from-now'
  import { useDateFormat } from '@/shared/time/use-date-format'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import AppSwitch from '@/shared/ui/buttons/AppSwitch.vue'
  import PageTitle from '@/shared/ui/title-row/PageTitle.vue'
  import { stripMcpPrefix, toolLabel } from './ai-console-timeline'

  withDefaults(defineProps<{
    autoApprove: boolean
    saving?: boolean
    grants?: ToolGrant[]
    /** The tool whose revoke is on its way. */
    revoking?: string | null
  }>(), {
    saving: false,
    grants: () => [],
    revoking: null,
  })

  const emit = defineEmits<{
    'update:auto-approve': [value: boolean]
    'revoke': [tool: string]
  }>()

  const { t } = useTranslation()
  const formatDate = useDateFormat()
  const switchId = `ai-console-permissions-auto-approve-${useId()}`

  function labelOf (tool: string): string {
    const label = toolLabel(stripMcpPrefix(tool), (key, options) => t(key, options))
    return label.charAt(0).toUpperCase() + label.slice(1)
  }

  function grantedText (grant: ToolGrant): string {
    return grant.granted_at ? t('heading.aiConsole.allowed.grantedAt', { time: fromNow(grant.granted_at) }) : '–'
  }
</script>

<style lang="scss" scoped>
// The shell paints every icon dark (`div:not(.status-indicator) .v-icon`); here an icon takes the colour of its text.
.ai-permissions :deep(.v-icon) {
  color: inherit;
}

.ai-permissions__card {
  max-width: 760px;
  padding: 20px 24px;
  border: 1px solid var(--v-gray-lighten4);
  border-radius: 12px;
  background: var(--v-sheet-surface);
}

.ai-permissions__row {
  display: flex;
  align-items: flex-start;
  gap: 16px;
}

.ai-permissions__text {
  flex: 1 1 auto;
  min-width: 0;
}

.ai-permissions__label,
.ai-permissions__heading {
  display: block;
  margin: 0;
  color: var(--v-text-darken1);
  font-size: 16px;
  font-weight: 700;
  line-height: 24px;
}

.ai-permissions__label {
  cursor: pointer;
}

.ai-permissions__hint {
  margin: 4px 0 0;
  color: var(--v-gray-darken1);
  font-size: 14px;
  line-height: 20px;

  &--on {
    color: var(--v-warning-base);
  }
}

.ai-permissions__empty {
  margin: 16px 0 0;
}

.ai-permissions__list {
  margin: 12px 0 0;
  padding: 0;
  list-style: none;
}

.ai-permissions__grant {
  display: flex;
  align-items: center;
  gap: 12px;
  min-height: 48px;
  border-top: 1px solid var(--v-gray-lighten4);
}

.ai-permissions__tool {
  flex: 1 1 auto;
  min-width: 0;
  overflow: hidden;
  color: var(--v-text-darken1);
  font-size: 14px;
  font-weight: 600;
  line-height: 20px;
  text-overflow: ellipsis;
  white-space: nowrap;

  code {
    margin-inline-start: 6px;
    color: var(--v-gray-darken1);
    font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
    font-size: 12px;
    font-weight: 400;
  }
}

.ai-permissions__when {
  flex-shrink: 0;
  white-space: nowrap;
}

@media (max-width: 575.98px) {
  .ai-permissions__card {
    padding: 16px;
  }
}
</style>
