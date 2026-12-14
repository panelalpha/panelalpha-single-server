<template>
  <p
    class="deploy-logs-live-hint mb-4"
    data-testid="deploy-logs-live-hint"
  >
    {{ t('deployLogs.liveHint') }}
  </p>
</template>

<script lang="ts" setup>
  import { useTranslation } from 'i18next-vue'

  const { t } = useTranslation()
</script>

<style lang="scss" scoped>
.deploy-logs-live-hint {
  max-width: 480px;
  font-size: 13px;
  color: var(--v-gray-darken1);
}
</style>
