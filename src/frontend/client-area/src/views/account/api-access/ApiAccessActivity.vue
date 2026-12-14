<template>
  <div
    class="api-access-activity"
    data-testid="api-access-activity"
  >
    <v-tabs
      v-if="kinds.length > 1"
      v-model="kind"
      class="mb-2"
      data-testid="api-access-activity-kinds"
    >
      <v-tab
        v-for="item in kinds"
        :key="item"
        :data-testid="`api-access-activity-kind-${item}`"
        :ripple="false"
        :value="item"
      >
        {{ t(`settings.api.tabs.${item}`) }}
      </v-tab>
    </v-tabs>

    <div
      v-if="loading"
      class="pa-4"
      data-testid="api-access-activity-loading"
    >
      <v-skeleton-loader
        v-for="n in 3"
        :key="n"
        class="api-access-activity__skeleton"
        type="list-item"
      />
    </div>

    <error-card
      v-else-if="failed"
      class="mb-0"
      data-testid="api-access-activity-error"
      :message="errors.join(' ')"
    >
      <template #action>
        <AppButton
          data-testid="api-access-activity-retry"
          kind="field"
          type="button"
          @click="loadTokens()"
        >
          {{ t('button.retry') }}
        </AppButton>
      </template>
    </error-card>

    <api-activity
      v-else
      :key="`${kind}-${opened}`"
      :access="access"
      :kind="kind"
      :token="token"
      :tokens="tokens"
    />
  </div>
</template>

<script lang="ts" setup>
  // The Activity tab of the API page: the log of one kind (REST or MCP, a tab each when both are on), every call or one token's. The
  // tokens of the kind are read first: the filter offers them by name and marks the calls of a deleted one, and read again each time the
  // tab is shown (`active`), as a token tab may have created or deleted one meanwhile. `focus` opens the calls of a token (its Activity
  // action on a token tab).
  import type { ApiAccess } from '@/entities/api-access/api-access.api'
  import type { AccessToken, ApiKind } from '@/entities/api-access/token-api'
  import { useTranslation } from 'i18next-vue'
  import { ref, watch } from 'vue'
  import { useApiBackend } from '@/views/account/settings/api/api-backend'
  import ApiActivity from '@/views/account/settings/api/ApiActivity.vue'
  import { loadErrorMessages } from '@/views/account/settings/settings-errors'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import ErrorCard from '@/shared/ui/error-card/ErrorCard.vue'

  const props = withDefaults(defineProps<{
    access: ApiAccess
    /** Whether the Activity tab is the one shown. */
    active?: boolean
    /** The kinds on for the user, at least one. */
    kinds: readonly ApiKind[]
    /** The token whose calls to show; `seq` tells a second click on the same token from the first. */
    focus?: { kind: ApiKind, id: number, seq: number } | null
  }>(), {
    active: true,
    focus: null,
  })

  const backend = useApiBackend()
  const { t } = useTranslation()

  const kind = ref<ApiKind>(props.focus?.kind ?? props.kinds[0] ?? 'rest')
  const token = ref<number | null>(props.focus?.id ?? null)
  // A new log for every focus, so it opens with the token's calls.
  const opened = ref(0)
  const tokens = ref<AccessToken[]>([])
  const loading = ref(true)
  const failed = ref(false)
  const errors = ref<string[]>([])

  let latest = 0

  async function loadTokens (): Promise<void> {
    const request = ++latest
    loading.value = true
    failed.value = false
    try {
      const list = await backend.tokens[kind.value].list()
      if (request === latest) {
        tokens.value = list
      }
    } catch (error) {
      if (request === latest) {
        failed.value = true
        errors.value = loadErrorMessages(error)
      }
    } finally {
      if (request === latest) {
        loading.value = false
      }
    }
  }

  /** The tokens again with the log kept as it is; a read already on its way, a failed one (with its Retry) or a failure leave it be. */
  async function refreshTokens (): Promise<void> {
    if (loading.value || failed.value) {
      return
    }
    const request = latest
    const current = kind.value
    try {
      const list = await backend.tokens[current].list()
      if (request === latest && current === kind.value) {
        tokens.value = list
      }
    } catch {
      // The names on screen stay; the next visit reads them again.
    }
  }

  watch(() => props.active, (active, was) => {
    if (active && !was) {
      void refreshTokens()
    }
  })

  watch(() => props.focus, focus => {
    if (!focus) {
      return
    }
    token.value = focus.id
    opened.value += 1
    if (kind.value === focus.kind) {
      void loadTokens()
    } else {
      kind.value = focus.kind
    }
  })

  // Another kind: every call of it, with its own tokens.
  watch(kind, () => {
    if (props.focus?.kind !== kind.value || token.value !== props.focus.id) {
      token.value = null
    }
    void loadTokens()
  })

  void loadTokens()
</script>

<style lang="scss" scoped>
// The log is the tab's content: no gap above it as under a token list.
.api-access-activity :deep(.api-activity) {
  margin-top: 0 !important;
}

.api-access-activity__skeleton {
  background: transparent;
}

// V4 tabs are buttons: no minimum width, the legacy 46px height.
.v-tab {
  min-width: unset;
  max-height: 46px;
}
</style>
