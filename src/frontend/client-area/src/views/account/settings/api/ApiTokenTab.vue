<template>
  <div
    class="api-tokens"
    :data-testid="`api-tokens-${kind}`"
  >
    <app-message
      v-if="!enabledOf(kind, access)"
      class="mb-4"
      data-testid="api-tokens-off"
      variant="warning"
    >
      {{ t(`settings.api.${kind}.offNote`) }}
    </app-message>

    <div class="api-tokens__header d-flex align-center flex-wrap mb-4">
      <p class="api-tokens__intro p-3 mb-0 text--gray-darken1">
        {{ t(`settings.api.${kind}.intro`) }}
      </p>

      <div class="api-tokens__buttons d-flex flex-wrap ml-auto">
        <AppButton
          data-testid="api-token-create"
          :disabled="loading || !loaded"
          kind="primary"
          type="button"
          @click="modal?.openCreate()"
        >
          <v-icon
            class="mr-2"
            icon="$plus"
            size="18"
          />
          {{ ' ' + t('settings.api.tokens.create') }}
        </AppButton>
      </div>
    </div>

    <div class="well well--gray py-2 px-4 d-flex align-center mb-4">
      <span class="p-3 text--gray-darken1 mr-3 text-no-wrap">{{ t(`settings.api.${kind}.urlLabel`) }}</span>

      <mcp-code data-testid="api-token-server-url">
        {{ url }}
      </mcp-code>

      <copy-text-button
        :aria-label="t('button.copyUrl')"
        color="gray"
        data-testid="api-token-server-url-copy"
        size="16"
        :text="url"
      />
    </div>

    <error-card
      v-if="!loading && !loaded"
      class="mb-0"
      data-testid="api-tokens-error"
      :message="errors.join(' ')"
    >
      <template #action>
        <AppButton
          data-testid="api-tokens-retry"
          kind="field"
          type="button"
          @click="reload()"
        >
          {{ t('button.retry') }}
        </AppButton>
      </template>
    </error-card>

    <div
      v-else
      class="api-tokens__list api-flat-list"
    >
      <div
        v-if="loading"
        class="pa-4"
        data-testid="api-tokens-loading"
      >
        <v-skeleton-loader
          v-for="n in 2"
          :key="n"
          class="api-tokens__skeleton"
          type="list-item-two-line"
        />
      </div>

      <EmptyState
        v-else-if="tokens.length === 0"
        class="api-tokens__empty"
        data-testid="api-tokens-empty"
        :desc="t(`settings.api.${kind}.noneDesc`)"
        :title="t(`settings.api.${kind}.none`)"
        title-tag="h6"
        variant="panel"
      />

      <v-table
        v-else-if="!smAndDown"
        class="api-tokens__table"
        data-testid="api-tokens-table"
        density="comfortable"
      >
        <thead>
          <tr>
            <th
              v-for="column in COLUMNS"
              :key="column"
            >
              {{ t(`settings.api.tokens.column.${column}`) }}
            </th>

            <th>
              <span class="d-sr-only">{{ t('settings.api.tokens.column.actions') }}</span>
            </th>
          </tr>
        </thead>

        <tbody>
          <tr
            v-for="token in sorted"
            :key="tokenKey(token)"
            :class="{ 'api-token--inactive': tokenStatus(token) !== 'active' }"
            :data-testid="`api-token-${tokenKey(token)}`"
          >
            <td
              class="font-weight-600"
              data-testid="api-token-name"
            >
              {{ token.name }}
            </td>

            <td data-testid="api-token-permissions">
              {{ tokenPermissions(kind, token, t) }}
            </td>

            <td data-testid="api-token-projects">
              {{ tokenProjects(token, t) }}
            </td>

            <td data-testid="api-token-last-used">
              {{ token.last_used_at ? fromNow(token.last_used_at) : t('general.never') }}
            </td>

            <td data-testid="api-token-expires">
              {{ token.expires_at ? formatDate(token.expires_at, { time: true }) : t('settings.api.tokens.expiresNever') }}
            </td>

            <td>
              <StatusLabel
                data-testid="api-token-status"
                :status="STATUS_COLORS[tokenStatus(token)]"
                :value="t(`settings.api.tokens.status.${tokenStatus(token)}`)"
              />
            </td>

            <td class="text-right">
              <api-token-actions
                :active="tokenStatus(token) === 'active'"
                :editable="editable(token)"
                :token="token"
                @activity="showActivity(token)"
                @delete="confirmModal?.open('delete', token)"
                @edit="modal?.openEdit(token)"
                @revoke="confirmModal?.open('revoke', token)"
              />
            </td>
          </tr>
        </tbody>
      </v-table>

      <ul
        v-else
        class="api-tokens__cards"
      >
        <li
          v-for="token in sorted"
          :key="tokenKey(token)"
          class="api-token-card"
          :class="{ 'api-token--inactive': tokenStatus(token) !== 'active' }"
          :data-testid="`api-token-${tokenKey(token)}`"
        >
          <div class="d-flex align-center ga-2">
            <span
              class="font-weight-600"
              data-testid="api-token-name"
            >{{ token.name }}</span>

            <StatusLabel
              data-testid="api-token-status"
              :status="STATUS_COLORS[tokenStatus(token)]"
              :value="t(`settings.api.tokens.status.${tokenStatus(token)}`)"
            />

            <api-token-actions
              :active="tokenStatus(token) === 'active'"
              class="ml-auto"
              :editable="editable(token)"
              :token="token"
              @activity="showActivity(token)"
              @delete="confirmModal?.open('delete', token)"
              @edit="modal?.openEdit(token)"
              @revoke="confirmModal?.open('revoke', token)"
            />
          </div>

          <div class="api-token-card__meta d-flex flex-column p-3 text--gray-darken1 mt-1">
            <span data-testid="api-token-permissions">{{ tokenPermissions(kind, token, t) }}</span>

            <span data-testid="api-token-projects">{{ t('settings.api.tokens.projectsOf', { projects: tokenProjects(token, t) }) }}</span>

            <span data-testid="api-token-last-used">
              {{ t('settings.api.tokens.lastUsed', { when: token.last_used_at ? fromNow(token.last_used_at) : t('general.never') }) }}
            </span>

            <span data-testid="api-token-expires">
              {{ token.expires_at ? t('settings.api.tokens.expiresAt', { date: formatDate(token.expires_at, { time: true }) }) : t('settings.api.tokens.expiresNever') }}
            </span>
          </div>
        </li>
      </ul>
    </div>

    <api-activity
      v-if="embeddedActivity"
      ref="activity"
      :access="access"
      :kind="kind"
      :tokens="tokens"
    />

    <api-token-modal
      ref="modal"
      :access="access"
      :api="dialogApi"
      :kind="kind"
      @created="onCreated"
      @updated="onSaved"
    />

    <api-token-confirm-modal
      ref="confirmModal"
      :kind="kind"
      @deleted="onDeleted"
      @revoked="reload()"
    />
  </div>
</template>

<script lang="ts" setup>
  import type { StatusLabelStatus } from '@/shared/ui/status-label/status-label'
  // One token tab of the API page, the same for MCP and REST: the tokens of that kind, the address they call, the ways to create,
  // change, revoke and delete one, and the activity of the tab's tokens below (or, without `embeddedActivity`, a token's Activity
  // action is the `activity` event: the page shows its log elsewhere).
  import type { ApiAccess } from '@/entities/api-access/api-access.api'
  import type { AccessToken, ApiKind, TokenDialogApi } from '@/entities/api-access/token-api'
  import { useTranslation } from 'i18next-vue'
  import { computed, onMounted, ref, useTemplateRef } from 'vue'
  import { useDisplay } from 'vuetify'
  import { loadErrorMessages } from '@/views/account/settings/settings-errors'
  import { type ApiTokenStatus, tokenStatus } from '@/entities/api-access/api-access'
  import { pickable, projectsEditable, serverUrl, tokenKey } from '@/entities/api-access/token-api'
  import ApiTokenModal from '@/entities/api-access/ui/ApiTokenModal.vue'
  import { fromNow } from '@/shared/time/from-now'
  import { useDateFormat } from '@/shared/time/use-date-format'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import CopyTextButton from '@/shared/ui/buttons/CopyTextButton.vue'
  import EmptyState from '@/shared/ui/empty-state/EmptyState.vue'
  import ErrorCard from '@/shared/ui/error-card/ErrorCard.vue'
  import McpCode from '@/shared/ui/mcp/McpCode.vue'
  import AppMessage from '@/shared/ui/message/AppMessage.vue'
  import StatusLabel from '@/shared/ui/status-label/StatusLabel.vue'
  import { useApiBackend } from './api-backend'
  import { enabledOf, sortTokens, tokenPermissions, tokenProjects } from './api-settings'
  import ApiActivity from './ApiActivity.vue'
  import ApiTokenActions from './ApiTokenActions.vue'
  import ApiTokenConfirmModal from './ApiTokenConfirmModal.vue'

  const COLUMNS = ['name', 'permissions', 'projects', 'lastUsed', 'expires', 'status'] as const

  const STATUS_COLORS: Record<ApiTokenStatus, StatusLabelStatus> = { active: 'success', revoked: 'gray', expired: 'warning' }

  const props = withDefaults(defineProps<{
    kind: ApiKind
    access: ApiAccess
    /** The activity log of the tab's tokens under the list; off, the page shows it elsewhere. */
    embeddedActivity?: boolean
  }>(), {
    embeddedActivity: true,
  })

  const emit = defineEmits<{
    /** The Activity action of a token, without the embedded log. */
    activity: [id: number]
  }>()

  const backend = useApiBackend()
  const { t } = useTranslation()
  const formatDate = useDateFormat()
  const { smAndDown } = useDisplay()

  const modal = useTemplateRef<InstanceType<typeof ApiTokenModal>>('modal')
  const confirmModal = useTemplateRef<InstanceType<typeof ApiTokenConfirmModal>>('confirmModal')
  const activity = useTemplateRef<InstanceType<typeof ApiActivity>>('activity')

  const tokens = ref<AccessToken[]>([])
  const loading = ref(true)
  const loaded = ref(false)
  const errors = ref<string[]>([])

  const sorted = computed(() => sortTokens(tokens.value))
  const url = computed(() => serverUrl(props.kind, props.access))
  const pickableKind = computed(() => pickable(props.kind, props.access))
  const dialogApi = computed<TokenDialogApi>(() => ({ tokens: backend.tokens[props.kind], permissionField: backend.permissionField[props.kind], projects: backend.projects }))

  /** A token can be changed where its permissions can be picked or its projects changed. */
  function editable (token: AccessToken): boolean {
    return pickableKind.value || projectsEditable(token)
  }

  /** Shows the skeleton only until the first list arrived; a later read keeps the table on screen. */
  async function reload (): Promise<void> {
    loading.value = !loaded.value
    errors.value = []
    try {
      tokens.value = await backend.tokens[props.kind].list()
      loaded.value = true
    } catch (error) {
      loaded.value = false
      errors.value = loadErrorMessages(error)
    } finally {
      loading.value = false
    }
  }

  function showActivity (token: AccessToken): void {
    if (props.embeddedActivity) {
      activity.value?.showToken(token.id, token.engine_id)
    } else {
      emit('activity', token.id)
    }
  }

  /** A row is its token's Engine and id: two Engines may number a token alike. */
  function onSaved (token: AccessToken): void {
    tokens.value = [token, ...tokens.value.filter(row => tokenKey(row) !== tokenKey(token))]
  }

  /**
   * The new token, first. The panel answers a new MCP token without its Engine: when another Engine's token has its id, the list is
   * read again so that each row names its Engine.
   */
  function onCreated (token: AccessToken): void {
    const unplaced = (token.engine_id === null || token.engine_id === undefined) && tokens.value.some(row => row.id === token.id)
    onSaved(token)
    if (unplaced) {
      void reload()
    }
  }

  function onDeleted (token: AccessToken): void {
    tokens.value = tokens.value.filter(row => tokenKey(row) !== tokenKey(token))
  }

  onMounted(() => {
    void reload()
  })
</script>

<style lang="scss" scoped>
// A bordered list inside the settings card, not a card in the card.
.api-flat-list {
  border: 1px solid var(--v-gray-lighten3);
  border-radius: 8px;
  overflow: hidden;
}

.api-tokens__header {
  gap: 12px 16px;
}

.api-tokens__intro {
  flex: 1 1 320px;
  min-width: 0;
}

.api-tokens__buttons {
  gap: 8px;
}

.api-tokens__table {
  background: transparent;

  th {
    font-weight: 600;
    white-space: nowrap;
  }
}

.api-tokens__cards {
  list-style: none;
  padding: 8px;
  margin: 0;
}

.api-token-card {
  border: 1px solid var(--v-gray-lighten3);
  border-radius: 8px;
  padding: 12px 16px;
  margin-bottom: 8px;

  &:last-child {
    margin-bottom: 0;
  }
}

.api-token-card__meta {
  row-gap: 2px;
}

.api-token--inactive {
  opacity: 0.6;
}

.api-tokens__skeleton {
  background: transparent;
}
</style>
