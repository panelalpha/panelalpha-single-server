<template>
  <div
    class="task-details"
    data-testid="tasks-details"
  >
    <dl class="task-details__grid">
      <div
        v-for="field in fields"
        :key="field.key"
        class="task-details__field"
        :data-testid="`tasks-details-${field.key}`"
      >
        <dt class="task-details__label">
          {{ t(field.labelKey, { defaultValue: field.defaultLabel }) }}
        </dt>

        <dd class="task-details__value">
          {{ fieldValue(field) }}
        </dd>
      </div>
    </dl>

    <div
      v-if="task.error"
      class="task-details__error"
      data-testid="tasks-details-error"
    >
      <div class="task-details__label">
        {{ t('tasks.details.error', { defaultValue: 'Error' }) }}
      </div>

      <div class="task-details__error-row">
        <pre class="task-details__error-text">{{ task.error }}</pre>

        <CopyTextButton
          :aria-label="t('tooltip.copy')"
          data-testid="tasks-details-copy"
          :text="task.error"
        />
      </div>
    </div>

    <!-- The task's own output (the Engine's task log), read when the row opens and followed while the task runs. -->
    <div
      class="task-details__log"
      data-testid="tasks-details-log"
    >
      <div class="task-details__label">
        {{ t('tasks.details.log', { defaultValue: 'Log' }) }}
      </div>

      <div
        v-if="logLoading"
        class="task-details__log-note"
        data-testid="tasks-details-log-loading"
      >
        {{ t('tasks.details.logLoading', { defaultValue: 'Loading the log…' }) }}
      </div>

      <div
        v-else-if="logText !== ''"
        class="task-details__error-row"
      >
        <pre
          class="task-details__log-text"
          data-testid="tasks-details-log-text"
        >{{ logText }}</pre>

        <CopyTextButton
          :aria-label="t('tooltip.copy')"
          data-testid="tasks-details-log-copy"
          :text="logText"
        />
      </div>

      <div
        v-else-if="!logError"
        class="task-details__log-note"
        data-testid="tasks-details-log-empty"
      >
        {{ t('tasks.details.logEmpty', { defaultValue: 'This task wrote no log lines.' }) }}
      </div>

      <div
        v-if="logError"
        class="task-details__log-note task-details__log-note--error"
        data-testid="tasks-details-log-error"
      >
        {{ logErrorText }}
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import type { TaskDetailField } from './tasks-table'
  // The details row of an open task: the three dates and the id in a grid, the whole error with a copy button, and the task's log.
  import type { FreeTask } from './tasks.api'
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import { useDateFormat } from '@/shared/time/use-date-format'
  import CopyTextButton from '@/shared/ui/buttons/CopyTextButton.vue'
  import { taskDetails } from './tasks-table'
  import { useTaskLog } from './use-task-log'

  const props = defineProps<{
    task: FreeTask
    now: number
  }>()

  const { t } = useTranslation()
  const formatDate = useDateFormat()

  const fields = computed(() => taskDetails(props.task, props.now))

  const { lines, loading: logLoading, error: logError } = useTaskLog(() => props.task.id, () => props.task.status)
  // One line per log entry; a deploy line keeps its stage in front.
  const logErrorText = computed(() => t('tasks.details.logError', { defaultValue: 'The log could not be read: {{message}}', message: logError.value ?? '' }))
  const logText = computed(() => lines.value.map(line => (line.stage ? `[${line.stage}] ${line.log}` : line.log)).join('\n'))

  function fieldValue (field: TaskDetailField): string {
    if (field.date) {
      return formatDate(field.date, { time: true })
    }
    if (field.textKey) {
      return t(field.textKey, { defaultValue: field.defaultText })
    }
    return field.text ?? '—'
  }
</script>

<style lang="scss" scoped>
// Four columns (two below 976 px), 16 / 24 px apart; label 13 / 18 gray, value 14 / 20.
.task-details__grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 16px 24px;
  margin: 0;
}

.task-details__label {
  font-size: 13px;
  line-height: 18px;
  font-weight: 400;
  color: var(--v-gray-darken1);
}

.task-details__value {
  margin: 0;
  font-size: 14px;
  line-height: 20px;
  color: var(--v-text-darken1);
}

.task-details__error {
  margin-top: 16px;
}

.task-details__error-row {
  display: flex;
  align-items: flex-start;
  gap: 8px;
}

.task-details__error-text {
  flex: 1 1 auto;
  min-width: 0;
  margin: 0;
  font-family: inherit;
  font-size: 14px;
  line-height: 20px;
  color: var(--v-status-error-text);
  white-space: pre-wrap;
  word-break: break-word;
}

.task-details__log {
  margin-top: 16px;
}

.task-details__log-text {
  flex: 1 1 auto;
  min-width: 0;
  max-height: 320px;
  margin: 0;
  overflow: auto;
  font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
  font-size: 13px;
  line-height: 18px;
  color: var(--v-text-darken1);
  white-space: pre-wrap;
  word-break: break-word;
}

.task-details__log-note {
  font-size: 14px;
  line-height: 20px;
  color: var(--v-gray-darken1);

  &--error {
    color: var(--v-status-error-text);
  }
}

@media (max-width: 975.98px) {
  .task-details__grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}
</style>
