<template>
  <EmptyState
    data-testid="billing-empty"
    :desc="desc"
    :title="t('heading.billing.noData.title')"
    variant="intro"
  >
    <template #image>
      <TrialPlanInvoicesIllustration />
    </template>

    <template #action>
      <AppButton
        data-testid="billing-empty-back"
        kind="primary"
        size="x-large"
        :to="preferredSpaBase()"
      >
        <span>
          {{ ' ' + t('button.dashboard.back') + ' ' }}
        </span>
      </AppButton>
    </template>
  </EmptyState>
</template>

<script lang="ts" setup>
  // App links the button to `/instances`, app-lite to `preferredSpaBase`; the port takes app-lite (`preferredSpaBase` is `/projects` in every edition); styles are the global `_noData.scss`.
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import { preferredSpaBase } from '@/shared/session/preferred-spa-base'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import EmptyState from '@/shared/ui/empty-state/EmptyState.vue'
  import TrialPlanInvoicesIllustration from '@/shared/ui/illustrations/TrialPlanInvoicesIllustration.vue'

  /** The trial text invites an upgrade, which would be untrue for a client who already pays. */
  const props = defineProps<{ trial: boolean }>()

  const { t } = useTranslation()

  const desc = computed(() => t(props.trial ? 'heading.billing.noData.text' : 'heading.billing.noData.paidText'))
</script>
