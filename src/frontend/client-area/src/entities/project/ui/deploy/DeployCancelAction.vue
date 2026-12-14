<template>
  <AppButton
    v-if="!confirming"
    v-bind="largeBindings"
    :data-testid="cancelTestid"
    :disabled="cancelling"
    kind="danger"
    @click="confirming = true"
  >
    {{ t('deployLogs.cancelDeploy') }}
  </AppButton>

  <div
    v-else
    :class="large ? 'deploy-cancel-action--x-large' : 'd-flex align-center flex-wrap'"
  >
    <span
      class="text-error p-4"
      :class="large ? 'deploy-cancel-action__question' : 'mr-2'"
    >
      {{ t('deployLogs.cancelConfirmTitle') }}
    </span>

    <AppButton
      v-bind="confirmRowBindings"
      :data-testid="confirmTestid"
      kind="danger"
      :loading="cancelling"
      @click="onConfirm"
    >
      {{ t('button.confirm') }}
    </AppButton>

    <AppButton
      v-bind="confirmRowBindings"
      :disabled="cancelling"
      :kind="large ? 'secondary' : 'text'"
      @click="confirming = false"
    >
      {{ t('button.cancel') }}
    </AppButton>
  </div>
</template>

<script lang="ts" setup>
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'

  const props = withDefaults(defineProps<{
    cancelling: boolean
    size?: 'default' | 'x-large'
    cancelTestid?: string
    confirmTestid?: string
  }>(), {
    size: 'default',
    cancelTestid: 'deploy-logs-cancel',
    confirmTestid: 'deploy-logs-cancel-confirm',
  })

  const emit = defineEmits<{
    confirm: []
  }>()

  const confirming = defineModel<boolean>('confirming', { default: false })

  const { t } = useTranslation()

  const large = computed(() => props.size === 'x-large')

  const largeBindings = computed(() => large.value
    ? { size: 'x-large' as const, width: '210px', class: 'btn-xx-large' }
    : {})

  const confirmRowBindings = computed(() => large.value
    ? largeBindings.value
    : { size: 'small' as const })

  function onConfirm () {
    if (!props.cancelling) {
      emit('confirm')
    }
  }
</script>

<style lang="scss" scoped>
  .deploy-cancel-action--x-large {
    display: contents;
  }

  .deploy-cancel-action__question {
    flex-basis: 100%;
    text-align: center;
  }
</style>
