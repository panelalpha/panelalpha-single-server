<template>
  <FeatureCard
    :checks="checks"
    data-testid="wizard-hub-card"
    :flag="t('setup.wizard.connect.card.flag', { defaultValue: 'Recommended' })"
    :title="t('setup.wizard.connect.card.title', { defaultValue: 'Connect with PanelAlpha Hub' })"
  >
    <template #flag-icon>
      <FeatureStarIcon />
    </template>

    <template #lead>
      {{ t('setup.wizard.connect.card.lead', { defaultValue: 'Sign in to this panel with your PanelAlpha Hub account.' }) }}
    </template>

    <template #action>
      <AppButton
        block
        class="hub-card__button"
        data-testid="wizard-connect-button"
        :disabled="disabled"
        kind="primary"
        :loading="loading"
        size="large"
        @click="emit('connect')"
      >
        {{ label ?? t('setup.wizard.connect.card.button', { defaultValue: 'Connect with Hub' }) }}
        <WizardExternalLinkIcon class="hub-card__button-icon" />
      </AppButton>
    </template>

    <template #aside>
      <HubDiagram
        :alt="t('setup.wizard.connect.illustration.alt', { defaultValue: 'Your Hub account connected to this server and to your other servers' })"
        testid="wizard-hub-diagram"
      />
    </template>
  </FeatureCard>
</template>

<script lang="ts" setup>
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import { hubBenefits } from '@/entities/hub/hub-benefits'
  import HubDiagram from '@/entities/hub/ui/HubDiagram.vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import FeatureCard from '@/shared/ui/feature-card/FeatureCard.vue'
  import FeatureStarIcon from '@/shared/ui/feature-card/FeatureStarIcon.vue'
  import WizardExternalLinkIcon from './icons/WizardExternalLinkIcon.vue'

  // The card "Connect with Hub" in the frame of `FeatureCard`: the flag, the lead, the four benefits with a hint each and the button on
  // the left, the picture of the Hub on the right, with the large `primary` button of the admin area.
  defineProps<{
    loading?: boolean
    disabled?: boolean
    /** Text of the button once a try failed ("Start again", "Check again"); the default is "Connect with Hub". */
    label?: string
  }>()

  const emit = defineEmits<{ connect: [] }>()

  const { t } = useTranslation()

  // A computed, so the lines and the hints follow a change of language.
  const checks = computed(() => hubBenefits(t))
</script>

<style lang="scss" scoped>
  // The button is the large `primary` one of admin area ("Connect this server", 48px, 5px radius, 16/700, global `legacy/_buttons.scss`);
  // only the link icon after the label is added.
  .hub-card__button-icon {
    margin-left: 8px;
  }
</style>
