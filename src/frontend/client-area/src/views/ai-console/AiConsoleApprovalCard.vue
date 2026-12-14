<template>
  <section
    ref="root"
    :aria-labelledby="headingId"
    class="ai-approval"
    data-testid="ai-console-approval"
  >
    <header class="ai-approval__head">
      <span class="ai-approval__head-icon">
        <v-icon
          icon="$hand"
          size="18"
        />
      </span>

      <div class="ai-approval__head-text">
        <h3
          :id="headingId"
          class="ai-approval__heading"
        >
          {{ t('heading.aiConsole.approval.title', { count: approvals.length }) }}
        </h3>

        <p class="ai-approval__intro">
          {{ t('heading.aiConsole.approval.intro', { count: approvals.length }) }}
        </p>
      </div>
    </header>

    <ul class="ai-approval__list">
      <li
        v-for="approval in approvals"
        :key="approval.id"
        class="ai-approval__item"
        :class="{ 'ai-approval__item--rejected': multiple && choices[approval.id] === 'reject' }"
        data-testid="ai-console-approval-item"
      >
        <div class="ai-approval__row">
          <div class="ai-approval__text">
            <div class="ai-approval__title">
              <span class="ai-approval__label">{{ labelOf(approval) }}</span>

              <span
                v-for="value in keyArguments(approval.arguments)"
                :key="value"
                class="ai-approval__arg"
              >{{ value }}</span>
            </div>

            <p
              v-if="approval.reason"
              class="ai-approval__reason"
            >
              {{ approval.reason }}
            </p>

            <button
              :aria-expanded="Boolean(details[approval.id])"
              class="ai-approval__details-toggle"
              type="button"
              @click="toggleDetails(approval.id)"
            >
              {{ details[approval.id] ? t('heading.aiConsole.approval.hideDetails') : t('heading.aiConsole.approval.details') }}
              <v-icon
                class="ai-approval__chevron"
                :class="{ 'ai-approval__chevron--open': details[approval.id] }"
                icon="$chevrondown"
                size="14"
              />
            </button>
          </div>

          <div
            v-if="multiple"
            :aria-label="t('heading.aiConsole.approval.choice', { title: titleOf(approval) })"
            class="ai-approval__choice"
            role="group"
          >
            <button
              :aria-pressed="choices[approval.id] === 'approve'"
              class="ai-approval__choice-button ai-approval__choice-button--approve"
              :data-testid="`ai-console-approval-approve-${approval.id}`"
              :disabled="busy"
              type="button"
              @click="choose(approval.id, 'approve')"
            >
              <v-icon
                icon="$check"
                size="14"
              />
              {{ t('button.aiConsole.approve') }}
            </button>

            <button
              v-if="approval.grantable"
              :aria-pressed="choices[approval.id] === 'allow'"
              class="ai-approval__choice-button ai-approval__choice-button--allow"
              :data-testid="`ai-console-approval-allow-${approval.id}`"
              :disabled="busy"
              :title="t('heading.aiConsole.approval.allowForChat', { label: toolOf(approval) })"
              type="button"
              @click="choose(approval.id, 'allow')"
            >
              <v-icon
                icon="$keyIcon"
                size="14"
              />
              {{ t('heading.aiConsole.approval.allowShort') }}
            </button>

            <button
              :aria-pressed="choices[approval.id] === 'reject'"
              class="ai-approval__choice-button ai-approval__choice-button--reject"
              :data-testid="`ai-console-approval-reject-${approval.id}`"
              :disabled="busy"
              type="button"
              @click="openReason(approval.id)"
            >
              <v-icon
                icon="$close"
                size="14"
              />
              {{ t('button.aiConsole.reject') }}
            </button>
          </div>
        </div>

        <pre
          v-if="details[approval.id]"
          class="ai-approval__arguments"
        >{{ prettyArguments(approval.arguments) }}</pre>

        <div
          v-if="multiple && reasonFor === approval.id"
          class="ai-approval__reason-box"
          :data-testid="`ai-console-reject-reason-${approval.id}`"
        >
          <p class="ai-approval__reason-label">
            {{ t('heading.aiConsole.approval.rejectReason.label') }}
          </p>

          <v-textarea
            v-model="draft"
            :aria-label="t('heading.aiConsole.approval.rejectReason.label')"
            auto-grow
            autofocus
            class="ai-approval__textarea"
            :counter="draft.length > MAX_REJECT_REASON - 200 ? MAX_REJECT_REASON : undefined"
            data-testid="ai-console-reject-reason-input"
            density="compact"
            :hide-details="draft.length <= MAX_REJECT_REASON - 200"
            max-rows="6"
            :maxlength="MAX_REJECT_REASON"
            :placeholder="t('heading.aiConsole.approval.rejectReason.placeholder')"
            rows="2"
            variant="outlined"
            @keydown.esc.stop="closeReason"
          />

          <div class="ai-approval__reason-actions">
            <AppButton
              data-testid="ai-console-reject-reason-submit"
              kind="danger"
              size="small"
              @click="confirmOne(approval.id)"
            >
              {{ t('button.aiConsole.reject') }}
            </AppButton>

            <AppButton
              data-testid="ai-console-reject-reason-cancel"
              kind="text"
              size="small"
              @click="closeReason"
            >
              {{ t('button.cancel') }}
            </AppButton>
          </div>
        </div>

        <p
          v-else-if="multiple && choices[approval.id] === 'reject'"
          class="ai-approval__verdict"
        >
          <strong>{{ t('heading.aiConsole.approval.willReject') }}</strong>
          <span v-if="reasons[approval.id]">· “{{ reasons[approval.id] }}”</span>
        </p>

        <p
          v-else-if="multiple && choices[approval.id] === 'allow'"
          class="ai-approval__verdict ai-approval__verdict--allow"
        >
          <strong>{{ t('heading.aiConsole.approval.willAllow', { label: toolOf(approval) }) }}</strong>
        </p>
      </li>
    </ul>

    <div
      v-if="reasonFor === ALL"
      class="ai-approval__reason-box ai-approval__reason-box--all"
      data-testid="ai-console-reject-reason-all"
    >
      <p class="ai-approval__reason-label">
        {{ t('heading.aiConsole.approval.rejectReason.label') }}
      </p>

      <v-textarea
        v-model="draft"
        :aria-label="t('heading.aiConsole.approval.rejectReason.label')"
        auto-grow
        autofocus
        class="ai-approval__textarea"
        :counter="draft.length > MAX_REJECT_REASON - 200 ? MAX_REJECT_REASON : undefined"
        data-testid="ai-console-reject-reason-input"
        density="compact"
        :hide-details="draft.length <= MAX_REJECT_REASON - 200"
        max-rows="6"
        :maxlength="MAX_REJECT_REASON"
        :placeholder="t('heading.aiConsole.approval.rejectReason.placeholder')"
        rows="2"
        variant="outlined"
        @keydown.esc.stop="closeReason"
      />

      <div class="ai-approval__reason-actions">
        <AppButton
          data-testid="ai-console-reject-reason-submit"
          :disabled="busy"
          kind="danger"
          :loading="busy && last === 'reject'"
          size="small"
          @click="rejectAll"
        >
          {{ t('button.aiConsole.reject') }}
        </AppButton>

        <AppButton
          data-testid="ai-console-reject-reason-cancel"
          :disabled="busy"
          kind="text"
          size="small"
          @click="closeReason"
        >
          {{ t('button.cancel') }}
        </AppButton>
      </div>
    </div>

    <div
      v-else
      class="ai-approval__actions"
    >
      <AppButton
        data-testid="ai-console-approve-all"
        :disabled="busy"
        kind="primary"
        :loading="busy && last === 'approve'"
        @click="approveAll"
      >
        <v-icon
          class="mr-1"
          icon="$check"
          size="16"
        />
        {{ multiple ? t('heading.aiConsole.approval.approveAll') : t('button.aiConsole.approve') }}
      </AppButton>

      <AppButton
        v-if="allGrantable"
        class="ai-approval__allow"
        data-testid="ai-console-approve-allow"
        :disabled="busy"
        kind="field"
        :loading="busy && last === 'allow'"
        @click="allowAll"
      >
        <v-icon
          class="mr-1"
          icon="$keyIcon"
          size="16"
        />
        {{ multiple ? t('heading.aiConsole.approval.allowAll') : t('heading.aiConsole.approval.allowForChat', { label: toolOf(approvals[0]!) }) }}
      </AppButton>

      <AppButton
        class="ai-approval__reject"
        data-testid="ai-console-reject-all"
        :disabled="busy"
        kind="text"
        @click="openReason(ALL)"
      >
        {{ multiple ? t('heading.aiConsole.approval.rejectAll') : t('button.aiConsole.reject') }}
      </AppButton>

      <AppButton
        v-if="multiple"
        class="ai-approval__selection"
        data-testid="ai-console-approve-selection"
        :disabled="busy || reasonFor !== null"
        kind="link"
        :loading="busy && last === 'selection'"
        @click="decideSelection"
      >
        {{ t('heading.aiConsole.approval.applySelection') }}
      </AppButton>
    </div>
  </section>
</template>

<script lang="ts" setup>
  // The changes a turn waits for, in plain words: the one loud element of the thread (an amber card). One change: Approve or Reject.
  // More: Approve all, Reject all, or a choice per call (Send my choices). A Reject opens a box for an optional reason ("Tell the agent
  // why or what to do instead"): with one the model reads it and goes on, without one the turn stops. A grantable call (`grantable`)
  // can also be allowed for the rest of the conversation ("Allow shell commands for this chat"): approved, and its tool no longer
  // asks. The decisions, the reasons and the calls to allow go to `POST /approvals` through the `decide` event.
  import type { PendingApproval } from './ai-console.api'
  import { useTranslation } from 'i18next-vue'
  import { computed, nextTick, reactive, ref, useId, useTemplateRef, watch } from 'vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import { approvalTitle, innerToolNames, keyArguments, prettyArguments, toolLabel } from './ai-console-timeline'
  import { MAX_REJECT_REASON } from './ai-console.api'

  const props = defineProps<{
    approvals: PendingApproval[]
    busy: boolean
  }>()

  const emit = defineEmits<{ decide: [decisions: Record<string, boolean>, reasons: Record<string, string>, allow: string[]] }>()

  const { t } = useTranslation()

  /** `reasonFor` of the box under the actions: one reason for every call. */
  const ALL = '*'

  const headingId = `ai-approval-${useId()}`
  type Choice = 'approve' | 'allow' | 'reject'

  const choices = reactive<Record<string, Choice>>({})
  const reasons = reactive<Record<string, string>>({})
  const details = reactive<Record<string, boolean>>({})
  const reasonFor = ref<string | null>(null)
  const draft = ref('')
  const last = ref<'approve' | 'allow' | 'reject' | 'selection' | null>(null)

  const multiple = computed(() => props.approvals.length > 1)
  const allGrantable = computed(() => props.approvals.length > 0 && props.approvals.every(approval => approval.grantable === true))

  watch(() => props.approvals.map(approval => approval.id), ids => {
    for (const id of ids) {
      choices[id] ??= 'approve'
    }
  }, { immediate: true })

  function titleOf (approval: PendingApproval): string {
    return approvalTitle(approval, (key, options) => t(key, options))
  }

  function labelOf (approval: PendingApproval): string {
    const names = innerToolNames(approval.tool, approval.arguments)
    const label = [...new Set(names.map(name => toolLabel(name, (key, options) => t(key, options))))].join(', ')
    return label.charAt(0).toUpperCase() + label.slice(1)
  }

  /** The tool a grant allows, in plain words ("shell commands"). */
  function toolOf (approval: PendingApproval): string {
    return labelOf(approval).toLowerCase()
  }

  function toggleDetails (id: string): void {
    details[id] = !details[id]
  }

  const root = useTemplateRef<HTMLElement>('root')

  function openReason (id: string): void {
    reasonFor.value = id
    draft.value = id === ALL ? '' : (reasons[id] ?? '')
    // The box opens under the card's last line, often behind the composer's edge: bring it into view.
    void nextTick(() => {
      const box = root.value?.querySelector('.ai-approval__reason-box')
      if (box && typeof box.scrollIntoView === 'function') {
        box.scrollIntoView({ block: 'nearest', behavior: 'smooth' })
      }
    })
  }

  function closeReason (): void {
    reasonFor.value = null
    draft.value = ''
  }

  function choose (id: string, value: Exclude<Choice, 'reject'>): void {
    choices[id] = value
    reasons[id] = ''
    if (reasonFor.value === id) {
      closeReason()
    }
  }

  /** The per-call box: the call will be rejected, with the reason typed (if any). */
  function confirmOne (id: string): void {
    choices[id] = 'reject'
    reasons[id] = draft.value.trim()
    closeReason()
  }

  function reasonsOf (ids: string[]): Record<string, string> {
    return Object.fromEntries(ids.filter(id => reasons[id]).map(id => [id, reasons[id]!]))
  }

  function approveAll (): void {
    last.value = 'approve'
    emit('decide', Object.fromEntries(props.approvals.map(approval => [approval.id, true])), {}, [])
  }

  /** Approves every call and allows its tool for the conversation (shown only when every call may be allowed). */
  function allowAll (): void {
    last.value = 'allow'
    const ids = props.approvals.map(approval => approval.id)
    emit('decide', Object.fromEntries(ids.map(id => [id, true])), {}, ids)
  }

  function rejectAll (): void {
    last.value = 'reject'
    const reason = draft.value.trim()
    const ids = props.approvals.map(approval => approval.id)
    emit('decide', Object.fromEntries(ids.map(id => [id, false])), reason === '' ? {} : Object.fromEntries(ids.map(id => [id, reason])), [])
  }

  function decideSelection (): void {
    last.value = 'selection'
    const decisions = Object.fromEntries(props.approvals.map(approval => [approval.id, choices[approval.id] !== 'reject']))
    const allow = props.approvals.filter(approval => approval.grantable === true && choices[approval.id] === 'allow').map(approval => approval.id)
    emit('decide', decisions, reasonsOf(Object.keys(decisions).filter(id => decisions[id] === false)), allow)
  }
</script>

<style lang="scss" scoped>
// The shell paints every icon dark (`div:not(.status-indicator) .v-icon`); here an icon takes the colour of its text.
.ai-approval :deep(.v-icon) {
  color: inherit;
}

// The loud element of the thread: an amber accent on the left, a faint amber tint, the actions at the bottom.
.ai-approval {
  margin: 8px 0 24px var(--ai-gutter, 0);
  padding: 16px 18px 18px;
  border: 1px solid var(--v-gray-lighten4);
  border-inline-start: 4px solid var(--v-warning-base);
  border-radius: 14px;
  background: var(--v-ai-console-approval-bg);
}

.ai-approval__head {
  display: flex;
  align-items: flex-start;
  gap: 12px;
}

.ai-approval__head-icon {
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 32px;
  height: 32px;
  border-radius: 50%;
  background: var(--v-warning-lighten5);
  color: var(--v-warning-base);
}

.ai-approval__head-text {
  min-width: 0;
}

.ai-approval__heading {
  margin: 0;
  color: var(--v-text-darken1);
  font-size: 16px;
  font-weight: 800;
  line-height: 22px;
}

.ai-approval__intro {
  margin: 2px 0 0;
  color: var(--v-gray-darken1);
  font-size: 14px;
  line-height: 20px;
}

.ai-approval__list {
  margin: 14px 0 0;
  padding: 0;
  border: 1px solid var(--v-gray-lighten4);
  border-radius: 12px;
  background: var(--v-sheet-surface);
  list-style: none;
}

.ai-approval__item {
  padding: 12px 14px;
  transition: opacity 0.15s ease;

  & + & {
    border-top: 1px solid var(--v-gray-lighten4);
  }
}

.ai-approval__row {
  display: flex;
  align-items: flex-start;
  gap: 12px;
}

.ai-approval__text {
  flex: 1 1 auto;
  min-width: 0;
}

.ai-approval__title {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.ai-approval__label {
  color: var(--v-text-darken1);
  font-size: 15px;
  font-weight: 700;
  line-height: 22px;
  overflow-wrap: anywhere;
}

.ai-approval__item--rejected .ai-approval__label {
  color: var(--v-gray-darken1);
  text-decoration: line-through;
}

.ai-approval__arg {
  padding: 1px 8px;
  border-radius: 6px;
  background: var(--v-gray-lighten5);
  color: var(--v-text-darken1);
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 12.5px;
  line-height: 20px;
  overflow-wrap: anywhere;
}

.ai-approval__reason {
  margin: 4px 0 0;
  color: var(--v-text-base);
  font-size: 14px;
  line-height: 20px;
}

.ai-approval__details-toggle {
  display: inline-flex;
  align-items: center;
  gap: 2px;
  margin-top: 6px;
  padding: 2px 0;
  border-radius: 4px;
  color: var(--v-gray-darken1);
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;

  &:hover {
    color: var(--v-text-base);
  }

  &:focus-visible {
    outline: 2px solid var(--v-primary-base);
  }
}

.ai-approval__chevron {
  transition: transform 0.15s ease;

  &--open {
    transform: rotate(180deg);
  }
}

.ai-approval__arguments {
  max-height: 240px;
  margin: 8px 0 0;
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

// Approve | Reject of one call (more than one waits): a two-button switch.
.ai-approval__choice {
  display: inline-flex;
  flex-shrink: 0;
  padding: 2px;
  border: 1px solid var(--v-gray-lighten4);
  border-radius: 10px;
  background: var(--v-gray-lighten5);
}

.ai-approval__choice-button {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  height: 28px;
  padding: 0 10px;
  border-radius: 8px;
  color: var(--v-gray-darken1);
  font-size: 13px;
  font-weight: 600;
  cursor: pointer;
  transition: background-color 0.12s ease, color 0.12s ease;

  &:hover:not(:disabled) {
    color: var(--v-text-base);
  }

  &:focus-visible {
    outline: 2px solid var(--v-primary-base);
  }

  &:disabled {
    cursor: default;
    opacity: 0.6;
  }

  &--approve[aria-pressed='true'] {
    background: var(--v-sheet-surface);
    color: var(--v-primary-base);
  }

  &--allow[aria-pressed='true'] {
    background: var(--v-sheet-surface);
    color: var(--v-primary-base);
  }

  &--reject[aria-pressed='true'] {
    background: var(--v-sheet-surface);
    color: var(--v-error-base);
  }
}

.ai-approval__reason-box {
  margin-top: 12px;

  &--all {
    margin-top: 14px;
  }
}

.ai-approval__reason-label {
  margin: 0 0 6px;
  color: var(--v-text-darken1);
  font-size: 14px;
  font-weight: 600;
  line-height: 20px;
}

.ai-approval__textarea {
  background: var(--v-sheet-surface);

  :deep(textarea) {
    font-size: 14px;
    line-height: 1.5;
  }
}

.ai-approval__reason-actions {
  display: flex;
  gap: 8px;
  margin-top: 8px;
}

.ai-approval__verdict {
  margin: 8px 0 0;
  color: var(--v-error-base);
  font-size: 13px;
  line-height: 18px;
  overflow-wrap: anywhere;

  strong {
    color: var(--v-error-base);
    font-weight: 700;
  }

  &--allow strong {
    color: var(--v-primary-base);
  }

  span {
    color: var(--v-gray-darken1);
  }
}

.ai-approval__actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
  margin-top: 16px;
}

.ai-approval__allow.v-btn {
  background: var(--v-sheet-surface);
}

// "Reject" is the outlined twin of "Approve", in the text colour (the gray outline kind is too faint on the tint).
.ai-approval__reject.v-btn {
  border: 1px solid var(--v-gray-lighten3);
  background: var(--v-sheet-surface);
}

.ai-approval__selection {
  margin-inline-start: auto;
}

@media (max-width: 575px) {
  .ai-approval {
    padding: 14px;
  }

  .ai-approval__row {
    flex-direction: column;
  }
}
</style>
