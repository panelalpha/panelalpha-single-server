<template>
  <div
    class="api-access"
    data-testid="api-access"
  >
    <div
      v-if="loading"
      data-testid="api-access-skeleton"
    >
      <v-skeleton-loader
        v-for="n in 3"
        :key="n"
        class="api-access__skeleton"
        type="list-item-two-line"
      />
    </div>

    <error-card
      v-else-if="!access || !status"
      class="mb-0"
      data-testid="api-access-error"
      :message="loadErrors.join(' ')"
    >
      <template #action>
        <AppButton
          data-testid="api-access-retry"
          kind="field"
          type="button"
          @click="load"
        >
          {{ t('button.retry') }}
        </AppButton>
      </template>
    </error-card>

    <EmptyState
      v-else-if="tabs.length === 0"
      data-testid="api-access-none"
      :desc="t('apiAccess.none.desc')"
      :title="t('apiAccess.none.title')"
      title-tag="h6"
      variant="panel"
    />

    <section
      v-else
      class="api-access-tabs"
    >
      <v-tabs
        v-model="activeTab"
        class="mb-6"
        data-testid="api-access-tabs"
      >
        <v-tab
          v-for="(tab, index) in tabs"
          :key="tab"
          :data-testid="`api-access-tab-${tab}`"
          :ripple="false"
          :value="index"
        >
          {{ t(`apiAccess.tabs.${tab}`) }}
        </v-tab>
      </v-tabs>

      <v-window v-model="activeTab">
        <v-window-item
          v-for="(tab, index) in tabs"
          :key="tab"
          :value="index"
        >
          <api-access-activity
            v-if="tab === 'activity'"
            :access="access"
            :active="activeTab === index"
            :focus="focus"
            :kinds="kinds"
          />

          <api-token-tab
            v-else
            :access="access"
            :embedded-activity="false"
            :kind="tab"
            @activity="showActivity(tab, $event)"
          />
        </v-window-item>
      </v-window>
    </section>
  </div>
</template>

<script lang="ts" setup>
  import type { ApiAccessTab } from './api-access-page'
  // My Account's API tab where the user API holds the keys (`account_api` `user`): the user's REST tokens and MCP tokens, each only
  // when it is on for the user, and the activity log of both. The tabs are Community's API pieces on the user API
  // (`USER_API_BACKEND`): the same lists, modals and log. A token's Activity action opens its calls on the Activity tab.
  import type { ApiAccess } from '@/entities/api-access/api-access.api'
  import type { ApiKind } from '@/entities/api-access/token-api'
  import type { UserApiStatus } from '@/entities/user-api/user-api.api'
  import { useTranslation } from 'i18next-vue'
  import { computed, onMounted, provide, ref, watch } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { API_BACKEND } from '@/views/account/settings/api/api-backend'
  import ApiTokenTab from '@/views/account/settings/api/ApiTokenTab.vue'
  import { loadErrorMessages } from '@/views/account/settings/settings-errors'
  import { getUserApiMcpCatalogue, getUserApiRestCatalogue, getUserApiStatus } from '@/entities/user-api/user-api.api'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import EmptyState from '@/shared/ui/empty-state/EmptyState.vue'
  import ErrorCard from '@/shared/ui/error-card/ErrorCard.vue'
  import { enabledKinds, pageTabs, tabIndex, tabQuery, userApiAccess } from './api-access-page'
  import ApiAccessActivity from './ApiAccessActivity.vue'
  import { USER_API_BACKEND } from './user-api-backend'

  provide(API_BACKEND, USER_API_BACKEND)

  const { t } = useTranslation()
  const route = useRoute()
  const router = useRouter()

  const loading = ref(true)
  const loadErrors = ref<string[]>([])
  const status = ref<UserApiStatus | null>(null)
  const access = ref<ApiAccess | null>(null)
  const activeTab = ref(0)
  const focus = ref<{ kind: ApiKind, id: number, seq: number } | null>(null)

  const kinds = computed(() => status.value ? enabledKinds(status.value) : [])
  const tabs = computed<ApiAccessTab[]>(() => status.value ? pageTabs(status.value) : [])

  watch(() => route.query.tokens, value => {
    activeTab.value = tabIndex(value, tabs.value)
  })

  watch(activeTab, index => {
    const query = tabQuery(index, tabs.value, route.query)
    if (query) {
      // vue-router rejects a navigation to where it already is.
      Promise.resolve(router.replace({ query })).catch(() => {})
    }
  })

  /** The status, then the catalogue of each kind on (what a token can be limited to); one failure is the tab's. */
  async function load (): Promise<void> {
    loading.value = true
    loadErrors.value = []
    try {
      const next = await getUserApiStatus()
      const [rest, mcp] = await Promise.all([
        next.rest.enabled ? getUserApiRestCatalogue() : [],
        next.mcp.enabled ? getUserApiMcpCatalogue() : [],
      ])
      status.value = next
      access.value = userApiAccess(next, { rest, mcp })
      activeTab.value = tabIndex(route.query.tokens, pageTabs(next))
    } catch (error) {
      status.value = null
      access.value = null
      loadErrors.value = loadErrorMessages(error)
    } finally {
      loading.value = false
    }
  }

  function showActivity (kind: ApiKind, id: number): void {
    focus.value = { kind, id, seq: (focus.value?.seq ?? 0) + 1 }
    activeTab.value = tabs.value.indexOf('activity')
  }

  onMounted(() => {
    void load()
  })
</script>

<style lang="scss" scoped>
.api-access__skeleton {
  background: transparent;
}

// V4 tabs are buttons: no minimum width, the legacy 46px height (as Community's token tabs).
.v-tab {
  min-width: unset;
  max-height: 46px;
}
</style>
