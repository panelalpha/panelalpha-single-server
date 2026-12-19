<template>
  <!-- The boot `GET /home` failed: no shell without its settings, only the connection-error page (`connection-error.ts`). -->
  <v-app v-if="homeConnectionFailed">
    <ConnectionErrorView />
  </v-app>

  <router-view v-else-if="route.meta.standalone === true" />

  <v-app
    v-else
    :key="appKey"
    :class="{ 'disable-shadow': themeStore.style.disableShadows, 'has-shell-footer': shellFooter, 'has-fab': floatingButton }"
  >
    <AppNavbar v-if="displayNavbar && readyToRender" />
    <NewInstanceFloatingButton v-if="floatingButton" />

    <v-main v-if="readyToRender">
      <TrialInfoBox v-if="displayNavbar" />
      <AlertManager />

      <div data-testid="shell-routed-view">
        <router-view />
      </div>

      <DemoSendFeedbackButton v-if="demoPanel" />

      <DemoFooter v-if="displayNavbar && demoPanel" />

      <!-- With the floating Add Project button the page keeps room under its last controls, so they scroll clear of it. -->
      <div
        v-else-if="displayNavbar"
        class="w-100"
        :class="showFloatingButton(displayNavbar, mobile) ? 'shell-fab-inset' : 'mt-10'"
        data-testid="shell-bottom-inset"
      />
    </v-main>

    <TrialExpiredModal v-model="trialExpiredOpen" />

    <StyleManagerMenu
      v-if="styleManagerRole"
      :reseller="styleManagerRole === 'reseller'"
    />

    <OnboardingModalWrapper />

    <!-- The access details popup every "Open Project" and project address click can show (`access-details-popup.store`). -->
    <AccessDetailsPopup />

    <AppFooter
      v-if="shellFooter"
      @language-changed="refreshApp"
    />
  </v-app>
</template>

<script lang="ts" setup>
  import { computed, defineAsyncComponent, onScopeDispose, ref, watch } from 'vue'
  import { useRoute } from 'vue-router'
  import { useDisplay } from 'vuetify'
  import { i18next } from '@/app/i18n'
  import { homeConnectionFailed } from '@/app/router/connection-error'
  import { updateDocumentTitle } from '@/app/router/document-title'
  import ConnectionErrorView from '@/views/connection-error/ConnectionErrorView.vue'
  import OnboardingModalWrapper from '@/views/onboarding/OnboardingModalWrapper.vue'
  import { useOnboardingEvents } from '@/views/onboarding/use-onboarding-events'
  import { useRetryInstall } from '@/views/onboarding/use-retry-install'
  import { resolveStyleManagerRole } from '@/views/style-manager/style-manager-rules'
  import AccessDetailsPopup from '@/entities/project/ui/app-credentials/AccessDetailsPopup.vue'
  import { useAppEvent } from '@/shared/events/app-events'
  import { resolveBootLanguage } from '@/shared/session/resolve-boot-language'
  import { useSessionStore } from '@/shared/session/session.store'
  import { useThemeStore } from '@/shared/theme/theme.store'
  import AlertManager from '@/shared/ui/alerts/AlertManager.vue'
  import { rememberStartLanguage } from '@/shared/ui/language/apply-language'
  import { injectCustomCode } from './shell/app-head'
  import AppFooter from './shell/AppFooter.vue'
  import { isDemoPanel } from './shell/demo/demo-shell'
  import DemoFooter from './shell/demo/DemoFooter.vue'
  import DemoSendFeedbackButton from './shell/demo/DemoSendFeedbackButton.vue'
  import { onFirstHomeHydration } from './shell/first-hydration'
  import AppNavbar from './shell/navbar/AppNavbar.vue'
  import { showFloatingButton } from './shell/navbar/navbar-rules'
  import NewInstanceFloatingButton from './shell/NewInstanceFloatingButton.vue'
  import { useShellSessionLifecycle } from './shell/session-lifecycle'
  import { useThemeSync } from './shell/theme/theme-sync'
  import { useTrialExpiredModal } from './shell/trial/trial-expired-modal'
  import TrialExpiredModal from './shell/trial/TrialExpiredModal.vue'
  import TrialInfoBox from './shell/trial/TrialInfoBox.vue'

  const route = useRoute()
  // The Style Manager drawer and its editors render for a reseller or an admin only: their own chunk.
  const StyleManagerMenu = defineAsyncComponent(() => import('@/views/style-manager/StyleManagerMenu.vue'))

  const session = useSessionStore()
  const themeStore = useThemeStore()
  const { mobile } = useDisplay()

  // Standalone routes (SSO login) render bare into #app without v-app, like legacy before Vue mounts.
  const displayNavbar = computed(() => route.meta.displayNavbar === true)
  // The mobile Add Project button; `has-fab` keeps the end of the page (the last card, the footer's language switch) clear of it.
  const floatingButton = computed(() => showFloatingButton(displayNavbar.value, mobile.value, route.meta.hideFloatingButton === true))

  // The public demo's feedback button and footer (legacy `App.vue`).
  const demoPanel = computed(() => isDemoPanel(session.home))

  // The footer of the signed-in shell; a route can hide it (`meta.hideShellFooter`: the first-run wizard is a full page of its own).
  const shellFooter = computed(() => !!session.home?.user && route.meta.hideShellFooter !== true)

  // `readyToRender` starts true; `OnboardingModalWrapper` toggles it through `app-ready-to-render`.
  const readyToRender = ref(true)
  useAppEvent('app-ready-to-render', ready => {
    readyToRender.value = ready
  })

  // The footer's language change remounts the whole frame (`key++` on `v-app`). The watchers
  // below live in this setup, outside the keyed `v-app`, so the remount does not run them again.
  const appKey = ref(0)
  function refreshApp () {
    appKey.value += 1
  }

  // Brand theme: `/home` and `localStorage.theme` into `theme.store`, then Vuetify dark mode and the body class from it.
  useThemeSync(() => route.meta.forceLightTheme === true)

  // The Style Manager drawer for a reseller or an admin, nobody else.
  const styleManagerRole = computed(() => resolveStyleManagerRole(session.home))

  // Apply boot language after /home (user.language → default_language → en).
  watch(
    () => session.home,
    home => {
      const lang = resolveBootLanguage(home)
      if (home) {
        // The next cold start loads this translation first (`readStartLanguage` in `i18n.ts`).
        rememberStartLanguage(lang)
      }
      if (lang !== i18next.language) {
        void i18next.changeLanguage(lang)
      }
      updateDocumentTitle(route, home)
    },
    { immediate: true },
  )

  // Custom code on the first `/home` (also on the login screen) ...
  onFirstHomeHydration(() => session.home, home => {
    injectCustomCode(home.app)
  })

  // ... and `TrialExpiredModal.open()` when that first `/home` has an expired trial (cold start only, not after a sign-in).
  const trialExpiredOpen = useTrialExpiredModal(() => session.home)

  // The one shell watcher on `session.user` (outside the keyed `v-app`): notifications load/clear and Echo connect/disconnect.
  useShellSessionLifecycle(() => session.user)

  // Try again of a failed install or import (`OnboardingModalWrapper` is always mounted): one consumer for every source.
  useRetryInstall()

  // The onboarding entry points: Create, Add new, the mobile FAB.
  useOnboardingEvents()

  // Feature screens ask for a tab title refresh after they change its inputs (instance name, app name).
  useAppEvent('document-title-update', () => updateDocumentTitle(route, session.home))

  // Refresh tab title when the active language changes.
  function onLanguageChanged () {
    updateDocumentTitle(route, session.home)
  }
  i18next.on('languageChanged', onLanguageChanged)
  onScopeDispose(() => i18next.off('languageChanged', onLanguageChanged))
</script>

<style lang="scss">
// The floating Add Project button: 40px high, 16px from the bottom; the inset leaves the last controls a clear band above it.
.shell-fab-inset {
  height: 88px;
}
</style>
