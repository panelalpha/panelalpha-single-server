<template>
  <!-- At 375 px the fixed button can cover page controls: it slides away while the page scrolls down and comes back
       on the way up, and the shell keeps a bottom inset (`shell-fab-inset`) so the last controls scroll clear of it. -->
  <div
    class="floating-button"
    :class="{ 'floating-button--hidden': hidden }"
    data-testid="shell-fab-wrap"
  >
    <AppButton
      class="p-2 font-weight-bold"
      data-testid="shell-fab"
      elevation="4"
      kind="primary"
      rounded
      @click="startInstallationProcess"
    >
      <v-icon
        size="24"
      >
        $plus
      </v-icon>
      {{ t('button.instance.add') + ' ' }}
    </AppButton>
  </div>
</template>

<script lang="ts" setup>
  import { useTranslation } from 'i18next-vue'
  import { onBeforeUnmount, onMounted, ref } from 'vue'
  import { emit } from '@/shared/events/app-events'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import { fabHiddenAfterScroll } from './floating-button'

  const { t } = useTranslation()

  const hidden = ref(false)
  let lastY = 0

  function onScroll () {
    const y = window.scrollY
    hidden.value = fabHiddenAfterScroll(lastY, y, hidden.value)
    lastY = y
  }

  onMounted(() => {
    lastY = window.scrollY
    window.addEventListener('scroll', onScroll, { passive: true })
  })
  onBeforeUnmount(() => {
    window.removeEventListener('scroll', onScroll)
  })

  // No services reload, unlike Add new.
  function startInstallationProcess () {
    emit('start-installation-process')
  }
</script>

<style lang="scss" scoped>
.floating-button {
  position: fixed;
  bottom: 16px;
  right: 24px;
  z-index: 99;
  transition: transform 0.2s ease, opacity 0.2s ease;

  &--hidden {
    transform: translateY(calc(100% + 24px));
    opacity: 0;
    pointer-events: none;
  }

  // V2 `.v-btn.v-size--default { font-size: 14px }` (0,2,0) beat `.p-2` (16px); in V4 the size rule is layered and loses to `.p-2`.
  .v-btn {
    font-size: 14px;
    line-height: 24px;
  }
}
</style>
