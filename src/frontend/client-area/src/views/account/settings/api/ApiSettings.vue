<template>
  <div
    class="api-settings"
    data-testid="api-settings"
  >
    <settings-section
      v-if="loading"
      :title="t('settings.api.sections.access')"
    >
      <div data-testid="api-settings-skeleton">
        <div
          v-for="kind in TOKEN_TABS"
          :key="kind"
          class="api-status d-flex align-center"
        >
          <div class="api-status__text flex-grow-1">
            <v-skeleton-loader
              class="api-status__skeleton-title"
              type="text"
            />

            <v-skeleton-loader
              class="api-status__skeleton-line"
              type="text"
            />
          </div>
        </div>
      </div>
    </settings-section>

    <settings-section
      v-else-if="!access"
      :divider="false"
      :title="t('settings.api.sections.access')"
    >
      <error-card
        class="mb-0"
        data-testid="api-settings-error"
        :message="loadErrors.join(' ')"
      >
        <template #action>
          <AppButton
            data-testid="api-settings-retry"
            kind="field"
            type="button"
            @click="load"
          >
            {{ t('button.retry') }}
          </AppButton>
        </template>
      </error-card>
    </settings-section>

    <template v-else>
      <settings-section :title="t('settings.api.sections.access')">
        <div
          v-for="kind in TOKEN_TABS"
          :key="kind"
          class="api-status d-flex align-center"
          :data-testid="`api-status-${kind}`"
        >
          <div class="api-status__text flex-grow-1">
            <p
              class="api-status__title p-2 font-weight-600 mb-1"
              data-testid="api-switch-title"
            >
              {{ t(`settings.api.${kind}.title`) }}
            </p>

            <p
              class="api-status__description p-3 text--gray-darken1 mb-0"
              data-testid="api-switch-description"
            >
              {{ t(`settings.api.${kind}.description`) }}
            </p>
          </div>

          <ButtonSwitch
            :aria-label="t(`settings.api.${kind}.title`)"
            class="mt-0 flex-shrink-0"
            :data-testid="`api-${kind}-enabled`"
            :disabled="switching[kind]"
            :loading="switching[kind]"
            :model-value="enabledOf(kind, access)"
            @click="setEnabled(kind, !enabledOf(kind, access))"
          />
        </div>
      </settings-section>

      <settings-section
        :divider="false"
        :title="t('settings.api.tokens.title')"
      >
        <section
          class="api-token-tabs"
          data-testid="api-token-tabs"
        >
          <v-tabs
            v-model="tokensTab"
            class="mb-6"
            data-testid="api-token-tabs-strip"
          >
            <v-tab
              v-for="tab in TOKEN_TABS"
              :key="tab"
              :data-testid="`api-tab-${tab}`"
              :ripple="false"
              :value="tab"
            >
              {{ t(`settings.api.tabs.${tab}`) }}
            </v-tab>
          </v-tabs>

          <v-window v-model="tokensTab">
            <v-window-item
              v-for="tab in TOKEN_TABS"
              :key="tab"
              :value="tab"
            >
              <api-token-tab
                :access="access"
                :kind="tab"
              />
            </v-window-item>
          </v-window>
        </section>
      </settings-section>
    </template>
  </div>
</template>

<script lang="ts" setup>
  // My Account's API tab of the Community owner (`account_api` `owner`): a switch for the REST API and one for MCP, then the tokens
  // in two tabs built the same way, MCP (Connect AI) and REST. What a token may do is set on the token itself.
  import type { ApiAccess } from '@/entities/api-access/api-access.api'
  import type { ApiKind } from '@/entities/api-access/token-api'
  import { useTranslation } from 'i18next-vue'
  import { onMounted, reactive, ref, watch } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { loadErrorMessages } from '@/views/account/settings/settings-errors'
  import { getApiAccess, updateApiAccess } from '@/entities/api-access/api-access.api'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import ButtonSwitch from '@/shared/ui/buttons/ButtonSwitch.vue'
  import ErrorCard from '@/shared/ui/error-card/ErrorCard.vue'
  import SettingsSection from '@/shared/ui/settings-section/SettingsSection.vue'
  import { enabledOf, enabledUpdate, TOKEN_TABS, tokenTab, tokenTabQuery } from './api-settings'
  import ApiTokenTab from './ApiTokenTab.vue'

  const { t } = useTranslation()
  const alerts = useAlertsStore()
  const route = useRoute()
  const router = useRouter()

  const loading = ref(true)
  const loadErrors = ref<string[]>([])
  const access = ref<ApiAccess | null>(null)
  const switching = reactive<Record<ApiKind, boolean>>({ mcp: false, rest: false })
  const tokensTab = ref(tokenTab(route.query.tokens))

  watch(() => route.query.tokens, value => {
    tokensTab.value = tokenTab(value)
  })

  watch(tokensTab, tab => {
    const query = tokenTabQuery(tab, route.query)
    if (query) {
      Promise.resolve(router.replace({ query })).catch(() => {})
    }
  })

  async function load (): Promise<void> {
    loading.value = true
    loadErrors.value = []
    try {
      access.value = await getApiAccess()
    } catch (error) {
      loadErrors.value = loadErrorMessages(error)
    } finally {
      loading.value = false
    }
  }

  function setLocal (kind: ApiKind, on: boolean): void {
    if (!access.value) {
      return
    }
    access.value[kind].enabled = on
  }

  /** Shows the new state at once and puts the old one back when the save fails. */
  async function setEnabled (kind: ApiKind, on: boolean): Promise<void> {
    const current = access.value
    if (switching[kind] || !current || enabledOf(kind, current) === on) {
      return
    }
    switching[kind] = true
    setLocal(kind, on)
    try {
      access.value = await updateApiAccess(enabledUpdate(kind, on))
      alerts.addAlert({ success: true, successMessage: t(on ? `settings.api.${kind}.turnedOn` : `settings.api.${kind}.turnedOff`) })
    } catch (error) {
      setLocal(kind, !on)
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      switching[kind] = false
    }
  }

  onMounted(() => {
    void load()
  })
</script>

<style lang="scss" scoped>
// The two switches are flat rows of the settings card (no card in the card), the switch on the right of the text.
.api-status {
  gap: 16px;

  & + & {
    margin-top: 24px;
  }
}

.api-status__text {
  min-width: 0;
}

.api-status__skeleton-title {
  max-width: 160px;
  background: transparent;
}

.api-status__skeleton-line {
  max-width: 480px;
  background: transparent;
}

// V4 tabs are buttons: no minimum width, the legacy 46px height.
.v-tab {
  min-width: unset;
  max-height: 46px;
}
</style>
