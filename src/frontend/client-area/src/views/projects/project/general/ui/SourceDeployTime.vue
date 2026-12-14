<template>
  <v-tooltip
    v-if="validDate"
    close-delay="150"
    location="bottom"
    open-delay="150"
  >
    <template #activator="{ props: activatorProps }">
      <span
        class="source-deploy-time"
        v-bind="activatorProps"
      >{{ fromNow(at) }}</span>
    </template>

    <span>{{ formatDate(at, { time: true }) }}</span>
  </v-tooltip>
</template>

<script lang="ts" setup>
  import { computed } from 'vue'
  // The relative deploy time ("a day ago") with the full panel date in a tooltip, for the Git and Files rows.
  import { fromNow } from '@/shared/time/from-now'
  import { useDateFormat } from '@/shared/time/use-date-format'

  const props = defineProps<{ at: string }>()

  // An empty or unparsable date shows nothing, never "Invalid date".
  const validDate = computed(() => Boolean(props.at) && !Number.isNaN(new Date(props.at).getTime()))

  const formatDate = useDateFormat()
</script>
