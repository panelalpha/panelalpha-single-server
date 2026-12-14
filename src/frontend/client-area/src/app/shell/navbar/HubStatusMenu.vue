<template>
  <v-menu
    v-model="open"
    :close-on-content-click="false"
    content-class="hub-menu"
    :content-props="{ 'data-testid': 'shell-hub-menu' }"
    location="bottom end"
    :offset="16"
    :width="440"
  >
    <template #activator="{ props: activatorProps }">
      <button
        v-bind="activatorProps"
        :aria-label="`${hubTitle}: ${stateLabel}`"
        class="hub-pill"
        :class="xlAndUp ? 'ml-4' : 'hub-pill--compact ml-2'"
        data-testid="shell-hub-status"
        type="button"
      >
        <span
          class="hub-dot"
          :class="`hub-dot--${state}`"
        />

        <template v-if="xlAndUp">
          <span class="hub-pill__label">{{ t('heading.navbar.hub.label', { defaultValue: 'Hub' }) }}</span>

          <template v-if="licenseName">
            <span class="hub-pill__sep" />

            <span class="hub-pill__license">{{ licenseName }}</span>
          </template>
        </template>
      </button>
    </template>

    <div class="hub-menu__body">
      <section class="hub-card">
        <div class="hub-card__head">
          <h3 class="hub-card__title">
            {{ hubTitle }}
          </h3>

          <span
            class="hub-badge"
            :class="`hub-badge--${state}`"
            data-testid="shell-hub-badge"
          >{{ stateLabel }}</span>
        </div>

        <v-skeleton-loader
          v-if="state === 'loading'"
          type="text@2"
        />

        <template v-else-if="state === 'connected'">
          <p class="hub-card__text">
            {{ t('heading.navbar.hub.connectedText', { defaultValue: 'This server is connected to your Hub account. You sign in to this panel with Hub.' }) }}
          </p>

          <p
            v-if="clockSkewText"
            class="hub-card__warning"
            data-testid="shell-hub-clock-skew"
            role="alert"
          >
            {{ clockSkewText }}
          </p>

          <div
            v-if="status?.account_name"
            class="hub-card__account"
          >
            <span class="hub-card__account-label">{{ t('setup.wizard.summary.hubAccount', { defaultValue: 'Hub account' }) }}</span>

            <span
              class="hub-card__account-name"
              data-testid="shell-hub-account"
            >{{ status.account_name }}</span>
          </div>

          <div class="hub-card__actions">
            <AppButton
              v-if="hubUrl"
              class="font-weight-bold"
              data-testid="shell-hub-open"
              :href="hubUrl"
              kind="primary"
              rel="noopener noreferrer"
              target="_blank"
            >
              {{ t('heading.navbar.hub.open', { defaultValue: 'Open Hub' }) }}
              <svg
                aria-hidden="true"
                class="hub-card__external"
                fill="none"
                height="18"
                stroke="currentColor"
                stroke-linecap="round"
                stroke-linejoin="round"
                stroke-width="2"
                viewBox="0 0 24 24"
                width="18"
              >
                <path d="M12 6H6a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-6M11 13l9-9M15 4h5v5" />
              </svg>
            </AppButton>

            <router-link
              class="hub-card__link"
              data-testid="shell-hub-settings"
              to="/settings"
              @click="close"
            >
              {{ t('heading.navbar.hub.manage', { defaultValue: 'Manage in Settings' }) }}
            </router-link>
          </div>
        </template>

        <template v-else-if="state === 'off'">
          <p class="hub-card__text">
            {{ t('heading.navbar.hub.offText', { defaultValue: 'Connect this server to your PanelAlpha Hub account to get:' }) }}
          </p>

          <FeatureCheckList
            class="hub-card__benefits"
            :items="benefits"
            layout="wide"
          />

          <div class="hub-card__actions">
            <AppButton
              class="font-weight-bold"
              data-testid="shell-hub-connect"
              kind="primary"
              to="/settings"
              @click="close"
            >
              {{ t('setup.wizard.connect.card.button', { defaultValue: 'Connect with Hub' }) }}
            </AppButton>
          </div>
        </template>

        <template v-else>
          <p
            class="hub-card__text"
            data-testid="shell-hub-error"
          >
            {{ t('heading.navbar.hub.errorText', { defaultValue: 'The connection to Hub could not be checked. Check your internet connection and try again.' }) }}
          </p>

          <div class="hub-card__actions">
            <AppButton
              data-testid="shell-hub-retry"
              kind="secondary"
              :loading="fetching"
              @click="load"
            >
              {{ t('setup.wizard.connect.checkAgain', { defaultValue: 'Check Again' }) }}
            </AppButton>
          </div>
        </template>
      </section>

      <section
        v-if="licenseOffered"
        class="hub-card hub-license"
        data-testid="shell-license"
      >
        <div class="hub-card__head">
          <h3 class="hub-card__title">
            {{ t('heading.navbar.license.title', { defaultValue: 'License' }) }}
          </h3>

          <span
            v-if="licenseName"
            class="hub-badge hub-badge--idle"
          >{{ licenseName }}</span>
        </div>

        <p class="hub-card__text">
          {{ t('heading.navbar.license.freeText', { defaultValue: 'Community is free. Pro and Business add:' }) }}
        </p>

        <FeatureCheckList
          class="hub-card__benefits"
          :items="licensePoints"
          layout="wide"
        />

        <div class="hub-card__actions">
          <AppButton
            class="font-weight-bold"
            data-testid="shell-license-upgrade"
            kind="primary"
            @click="onUpgrade"
          >
            {{ t('upgrade.button', { defaultValue: 'Upgrade' }) }}
          </AppButton>

          <a
            class="hub-card__link"
            data-testid="shell-license-compare"
            :href="PRICING_URL"
            rel="noopener noreferrer"
            target="_blank"
          >{{ t('upgrade.compare', { defaultValue: UPGRADE_PLAN_DEFAULTS['upgrade.compare'] }) }}</a>
        </div>
      </section>
    </div>
  </v-menu>
</template>

<script lang="ts" setup>
  import type { HubStatus } from '@/entities/hub/hub.api'
  import { useTranslation } from 'i18next-vue'
  import { computed, onMounted, ref, watch } from 'vue'
  import { useDisplay } from 'vuetify'
  import { hubBenefits } from '@/entities/hub/hub-benefits'
  import { isHttpUrl } from '@/entities/hub/hub-connection'
  import { usableHubStatus } from '@/entities/hub/hub-status-cache'
  import { getHubStatus } from '@/entities/hub/hub.api'
  import { emit } from '@/shared/events/app-events'
  import { PRICING_URL } from '@/shared/pro-features/pro-features'
  import { LICENSE_POINTS, UPGRADE_PLAN_DEFAULTS } from '@/shared/pro-features/upgrade-plans'
  import { editionLabel } from '@/shared/session/edition'
  import { showUpgrade } from '@/shared/session/home-access'
  import { useSessionStore } from '@/shared/session/session.store'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import FeatureCheckList from '@/shared/ui/feature-card/FeatureCheckList.vue'
  import { hubClockSkew, hubPillState } from './hub-status-rules'

  // The Hub pill of a Community panel and its popover (sketches #nav, #hub-on, #hub-off): the state of the Hub connection and, with
  // `upgrade`, the license with what Pro and Business add. `GET /community/hub` reads stored settings only, so it is fetched once per tab
  // session (`hub-status-cache`: a page load uses the kept answer while `/home` `app.hub_paired` agrees with it), on each open and when
  // `app.hub_paired` changes (a Disconnect in Settings), never polled.
  const { t: translate } = useTranslation()
  const t = translate as (key: string, options?: Record<string, unknown>) => string
  const session = useSessionStore()
  const { xlAndUp } = useDisplay()

  const open = ref(false)
  const status = ref<HubStatus | null>(null)
  const fetching = ref(false)
  const failed = ref(false)
  // A slower older answer must not overwrite a newer one.
  let requestId = 0

  const state = computed(() => hubPillState({
    status: status.value,
    homePaired: session.home?.app?.hub_paired,
    fetching: fetching.value,
    failed: failed.value,
  }))

  const clockSkewText = computed(() => {
    const skew = hubClockSkew(status.value)
    if (!skew) {
      return ''
    }
    const amount = t(`heading.navbar.hub.clockSkew.${skew.unit}`, {
      count: skew.amount,
      defaultValue: skew.amount === 1 ? `{{count}} ${skew.unit.slice(0, -1)}` : `{{count}} ${skew.unit}`,
    })
    return skew.ahead
      ? t('heading.navbar.hub.clockSkew.ahead', {
        amount,
        defaultValue: 'PanelAlpha Hub refuses this server because its clock is {{amount}} ahead. The connection is kept. Please correct the server time, for example by turning on NTP.',
      })
      : t('heading.navbar.hub.clockSkew.behind', {
        amount,
        defaultValue: 'PanelAlpha Hub refuses this server because its clock is {{amount}} behind. The connection is kept. Please correct the server time, for example by turning on NTP.',
      })
  })

  const hubTitle = computed(() => t('setup.wizard.summary.hub', { defaultValue: 'PanelAlpha Hub' }))

  const stateLabel = computed(() => {
    switch (state.value) {
      case 'connected': {
        return t('setup.wizard.summary.hubConnected', { defaultValue: 'Connected' })
      }
      case 'off': {
        return t('setup.wizard.summary.hubNotConnected', { defaultValue: 'Not Connected' })
      }
      case 'error': {
        return t('heading.navbar.hub.unknown', { defaultValue: 'Not checked' })
      }
      default: {
        return t('heading.navbar.hub.checking', { defaultValue: 'Checking' })
      }
    }
  })

  const licenseOffered = computed(() => showUpgrade(session.home))

  const licenseName = computed(() => {
    const label = licenseOffered.value ? editionLabel(session.home) : null
    return label ? t(label.key, { defaultValue: label.defaultValue }) : ''
  })

  const hubUrl = computed(() => {
    const url = status.value?.hub_url
    return isHttpUrl(url) ? url : null
  })

  const benefits = computed(() => hubBenefits(t))

  const licensePoints = computed(() => LICENSE_POINTS.map(point => ({
    text: t(point.key, { defaultValue: UPGRADE_PLAN_DEFAULTS[point.key] }),
    plan: point.plan,
  })))

  async function load () {
    const id = ++requestId
    fetching.value = true
    try {
      const result = await getHubStatus()
      if (id === requestId) {
        status.value = result
        failed.value = false
      }
    } catch {
      if (id === requestId) {
        failed.value = true
      }
    } finally {
      if (id === requestId) {
        fetching.value = false
      }
    }
  }

  function close () {
    open.value = false
  }

  // The menu closes first, so it does not keep the focus under the modal.
  function onUpgrade () {
    close()
    emit('pro-feature-open', 'admin-area')
  }

  onMounted(() => {
    const kept = usableHubStatus(session.home?.app?.hub_paired)
    if (kept === null) {
      void load()
    } else {
      status.value = kept
    }
  })
  watch(open, value => {
    if (value) {
      void load()
    }
  })
  watch(() => session.home?.app?.hub_paired, () => {
    void load()
  })
</script>

<style lang="scss" scoped>
.hub-pill {
  display: inline-flex;
  gap: 8px;
  align-items: center;
  height: 48px;
  padding: 0 16px;
  border: 1px solid var(--v-gray-lighten2);
  border-radius: 24px;
  background: transparent;
  color: var(--v-text-darken2);
  font-size: 14px;
  font-weight: 600;
  white-space: nowrap;
  cursor: pointer;

  &:hover,
  &:focus-visible {
    background: var(--v-hub-pill-hover-bg);
  }

  &:focus-visible {
    outline: 2px solid var(--v-feature-card-accent);
    outline-offset: 2px;
  }
}

// Below `xl`: the dot alone in a 48px round button.
.hub-pill--compact {
  justify-content: center;
  width: 48px;
  padding: 0;
}

.hub-pill__sep {
  width: 1px;
  height: 16px;
  background: var(--v-gray-lighten2);
}

.hub-pill__license {
  color: var(--v-gray-darken1);
  font-weight: 500;
}

.hub-dot {
  flex: none;
  width: 10px;
  height: 10px;
  border-radius: 50%;
  background: var(--v-hub-dot-idle);
}

.hub-dot--connected {
  background: rgb(var(--v-deploy-accent));
  box-shadow: 0 0 0 3px var(--v-hub-dot-ring);
}

.hub-dot--off,
.hub-dot--error {
  background: var(--v-warning-base);
}

.hub-menu__body {
  max-width: calc(100vw - 32px);
  border-radius: 12px;
  background: var(--v-panel-base);
  color: var(--v-text-base);
  text-align: start;
}

.hub-card {
  padding: 20px;
}

.hub-license {
  border-top: 1px solid var(--v-gray-lighten2);
}

.hub-card__head {
  display: flex;
  gap: 12px;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 12px;
}

.hub-card__title {
  margin: 0;
  color: var(--v-text-darken2);
  font-size: 16px;
  font-weight: 700;
  line-height: 1.4;
}

// Not the kit `StatusLabel` (a 24 px square chip, 14 px bold): the mockup draws a round pill with 12 px text for the Hub state
// and the license name. The success / warning tints are the same tokens `StatusLabel` uses.
.hub-badge {
  display: inline-block;
  padding: 0 10px;
  border-radius: 12px;
  font-size: 12px;
  font-weight: 600;
  line-height: 24px;
  white-space: nowrap;
}

.hub-badge--connected {
  background: var(--v-success-lighten5);
  color: var(--v-success-base);
}

.hub-badge--off,
.hub-badge--error {
  background: var(--v-warning-lighten5);
  color: var(--v-warning-base);
}

.hub-badge--loading,
.hub-badge--idle {
  background: var(--v-hub-badge-idle-bg);
  color: var(--v-gray-darken1);
}

.hub-card__text {
  margin: 0 0 12px;
  color: var(--v-gray-darken1);
  font-size: 14px;
  line-height: 1.5;
}

.hub-card__warning {
  margin: 0 0 12px;
  padding: 8px 12px;
  border-radius: 8px;
  background: var(--v-warning-lighten5);
  color: var(--v-gray-darken4);
  font-size: 14px;
  line-height: 1.5;
}

.hub-card__account {
  display: flex;
  gap: 8px;
  justify-content: space-between;
  margin-bottom: 16px;
  font-size: 14px;
}

.hub-card__account-label {
  color: var(--v-gray-darken1);
}

.hub-card__account-name {
  color: var(--v-text-darken2);
  font-weight: 600;
  overflow-wrap: anywhere;
}

.hub-card__benefits {
  margin-bottom: 16px;
}

.hub-card__actions {
  display: flex;
  flex-wrap: wrap;
  gap: 8px 16px;
  align-items: center;
}

.hub-card__external {
  margin-inline-start: 8px;
}

.hub-card__link {
  color: var(--v-primary-text);
  font-size: 14px;
  font-weight: 700;
  text-decoration: none;

  &:hover,
  &:focus-visible {
    text-decoration: underline;
  }
}
</style>

<style lang="scss">
// The menu is teleported out of this component, so its rules cannot be scoped (scope: the `hub-menu` content class).
.v-menu > .v-overlay__content.hub-menu.hub-menu {
  border-radius: 12px;
  box-shadow: 0 8px 24px var(--v-hub-menu-shadow);
  color: var(--v-text-base);
}
</style>
