<template>
  <div class="deploy-logs-actions">
    <DeployCancelAction
      v-if="running"
      v-model:confirming="confirming"
      :cancel-testid="ids.cancel"
      :cancelling="cancelling"
      :confirm-testid="ids.confirm"
      @confirm="emit('cancel-deploy')"
    />

    <v-spacer />

    <AppButton
      v-if="downloadLogId"
      :data-testid="ids.download"
      kind="link"
      :loading="downloading"
      @click="emit('download')"
    >
      <v-icon
        class="mr-1"
        icon="$downloadcloud"
        size="16"
      />

      {{ t('deployLogs.downloadLog') }}
    </AppButton>

    <AppButton
      :data-testid="ids.close"
      :disabled="closeDisabled"
      kind="text"
      @click="emit('close')"
    >
      {{ t('button.close') }}
    </AppButton>
  </div>
</template>

<script lang="ts" setup>
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import DeployCancelAction from './DeployCancelAction.vue'

  const props = withDefaults(defineProps<{
    running: boolean
    cancelling: boolean
    downloadLogId: number | string | null
    downloading: boolean
    closeDisabled?: boolean
    testids?: { cancel?: string, confirm?: string, download?: string, close?: string }
  }>(), {
    closeDisabled: false,
    testids: () => ({}),
  })

  const emit = defineEmits<{
    'cancel-deploy': []
    'download': []
    'close': []
  }>()

  const confirming = defineModel<boolean>('confirming', { default: false })

  const { t } = useTranslation()

  const ids = computed(() => ({
    cancel: props.testids.cancel ?? 'deploy-logs-cancel',
    confirm: props.testids.confirm ?? 'deploy-logs-cancel-confirm',
    download: props.testids.download ?? 'deploy-logs-download',
    close: props.testids.close ?? 'deploy-logs-close',
  }))
</script>

<style lang="scss" scoped>
.deploy-logs-actions {
  display: contents;

  :deep(.v-btn) {
    flex-shrink: 0;
  }

  :deep(.v-btn + .v-btn) {
    margin-left: 8px;
  }
}
</style>
