<template>
  <span
    class="deploy-logs-live-badge"
    :data-testid="testid"
  >
    <span class="deploy-logs-live-badge__dot" />

    {{ t('deployLogs.live') }}
  </span>
</template>

<script lang="ts" setup>
  import { useTranslation } from 'i18next-vue'

  withDefaults(defineProps<{
    testid?: string
  }>(), {
    testid: 'deploy-logs-live',
  })

  const { t } = useTranslation()
</script>

<style lang="scss" scoped>
.deploy-logs-live-badge {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  margin-left: 12px;
  font-size: 11px;
  font-weight: 700;
  // Text in the text-safe brand shade; the dot keeps the brand.
  color: var(--v-primary-darken1);
  text-transform: uppercase;
  letter-spacing: 0.04em;

  &__dot {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: rgb(var(--v-theme-primary));
    animation: deploy-logs-live-badge-pulse 1.2s ease-in-out infinite;
  }
}

@keyframes deploy-logs-live-badge-pulse {
  0%,
  100% {
    opacity: 1;
  }
  50% {
    opacity: 0.35;
  }
}
</style>
