<template>
  <section
    ref="root"
    class="api-activity mt-8"
    data-testid="api-activity"
  >
    <div class="api-activity__header d-flex align-center flex-wrap mb-4">
      <h6 class="mb-0">
        {{ t('settings.api.activity.title') }}
      </h6>

      <settings-select
        class="api-activity__filter ml-auto"
        data-testid="api-activity-filter"
        hide-details
        :items="options"
        :model-value="filter"
        @update:model-value="setFilter($event)"
      />
    </div>

    <error-card
      v-if="failed"
      class="mb-0"
      data-testid="api-activity-error"
      :message="errors.join(' ')"
    >
      <template #action>
        <AppButton
          data-testid="api-activity-retry"
          kind="field"
          type="button"
          @click="load()"
        >
          {{ t('button.retry') }}
        </AppButton>
      </template>
    </error-card>

    <div
      v-else
      class="api-activity__list api-flat-list"
    >
      <div
        v-if="loading"
        class="pa-4"
        data-testid="api-activity-loading"
      >
        <v-skeleton-loader
          v-for="n in 3"
          :key="n"
          class="api-activity__skeleton"
          type="list-item"
        />
      </div>

      <EmptyState
        v-else-if="entries.length === 0"
        data-testid="api-activity-empty"
        :desc="t(backend.text(`settings.api.${kind}.activityNoneDesc`))"
        :title="t('settings.api.activity.none')"
        title-tag="h6"
        variant="panel"
      />

      <v-table
        v-else-if="!smAndDown"
        class="api-activity__table"
        data-testid="api-activity-table"
        density="comfortable"
      >
        <thead>
          <tr>
            <th
              v-for="column in columns"
              :key="column"
              :data-testid="`api-activity-column-${column}`"
            >
              {{ t(`settings.api.activity.column.${column}`) }}
            </th>
          </tr>
        </thead>

        <tbody>
          <tr
            v-for="entry in entries"
            :key="entry.id"
            :data-testid="`api-activity-row-${entry.id}`"
          >
            <td
              v-for="column in columns"
              :key="column"
            >
              <api-activity-cell
                :access="access"
                :column="column"
                :entry="entry"
                :kind="kind"
                :tokens="tokens"
              />
            </td>
          </tr>
        </tbody>
      </v-table>

      <ul
        v-else
        class="api-activity__cards"
      >
        <li
          v-for="entry in entries"
          :key="entry.id"
          class="api-activity-card"
          :data-testid="`api-activity-row-${entry.id}`"
        >
          <div
            v-for="column in columns"
            :key="column"
            class="api-activity-card__field d-flex p-3"
          >
            <span class="api-activity-card__label text--gray-darken1">{{ t(`settings.api.activity.column.${column}`) }}</span>

            <api-activity-cell
              :access="access"
              :column="column"
              :entry="entry"
              :kind="kind"
              :tokens="tokens"
            />
          </div>
        </li>
      </ul>

      <template v-if="lastPage > 1">
        <v-divider />

        <data-iterator-footer
          data-testid="api-activity-pagination"
          :number-of-pages="lastPage"
          :page="page"
          :possible-items-per-page="[[]]"
          @update:page="setPage($event)"
        />
      </template>
    </div>
  </section>
</template>

<script lang="ts" setup>
  import type { ActivityEntry, ActivityFilter } from './api-activity'
  import type { ApiAccess } from '@/entities/api-access/api-access.api'
  import type { AccessToken, ApiKind } from '@/entities/api-access/token-api'
  // The activity log of one kind at the bottom of its tab: the calls the panel recorded, newest first, 10 a page, for every token or
  // one. The filter offers the tab's tokens and the deleted tokens and OAuth connections met in the log.
  import { useTranslation } from 'i18next-vue'
  import { computed, onMounted, ref, useTemplateRef } from 'vue'
  import { useDisplay } from 'vuetify'
  import { loadErrorMessages } from '@/views/account/settings/settings-errors'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import DataIteratorFooter from '@/shared/ui/data-iterator/DataIteratorFooter.vue'
  import EmptyState from '@/shared/ui/empty-state/EmptyState.vue'
  import ErrorCard from '@/shared/ui/error-card/ErrorCard.vue'
  import SettingsSelect from '@/shared/ui/form/SettingsSelect.vue'
  import { activityColumns, filterOf, filterOptions, rememberTokens } from './api-activity'
  import { useApiBackend } from './api-backend'
  import ApiActivityCell from './ApiActivityCell.vue'

  const props = withDefaults(defineProps<{
    kind: ApiKind
    access: ApiAccess
    tokens: readonly AccessToken[]
    /** The token whose calls the log opens with; none: every call. */
    token?: number | null
  }>(), {
    token: null,
  })

  const backend = useApiBackend()
  const { t } = useTranslation()
  const { smAndDown } = useDisplay()

  const root = useTemplateRef<HTMLElement>('root')

  const entries = ref<ActivityEntry[]>([])
  const seen = ref<Map<ActivityFilter, ActivityEntry>>(new Map())
  const filter = ref<ActivityFilter>(props.token === null ? 'all' : filterOf({ id: props.token }))
  const page = ref(1)
  const lastPage = ref(1)
  const loading = ref(true)
  const failed = ref(false)
  const errors = ref<string[]>([])

  const columns = computed(() => activityColumns(props.kind, entries.value, backend.acrossServers))
  const options = computed(() => filterOptions(props.tokens, seen.value, t))

  let latest = 0

  async function load (): Promise<void> {
    const request = ++latest
    loading.value = true
    failed.value = false
    try {
      const result = await backend.activity(props.kind, filter.value, page.value)
      if (request !== latest) {
        return
      }
      entries.value = result.entries
      lastPage.value = result.lastPage
      seen.value = rememberTokens(seen.value, result.entries)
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

  function setFilter (value: ActivityFilter): void {
    filter.value = value ?? 'all'
    page.value = 1
    void load()
  }

  function setPage (value: number): void {
    if (value === page.value) {
      return
    }
    page.value = value
    void load()
  }

  /** The calls of one token of the tab (on its Engine, when the list names it), scrolled into view. */
  function showToken (id: number, engineId?: number | null): void {
    setFilter(filterOf({ id, engine_id: engineId }))
    root.value?.scrollIntoView?.({ behavior: 'smooth', block: 'start' })
  }

  onMounted(() => {
    void load()
  })

  defineExpose({ showToken, reload: load })
</script>

<style lang="scss" scoped>
// A bordered list inside the settings card, not a card in the card.
.api-flat-list {
  border: 1px solid var(--v-gray-lighten3);
  border-radius: 8px;
  overflow: hidden;
}

.api-activity__header {
  gap: 12px 16px;
}

.api-activity__filter {
  flex: 0 1 280px;
  min-width: 200px;
}

.api-activity__table {
  background: transparent;

  th {
    font-weight: 600;
    white-space: nowrap;
  }
}

.api-activity__cards {
  list-style: none;
  padding: 8px;
  margin: 0;
}

.api-activity-card {
  border: 1px solid var(--v-gray-lighten3);
  border-radius: 8px;
  padding: 12px 16px;
  margin-bottom: 8px;

  &:last-child {
    margin-bottom: 0;
  }
}

.api-activity-card__field {
  gap: 12px;
  align-items: baseline;
}

.api-activity-card__label {
  flex: 0 0 96px;
}

.api-activity__skeleton {
  background: transparent;
}
</style>
