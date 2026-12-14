<template>
  <AppDialog
    v-model="open"
    :persistent="opening"
    scroll-lock="mobile"
    transition="custom-dialog-transition"
    @after-leave="restoreFocus"
  >
    <basic-modal
      v-if="feature"
      :buttons="buttons"
      class="pro-feature-modal"
      :class="feature.highlights ? 'card-width-640' : 'card-width-560'"
      color="primary"
      data-testid="pro-feature-modal"
      :icon="feature.icon"
      :submitting="opening"
      :title="title"
      @button-click="onButton"
      @modal-close="close"
    >
      <template #custom>
        <ProFeatureDetails
          :feature="feature"
          :preview="preview"
        />
      </template>
    </basic-modal>
  </AppDialog>
</template>

<script lang="ts" setup>
  import type { ProFeatureKey } from '@/shared/pro-features/pro-features'
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import { useTranslation } from 'i18next-vue'
  // The teaser of a paid feature the Community panel does not have. A locked control emits `pro-feature-open` with the feature key;
  // "Upgrade" leaves for the order page on PanelAlpha.
  import { computed, ref } from 'vue'
  import { useUpgradeOrder } from '@/entities/hub/use-upgrade-order'
  import { useAppEvent } from '@/shared/events/app-events'
  import { PRO_FEATURES } from '@/shared/pro-features/pro-features'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'
  import adminAreaPreview from './assets/admin-area-preview.webp'
  import ProFeatureDetails from './ProFeatureDetails.vue'
  import { takeUpgradeRequest, UPGRADE_TEASER } from './upgrade-request'

  // The screenshot of a teaser that has a grid of items. The image is light in both themes.
  const previews: Partial<Record<ProFeatureKey, string>> = {
    'admin-area': adminAreaPreview,
  }

  const open = ref(false)
  const key = ref<ProFeatureKey | null>(null)

  const { t: translate } = useTranslation()
  const t = translate as (key: string, options?: Record<string, unknown>) => string
  const { opening, openOrder } = useUpgradeOrder()

  // The dialog opens from an event, so it has no activator and Vuetify cannot return the focus: keep the control that had it.
  let returnFocusTo: HTMLElement | null = null

  useAppEvent('pro-feature-open', featureKey => {
    takeUpgradeRequest()
    returnFocusTo = document.activeElement instanceof HTMLElement ? document.activeElement : null
    key.value = featureKey
    open.value = true
  })

  // A direct `/upgrade` before the modal was mounted (cold start): it opens now.
  if (takeUpgradeRequest()) {
    key.value = UPGRADE_TEASER
    open.value = true
  }

  function restoreFocus (): void {
    if (returnFocusTo?.isConnected) {
      returnFocusTo.focus()
    }
    returnFocusTo = null
  }

  const feature = computed(() => key.value ? PRO_FEATURES[key.value] : null)

  const preview = computed(() => key.value ? previews[key.value] : undefined)

  const title = computed(() => feature.value ? t(feature.value.titleKey, { defaultValue: feature.value.defaults[feature.value.titleKey] }) : '')

  const buttons = computed<ModalButton[]>(() => [
    {
      id: 'upgrade',
      label: t('upgrade.button', { defaultValue: 'Upgrade' }),
      color: 'primary',
      testId: 'pro-feature-upgrade',
      loadingLabel: t('upgrade.opening'),
    },
    {
      id: 'cancel',
      label: t('proFeature.notNow', { defaultValue: 'Not Now' }),
      color: 'normal',
      type: 'cancel',
      testId: 'pro-feature-cancel',
      disabled: opening.value,
    },
  ])

  function close () {
    if (!opening.value) {
      open.value = false
    }
  }

  function onButton (id: string): void {
    if (id === 'upgrade') {
      void openOrder()
      return
    }
    close()
  }
</script>
