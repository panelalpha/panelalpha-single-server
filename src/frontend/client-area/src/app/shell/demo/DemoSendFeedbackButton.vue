<template>
  <AppButton
    class="demo-feedback"
    color="warning"
    data-testid="shell-demo-feedback"
    :href="DEMO_FEEDBACK_MAILTO"
    kind="primary"
    rounded
    :size="mobile ? 'default' : 'x-large'"
  >
    <v-icon class="mr-2">$mail</v-icon>
    <span class="font-weight-600">Send Us Your Feedback</span>
  </AppButton>
</template>

<script lang="ts" setup>
  import { useDisplay } from 'vuetify'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import { DEMO_FEEDBACK_MAILTO } from './demo-shell'

  const { mobile } = useDisplay()
</script>

<style lang="scss" scoped>
// Legacy placement: bottom right, left of the page on a tablet, above the floating Add Project button on a phone.
.demo-feedback {
  position: fixed;
  bottom: 32px;
  right: 26px;
  z-index: 99;

  @media (max-width: 1263px) {
    left: 24px;
    right: unset;
    bottom: 16px;
  }

  @media (max-width: 460px) {
    left: unset;
    right: 24px;
    bottom: 64px;
  }
}
</style>
