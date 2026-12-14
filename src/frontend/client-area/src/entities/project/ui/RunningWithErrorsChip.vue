<template>
  <v-tooltip
    location="bottom"
    max-width="320"
    :offset="12"
    open-delay="150"
    transition="custom-tooltip"
    :z-index="99"
  >
    <template #activator="{ props: activatorProps }">
      <StatusLabel
        v-bind="{ ...$attrs, ...activatorProps }"
        :aria-label="ariaLabel"
        class="running-with-errors-chip"
        icon="$alertwarning"
        status="warning"
        :value="t('message.status.runningWithErrors')"
      />
    </template>

    <div
      class="running-with-errors-chip__tooltip"
      data-testid="running-with-errors-tooltip"
    >
      <p class="mb-0">
        {{ t('tooltip.instance.runningWithErrors') }}
      </p>

      <p
        v-for="warning in warnings"
        :key="warning"
        class="mb-0 mt-1 running-with-errors-chip__warning"
      >
        {{ warning }}
      </p>
    </div>
  </v-tooltip>
</template>

<script lang="ts" setup>
  // A project whose app runs but did not come up cleanly: the label in place of an active project's look, and the Engine's
  // warnings in its tooltip, so the list, the card and the project page say why without opening the deploy log.
  // `class` and `data-testid` land on the chip (`inheritAttrs: false`).
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import StatusLabel from '@/shared/ui/status-label/StatusLabel.vue'

  defineOptions({ inheritAttrs: false })

  const props = withDefaults(defineProps<{
    warnings?: string[]
  }>(), {
    warnings: () => [],
  })

  const { t } = useTranslation()

  // The tooltip exists only while hovered; the label and the warnings stay readable to a screen reader and to a page check.
  const ariaLabel = computed(() => {
    const label = t('message.status.runningWithErrors')
    return props.warnings.length > 0 ? `${label}: ${props.warnings.join(' ')}` : label
  })
</script>

<style lang="scss" scoped>
.running-with-errors-chip__warning {
  white-space: pre-line;
  overflow-wrap: anywhere;
}
</style>
