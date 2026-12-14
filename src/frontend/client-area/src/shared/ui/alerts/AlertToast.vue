<template>
  <v-card
    aria-atomic="true"
    :aria-live="tone.live"
    :class="['alert', `alert--${tone.kind}`]"
    elevation="4"
    :role="tone.role"
    @mouseleave="alertTimeout"
    @mouseover="resetTimeout"
  >
    <div class="alert__icon-box">
      <v-icon
        :color="tone.kind"
        :icon="tone.icon"
        size="20"
      />
    </div>

    <div class="alert__text-box">
      <p class="p-2 font-weight-bold mb-3">
        {{ t(tone.title) }}
      </p>

      <p class="mb-0 p-2">
        <template v-if="message">
          {{ message }}
        </template>

        <template v-else-if="item.html_text">
          <div v-safe-html:rich="item.html_text" />
        </template>

        <template v-else>
          {{ t('message.alertManager.error') }}
        </template>
      </p>
    </div>

    <div class="alert__close-box">
      <AppButton
        :aria-label="t('button.dismiss')"
        kind="icon"
        size="small"
        @click="removeAlert"
      >
        <v-icon
          icon="$close"
          size="16"
        />
      </AppButton>
    </div>
  </v-card>
</template>

<script lang="ts" setup>
  import type { AlertItem } from '@/shared/alerts/alerts.store'
  // One toast of the alert stack, a success or an error. `html_text` is rendered as HTML: callers pass trusted text only.
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import { vSafeHtml } from '@/shared/html/v-safe-html'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import { useAlertTimeout } from './alert-timeout'

  const props = defineProps<{ item: AlertItem }>()
  const emit = defineEmits<{ 'remove-alert': [id: number] }>()

  const { t } = useTranslation()

  const TONES = {
    success: { kind: 'success', live: 'polite', role: 'status', icon: '$checkcircle', title: 'message.alertManager.success' },
    error: { kind: 'error', live: 'assertive', role: 'alert', icon: '$alertwarning', title: 'message.alertManager.error' },
  } as const

  const tone = computed(() => (props.item.success ? TONES.success : TONES.error))
  const message = computed(() => (props.item.success ? props.item.successMessage : props.item.errorMessage))

  function removeAlert () {
    emit('remove-alert', props.item.id)
  }

  const { alertTimeout, resetTimeout } = useAlertTimeout(removeAlert, () => props.item.sticky === true)
</script>

<style lang="scss" scoped>
.alert__text-box {
  white-space: normal;
  max-width: calc(100% - 40px);
}
</style>
