<template>
  <AppButton
    :aria-label="locked ? t('proFeature.adminArea.lockedLabel', { defaultValue: 'Admin Area, Pro Feature' }) : undefined"
    class="admin-area-btn ml-2"
    :class="mdAndDown ? 'admin-area-btn-sm' : ''"
    data-testid="shell-admin-activator"
    :href="locked ? undefined : (adminAppUrl(session.home) ?? undefined)"
    kind="secondary"
    :rel="locked ? undefined : 'noopener'"
    rounded
    size="large"
    :target="locked ? undefined : '_blank'"
    @click="onClick"
    @focusin="onFocusIn"
    @focusout="hovering = false"
    @mouseenter="hovering = true"
    @mouseleave="hovering = false"
  >
    <v-badge
      color="red"
      dot
      :model-value="hasBadge"
    >
      <v-icon>$settings3</v-icon>
    </v-badge>

    <!-- One-column grid: `grid-template-columns` goes 0fr to 1fr, so a CSS transition reverses from where it is and never snaps. The padding sits on the inner span, so it grows with the width. -->
    <span
      class="admin-area-btn-text"
      :class="{ 'admin-area-btn-text--open': labelOpen }"
      data-testid="shell-admin-label"
    >
      <span class="admin-area-btn-text__inner">
        <span class="pl-2 p-sm">{{ t('appSingleServer.adminAreaDropdown.goTo') }}</span>
      </span>
    </span>
  </AppButton>
</template>

<script lang="ts" setup>
  import { useTranslation } from 'i18next-vue'
  import { computed, ref } from 'vue'
  import { useDisplay } from 'vuetify'
  import { postAdminAreaSignIn } from '@/app/shell/shell.api'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import { popupBlocked } from '@/shared/browser/popup'
  import { emit } from '@/shared/events/app-events'
  import { useSessionStore } from '@/shared/session/session.store'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import { adminAppUrl, adminHasBadge, adminSignInNeeded } from './admin-menu-rules'

  const { t } = useTranslation()
  const session = useSessionStore()
  const { mdAndDown } = useDisplay()

  const props = withDefaults(defineProps<{
    /** Community: the same gear, but no link and no dot; a click opens the Pro teaser. */
    locked?: boolean
  }>(), {
    locked: false,
  })

  // The label opens on `mouseenter`/`focusin`.
  const hovering = ref(false)
  // A sign-in request is running (`openSignedIn`): a second click waits for it.
  const signingIn = ref(false)
  const labelOpen = computed(() => !mdAndDown.value && hovering.value)
  const hasBadge = computed(() => !props.locked && adminHasBadge(session.home))

  // Keyboard focus opens the label like hover. Focus that comes back after a click (a closed modal) does not: it is not `:focus-visible`.
  function onFocusIn (event: FocusEvent) {
    let visible = true
    try {
      visible = (event.target as HTMLElement).matches(':focus-visible')
    } catch {
      visible = true
    }
    hovering.value = visible
  }

  function onClick () {
    if (props.locked) {
      emit('pro-feature-open', 'admin-area')
    } else if (adminSignInNeeded(session.home)) {
      void openSignedIn()
    }
  }

  // Without an admin in the session the gear has no address: the server answers it (and signs the admin in where it can).
  // The window opens after an `await`, so a browser may block it: this tab goes to the Admin Area then.
  async function openSignedIn (): Promise<void> {
    if (signingIn.value) {
      return
    }
    signingIn.value = true
    try {
      const { url } = await postAdminAreaSignIn()
      if (popupBlocked(window.open(url, '_blank'))) {
        window.location.assign(url)
      }
    } catch (error) {
      useAlertsStore().addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      signingIn.value = false
    }
  }
</script>

<style lang="scss" scoped>
// V2 `.v-btn.v-btn--outlined` with sand-darken2 text/border and a 15% sand fill; V2 `!important` wins over the global button layer.
.v-btn.admin-area-btn.admin-area-btn {
  height: 48px;
  min-width: 48px;
  color: var(--v-sand-darken2);
  border-color: var(--v-sand-darken2) !important;
  background-color: var(--v-sand-alpha-15) !important;
  // V2 `.v-btn` transitioned only box-shadow/transform/opacity; V4 also animates color and border, which a screenshot catches mid-way.
  transition-property: box-shadow, transform, opacity;

  &:hover {
    border-color: var(--v-sand-darken2) !important;
  }

  &.admin-area-btn-sm {
    height: 40px;
    min-width: 40px;
    max-width: 40px;
  }

  .admin-area-btn-text {
    display: grid;
    grid-template-columns: 0fr;
    color: var(--v-sand-darken2);
    white-space: nowrap;
    opacity: 0;
    // A symmetric ease spreads the width over the whole run. The transition reverses from the current value, so a quick in and out never snaps.
    transition: grid-template-columns 0.3s cubic-bezier(0.45, 0, 0.25, 1), opacity 0.3s cubic-bezier(0.45, 0, 0.25, 1);

    &.admin-area-btn-text--open {
      grid-template-columns: 1fr;
      opacity: 1;
    }

    .admin-area-btn-text__inner {
      display: flex;
      align-items: center;
      min-width: 0;
      overflow: hidden;
    }
  }

  .v-icon {
    color: var(--v-sand-darken2) !important;
    // V2 icon box is the 18px svg; V4 `v-icon` is 1.5em (20.57px) wide.
    font-size: 18px;
    height: 18px;
    min-width: 0;
    width: 18px;
    // V2 badge wrapper is a block holding an inline-flex icon, so the whitespace after it adds one 1.43px letter-spaced glyph to the button width.
    margin-right: 1.43px;
  }

  :deep(.v-icon > svg) {
    width: 18px;
    height: 18px;
  }

  // V4 anchors the dot 6px further left and 6px higher than V2 (see `UserAvatar` for the other offset).
  :deep(.v-badge__badge) {
    border-color: var(--v-red-base) !important; // V2 `red` base (the V4 `red` class is a built-in material colour, not a theme token)
    border-radius: 4.5px;
    color: var(--v-white-base);
    font-weight: 700;
    translate: 6px -6px;
  }
}
</style>
