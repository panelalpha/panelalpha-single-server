<template>
  <span
    v-if="column === 'time'"
    class="text-no-wrap"
    data-testid="api-activity-time"
  >{{ formatDate(entry.createdAt, { time: true }) }}</span>

  <span
    v-else-if="column === 'token'"
    class="font-weight-600"
    data-testid="api-activity-token"
  >{{ entryTokenLabel(entry, tokens, t) }}</span>

  <span
    v-else-if="column === 'server'"
    data-testid="api-activity-server"
  >{{ entry.server ?? EMPTY }}</span>

  <span
    v-else-if="column === 'tool'"
    data-testid="api-activity-tool"
    :title="entry.tool ?? undefined"
  >{{ entry.tool ? toolLabel(entry.tool, access, t) : EMPTY }}</span>

  <span
    v-else-if="column === 'project'"
    data-testid="api-activity-project"
  >{{ entry.project ?? EMPTY }}</span>

  <StatusLabel
    v-else-if="column === 'status'"
    data-testid="api-activity-status"
    :status="statusColor(kind, entry.status)"
    :value="statusLabel(kind, entry.status, t)"
  />

  <span
    v-else-if="column === 'error'"
    class="api-activity-cell__error text-error"
    data-testid="api-activity-error"
  >{{ entry.error ?? '' }}</span>

  <StatusLabel
    v-else-if="column === 'method'"
    data-testid="api-activity-method"
    :status="methodColor(entry.method ?? '')"
    :value="entry.method ?? EMPTY"
  />

  <code
    v-else-if="column === 'path'"
    class="api-activity-cell__path"
    data-testid="api-activity-path"
  >{{ entry.path ?? EMPTY }}</code>

  <span
    v-else-if="column === 'operation'"
    data-testid="api-activity-operation"
    :title="entry.operation ?? undefined"
  >{{ entryOperation(entry, access, t) }}</span>

  <span
    v-else-if="column === 'duration'"
    class="text-no-wrap"
    data-testid="api-activity-duration"
  >{{ formatDuration(entry.durationMs) }}</span>
</template>

<script lang="ts" setup>
  import type { ActivityColumn, ActivityEntry } from './api-activity'
  import type { ApiAccess } from '@/entities/api-access/api-access.api'
  import type { AccessToken, ApiKind } from '@/entities/api-access/token-api'
  // One cell of the activity log, the same in the table and in the mobile cards.
  import { useTranslation } from 'i18next-vue'
  import { useDateFormat } from '@/shared/time/use-date-format'
  import StatusLabel from '@/shared/ui/status-label/StatusLabel.vue'
  import { entryOperation, entryTokenLabel, formatDuration, methodColor, statusColor, statusLabel, toolLabel } from './api-activity'

  const EMPTY = '—'

  defineProps<{
    kind: ApiKind
    column: ActivityColumn
    entry: ActivityEntry
    tokens: readonly AccessToken[]
    access: ApiAccess
  }>()

  const { t } = useTranslation()
  const formatDate = useDateFormat()
</script>

<style lang="scss" scoped>
.api-activity-cell__path {
  font-size: 0.8125rem;
  word-break: break-all;
}

.api-activity-cell__error {
  word-break: break-word;
}
</style>
