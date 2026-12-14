<template>
  <div class="service-usage">
    <AppButton
      data-testid="services-usage"
      kind="link"
      size="small"
      @click.prevent="open = true"
    >
      <span class="font-weight-bold">{{ t('heading.hosting.usage.title') }}</span>
    </AppButton>

    <AppDialog
      v-model="open"
      class="plan-usage-dialog"
      overlay
      scroll-lock="mobile"
      transition="custom-dialog-transition"
    >
      <PlanUsageModal
        v-if="open"
        open-service
        :service="hostingService"
        :title="service.plan_name"
        @close="open = false"
      />
    </AppDialog>
  </div>
</template>

<script lang="ts" setup>
  // The modal mounts with the dialog, so its `GET /server-accounts/{id}/usage` runs only when the dialog opens.
  import type { ServiceRow } from './services.types'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref } from 'vue'
  import PlanUsageModal from '@/entities/hosting-account/ui/PlanUsageModal.vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import { usageService } from './service-usage'

  const props = defineProps<{
    service: ServiceRow
  }>()

  const { t } = useTranslation()

  const open = ref(false)
  // One object per row: a new one on every render would make the modal select the first account again.
  const hostingService = computed(() => usageService(props.service))
</script>
