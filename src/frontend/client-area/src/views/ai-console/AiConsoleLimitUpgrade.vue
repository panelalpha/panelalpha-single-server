<template>
  <AppButton
    v-if="offered"
    class="ai-limit-upgrade"
    data-testid="ai-console-limit-upgrade"
    kind="secondary"
    :loading="opening"
    size="small"
    @click="openOrder"
  >
    <v-icon
      class="ai-limit-upgrade__icon mr-1"
      size="16"
    >
      $upgradeIcon
    </v-icon>
    {{ t('upgrade.button') }}
  </AppButton>
</template>

<script lang="ts" setup>
  // The free PanelAlpha AI's spent limit offers the Community panel's "Upgrade" (the backend's `upgrade`): the order page on
  // PanelAlpha. Shown only where the shell offers it (`showUpgrade`: Community,
  // no demo), so a paid edition's client, told to ask the administrator, never sees it.
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import { useUpgradeOrder } from '@/entities/hub/use-upgrade-order'
  import { showUpgrade } from '@/shared/session/home-access'
  import { useSessionStore } from '@/shared/session/session.store'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'

  const { t } = useTranslation()
  const session = useSessionStore()
  const { opening, openOrder } = useUpgradeOrder()

  const offered = computed(() => showUpgrade(session.home))
</script>

<style lang="scss" scoped>
.ai-limit-upgrade.v-btn {
  margin-top: 10px;
}

// The icon wraps its inline svg in a `div`; without `block` the baseline gap lifts it (as the navbar's Upgrade).
.ai-limit-upgrade__icon :deep(svg) {
  display: block;
}
</style>
