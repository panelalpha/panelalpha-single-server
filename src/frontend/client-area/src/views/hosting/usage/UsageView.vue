<template>
  <div>
    <UsageCard />
    <GraphsCard />
  </div>
</template>

<script lang="ts" setup>
  // The server rings and graphs need no service. The title and the admin button live in the hosting frame head (`HostingView`).
  import type { HostingService } from '@/views/hosting/hosting.types'
  import GraphsCard from './GraphsCard.vue'
  import UsageCard from './UsageCard.vue'

  // The frame hands every page the selected service; Usage does not read it.
  defineProps<{
    service?: HostingService
  }>()
</script>
