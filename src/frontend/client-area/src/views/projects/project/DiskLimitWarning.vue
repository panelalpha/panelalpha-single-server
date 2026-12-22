<template>
  <AppMessage
    v-if="warning"
    class="disk-limit-warning mt-6"
    data-testid="disk-limit-warning"
    :title="title"
    :variant="warning.suspended ? 'error' : 'warning'"
  >
    {{ text }}
  </AppMessage>
</template>

<script lang="ts" setup>
  // The project's disk-limit episode (`disk_limit`): over the limit with the date it is suspended on, warn only, or
  // suspended for it until it is back under.
  import type { DiskLimitWarning } from '@/entities/project/instance-resource'
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import { formatBytes } from '@/shared/format/format-bytes'
  import { useDateFormat } from '@/shared/time/use-date-format'
  import AppMessage from '@/shared/ui/message/AppMessage.vue'

  const props = defineProps<{
    warning: DiskLimitWarning | null
  }>()

  const { t } = useTranslation()
  const formatDate = useDateFormat()

  const values = computed(() => ({
    usage: formatBytes(props.warning?.usage_bytes ?? null, 1),
    limit: formatBytes(props.warning?.limit_bytes ?? null, 1),
    date: props.warning?.suspend_at ? formatDate(props.warning.suspend_at, { time: true }) : '',
  }))

  const state = computed(() => {
    if (props.warning?.suspended) {
      return 'suspended'
    }
    return props.warning?.suspend_at ? 'over' : 'warnOnly'
  })

  const title = computed(() => t(`message.diskLimit.${state.value}.title`))
  const text = computed(() => t(`message.diskLimit.${state.value}.text`, values.value))
</script>
