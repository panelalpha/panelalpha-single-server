<template>
  <div>
    <AdvancedPageLayout :title="text(entry.titleKey)">
      <v-col
        class="pb-2"
        cols="12"
      >
        <TablePreviewShell
          :bone-classes="BONE_CLASSES"
          data-testid="pro-locked-page"
          :headers="headers"
        >
          <EmptyState
            :desc="description"
            :title="cardTitle"
          >
            <template #image>
              <HostingDnsIllustration v-if="feature === 'dns'" />

              <HostingEmailAddressesIllustration v-else />
            </template>

            <template #action>
              <div class="d-flex flex-wrap align-center justify-center ga-4">
                <AppButton
                  data-testid="pro-locked-upgrade"
                  kind="primary"
                  :loading="opening"
                  @click="openOrder"
                >
                  {{ t('upgrade.button', { defaultValue: 'Upgrade' }) }}
                </AppButton>

                <a
                  class="pro-locked__compare"
                  data-testid="pro-locked-compare"
                  :href="PRICING_URL"
                  rel="noopener noreferrer"
                  target="_blank"
                >{{ t('proFeature.comparePlans', { defaultValue: 'Compare Plans' }) }}</a>
              </div>
            </template>
          </EmptyState>
        </TablePreviewShell>
      </v-col>
    </AdvancedPageLayout>
  </div>
</template>

<script lang="ts" setup>
  // The locked DNS Zone and Email Accounts pages of the Community panel: the real table headers of My Server, grey rows and a card with the
  // way to the plans (the grey table and the card are `TablePreviewShell`; the headers, the illustrations and the buttons are here).
  // One view for both, picked by `feature`. It makes no API call of its own. The texts come from the registry (`pro-features.ts`).
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import { dnsHeaders } from '@/views/hosting/dns/dns'
  import HostingDnsIllustration from '@/views/hosting/dns/HostingDnsIllustration.vue'
  import { emailAccountHeaders } from '@/views/hosting/email-addresses/email-accounts'
  import AdvancedPageLayout from '@/views/projects/project/advanced/ui/AdvancedPageLayout.vue'
  import { useUpgradeOrder } from '@/entities/hub/use-upgrade-order'
  import { PRICING_URL, PRO_FEATURES } from '@/shared/pro-features/pro-features'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import EmptyState from '@/shared/ui/empty-state/EmptyState.vue'
  import HostingEmailAddressesIllustration from '@/shared/ui/illustrations/HostingEmailAddressesIllustration.vue'
  import TablePreviewShell from '@/shared/ui/table-preview/TablePreviewShell.vue'

  // `AdvancedView` hands `instance` to every child page. This page does not use it, so it must not fall through to the root element.
  defineOptions({ inheritAttrs: false })

  const props = defineProps<{
    feature: 'dns' | 'email'
  }>()

  const { t: translate } = useTranslation()
  const t = translate as (key: string, options?: Record<string, unknown>) => string

  const { opening, openOrder } = useUpgradeOrder()

  const entry = computed(() => PRO_FEATURES[props.feature])
  const headers = computed(() => props.feature === 'dns' ? dnsHeaders(false) : emailAccountHeaders)
  /** One width class per column (styled below): the shell draws the others 100px wide. */
  const BONE_CLASSES: Record<string, string> = {
    name: 'pro-locked__bone--name',
    ttl: 'pro-locked__bone--ttl',
    type: 'pro-locked__bone--type',
    content: 'pro-locked__bone--content',
    email: 'pro-locked__bone--email',
    usage_quota: 'pro-locked__bone--usage_quota',
    updated_at: 'pro-locked__bone--updated_at',
  }

  /** The registry keeps the English text next to each key. */
  function text (key: string): string {
    return t(key, { defaultValue: entry.value.defaults[key] })
  }

  const cardTitle = computed(() => t('proFeature.lockedPage.title', { feature: text(entry.value.titleKey), defaultValue: '{{feature}} is available in Pro and Business' }))
  const description = computed(() => `${text(entry.value.textKey)} ${t('proFeature.keepsWorking', { defaultValue: 'Everything you use in Community keeps working.' })}`)
</script>

<style lang="scss" scoped>
// The shell's own `.table-preview__bone` is in the rule too, so these widths win over its 100px whatever the style order.
:deep(.table-preview__bone.pro-locked__bone--name) {
  width: 150px;
}

:deep(.table-preview__bone.pro-locked__bone--ttl) {
  width: 48px;
}

:deep(.table-preview__bone.pro-locked__bone--type) {
  width: 56px;
}

:deep(.table-preview__bone.pro-locked__bone--content) {
  width: 220px;
}

:deep(.table-preview__bone.pro-locked__bone--email) {
  width: 180px;
}

:deep(.table-preview__bone.pro-locked__bone--usage_quota) {
  width: 120px;
}

:deep(.table-preview__bone.pro-locked__bone--updated_at) {
  width: 90px;
}

.pro-locked__compare {
  color: var(--v-primary-text);
  font-weight: 700;
  text-decoration: none;

  &:hover,
  &:focus-visible {
    text-decoration: underline;
  }
}
</style>
