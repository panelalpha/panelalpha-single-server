<template>
  <AppMessage
    v-if="instance?.runningWithErrors"
    class="running-with-errors-warning mt-6"
    data-testid="running-with-errors-warning"
    :title="t('message.status.runningWithErrors')"
    variant="warning"
  >
    <p class="mb-0">
      {{ t('tooltip.instance.runningWithErrors') }}
    </p>

    <ul
      v-if="instance.statusWarnings.length > 0"
      class="running-with-errors-warning__list mt-1 mb-0"
    >
      <li
        v-for="warning in instance.statusWarnings"
        :key="warning"
        data-testid="running-with-errors-warning-item"
      >
        {{ warning }}
      </li>
    </ul>
  </AppMessage>
</template>

<script lang="ts" setup>
  // A project whose app runs but did not come up cleanly (`display_status` is `running_with_errors`): the Engine's warnings in
  // the page itself, on every project tab, so they are read without hovering the label. Certificate warnings never reach
  // `status_warnings` (the panel keeps them in the `ssl` block), and a suspended project is never running with errors.
  import type { InstanceResource } from '@/entities/project/instance-resource'
  import { useTranslation } from 'i18next-vue'
  import AppMessage from '@/shared/ui/message/AppMessage.vue'

  defineProps<{
    instance: Pick<InstanceResource, 'runningWithErrors' | 'statusWarnings'> | null
  }>()

  const { t } = useTranslation()
</script>

<style lang="scss" scoped>
.running-with-errors-warning__list {
  padding-left: 20px;

  li {
    white-space: pre-line;
    overflow-wrap: anywhere;
  }
}
</style>
