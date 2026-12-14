<template>
  <div
    class="ai-activity"
    data-testid="ai-console-activity"
  >
    <PageTitle
      :title="t('heading.aiConsole.activity.title')"
      variant="project"
    >
      <template #filters>
        <data-iterator-filter-controls
          :full-width-search="false"
          :search-placeholder="t('heading.aiConsole.activity.search')"
          :search-term="search"
          :show-search-term="true"
          @update:search-term="search = $event"
        />
      </template>
    </PageTitle>

    <v-container class="pt-0">
      <section class="ai-activity__card">
        <div
          v-if="loading && items.length === 0"
          class="ai-activity__loading"
          data-testid="ai-console-activity-loading"
          role="status"
        >
          <span
            v-for="index in 4"
            :key="index"
            class="ai-activity__placeholder"
          />
        </div>

        <p
          v-else-if="failed && items.length === 0"
          class="ai-activity__empty p-3 gray-text"
          data-testid="ai-console-activity-error"
        >
          {{ t('heading.aiConsole.activity.loadFailed') }}
        </p>

        <p
          v-else-if="items.length === 0"
          class="ai-activity__empty p-3 gray-text"
          data-testid="ai-console-activity-empty"
        >
          {{ search.trim() ? t('heading.aiConsole.activity.noMatch', { query: search.trim() }) : t('heading.aiConsole.activity.empty') }}
        </p>

        <ul
          v-else
          class="ai-activity__list"
        >
          <li
            v-for="item in items"
            :key="`${item.message_id}-${item.id}`"
            class="ai-activity__item"
            :class="`ai-activity__item--${item.status}`"
            :data-testid="`ai-console-activity-row-${item.id}`"
          >
            <button
              :aria-expanded="openId === item.id"
              class="ai-activity__head"
              data-testid="ai-console-activity-toggle"
              type="button"
              @click="toggle(item.id)"
            >
              <span
                :aria-label="t(`heading.aiConsole.activity.status.${item.status}`)"
                class="ai-activity__state"
                data-testid="ai-console-activity-status"
                role="img"
                :title="t(`heading.aiConsole.activity.status.${item.status}`)"
              >
                <v-icon
                  :icon="STATE_ICONS[item.status]"
                  size="12"
                />
              </span>

              <span class="ai-activity__what">
                <span
                  class="ai-activity__title"
                  :title="item.tool"
                >{{ activityTitle(item, translate) }}</span>

                <span
                  class="ai-activity__decision"
                  :class="item.decision ? `ai-activity__decision--${item.decision}` : ''"
                  data-testid="ai-console-activity-decision"
                >{{ decisionText(item) }}</span>
              </span>

              <span
                class="ai-activity__time p-4 gray-text"
                :title="item.at ? formatDate(item.at, { seconds: true }) : undefined"
              >{{ item.at ? formatDate(item.at, { time: true }) : '–' }}</span>

              <v-icon
                class="ai-activity__chevron"
                :class="{ 'ai-activity__chevron--open': openId === item.id }"
                icon="$chevrondown"
                size="16"
              />
            </button>

            <ai-console-tool-call-details
              v-if="openId === item.id"
              arguments-clipped
              :call="activityCallView(item, conversationId)"
              with-images
            />
          </li>
        </ul>

        <div
          v-if="page < lastPage && items.length > 0"
          class="ai-activity__more"
        >
          <AppButton
            data-testid="ai-console-activity-more"
            kind="secondary"
            :loading="loading"
            size="small"
            @click="void load(page + 1)"
          >
            {{ t('button.aiConsole.loadMore') }}
          </AppButton>
        </div>
      </section>
    </v-container>
  </div>
</template>

<script lang="ts" setup>
  // The Activity tab of a conversation: every tool call the agent made, newest first, a page at a time, with a search like the Backups
  // tab's: its tools in plain words and the arguments it is known by, how it ended (an icon), how it was let run (approved or rejected by
  // the user – with their reason –, auto-approved, allowed for this chat, no approval needed; "–" for a call from before the console kept
  // it) and when. A click opens its details: the whole arguments and result, and its images.
  import type { ActivityCall, ActivityStatus } from './ai-console.api'
  import { useTranslation } from 'i18next-vue'
  import { onBeforeUnmount, ref, watch } from 'vue'
  import { useDateFormat } from '@/shared/time/use-date-format'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import DataIteratorFilterControls from '@/shared/ui/data-iterator/DataIteratorFilterControls.vue'
  import PageTitle from '@/shared/ui/title-row/PageTitle.vue'
  import { activityCallView, activityTitle } from './ai-console-timeline'
  import { getActivity } from './ai-console.api'
  import AiConsoleToolCallDetails from './AiConsoleToolCallDetails.vue'

  const props = withDefaults(defineProps<{
    conversationId: string
    /** Changes when the conversation's calls may have changed (a turn ended): the list is read again. */
    refreshKey?: number
  }>(), {
    refreshKey: 0,
  })

  const { t } = useTranslation()
  const formatDate = useDateFormat()

  const STATE_ICONS: Readonly<Record<ActivityStatus, string>> = {
    ok: '$check',
    failed: '$close',
    rejected: '$minusCircle',
    pending: '$hand',
    skipped: '$minus',
  }

  const items = ref<ActivityCall[]>([])
  const page = ref(1)
  const lastPage = ref(1)
  const loading = ref(false)
  const failed = ref(false)
  const search = ref('')
  const openId = ref<string | null>(null)

  function translate (key: string, options?: Record<string, unknown>): string {
    return t(key, options)
  }

  function decisionText (item: ActivityCall): string {
    if (!item.decision) {
      return '–'
    }
    if (item.decision === 'rejected' && item.reason) {
      return t('heading.aiConsole.activity.decision.rejectedReason', { reason: item.reason })
    }
    return t(`heading.aiConsole.activity.decision.${item.decision}`)
  }

  function toggle (id: string): void {
    openId.value = openId.value === id ? null : id
  }

  // Only the latest read may write the list (a search typed while a page loads).
  let latest = 0

  async function load (next = 1): Promise<void> {
    const read = ++latest
    loading.value = true
    failed.value = false
    try {
      const answer = await getActivity(props.conversationId, { page: next, search: search.value })
      if (read !== latest) {
        return
      }
      items.value = next === 1 ? answer.data : [...items.value, ...answer.data]
      page.value = answer.meta.current_page
      lastPage.value = answer.meta.last_page
    } catch {
      if (read === latest) {
        failed.value = true
      }
    } finally {
      if (read === latest) {
        loading.value = false
      }
    }
  }

  watch([() => props.conversationId, () => props.refreshKey, search], () => {
    void load(1)
  }, { immediate: true })

  onBeforeUnmount(() => {
    latest += 1
  })
</script>

<style lang="scss" scoped>
// The shell paints every icon dark (`div:not(.status-indicator) .v-icon`); here an icon takes the colour of its text.
.ai-activity :deep(.v-icon) {
  color: inherit;
}

.ai-activity__card {
  border: 1px solid var(--v-gray-lighten4);
  border-radius: 12px;
  background: var(--v-sheet-surface);
}

.ai-activity__loading {
  display: flex;
  flex-direction: column;
  gap: 14px;
  padding: 20px 24px;
}

.ai-activity__placeholder {
  height: 16px;
  border-radius: 8px;
  background: var(--v-skeleton-base);

  &:nth-child(even) {
    width: 70%;
  }
}

.ai-activity__empty {
  margin: 0;
  padding: 24px;
}

.ai-activity__list {
  margin: 0;
  padding: 0;
  list-style: none;
}

.ai-activity__item {
  padding: 0 20px;

  & + & {
    border-top: 1px solid var(--v-gray-lighten4);
  }
}

.ai-activity__head {
  display: flex;
  align-items: center;
  gap: 12px;
  width: 100%;
  min-height: 56px;
  padding: 8px 0;
  color: var(--v-text-base);
  text-align: start;
  cursor: pointer;

  &:focus-visible {
    outline: 2px solid var(--v-primary-base);
    border-radius: 6px;
  }

  &:hover .ai-activity__chevron {
    color: var(--v-primary-base);
  }
}

.ai-activity__state {
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 22px;
  height: 22px;
  border-radius: 50%;
  background: var(--v-gray-lighten5);
  color: var(--v-gray-darken1);
}

.ai-activity__item--ok .ai-activity__state {
  background: var(--v-success-lighten5);
  color: var(--v-success-base);
}

.ai-activity__item--failed .ai-activity__state {
  background: var(--v-error-lighten5);
  color: var(--v-error-base);
}

.ai-activity__item--rejected .ai-activity__state,
.ai-activity__item--pending .ai-activity__state {
  background: var(--v-warning-lighten5);
  color: var(--v-warning-base);
}

.ai-activity__what {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.ai-activity__title {
  overflow: hidden;
  color: var(--v-text-darken1);
  font-size: 14px;
  font-weight: 600;
  line-height: 20px;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.ai-activity__decision {
  overflow: hidden;
  color: var(--v-gray-darken1);
  font-size: 13px;
  line-height: 18px;
  text-overflow: ellipsis;
  white-space: nowrap;

  &--rejected {
    color: var(--v-error-base);
  }

  &--waiting,
  &--auto_approved {
    color: var(--v-warning-base);
  }

  &--allowed {
    color: var(--v-primary-base);
  }
}

.ai-activity__time {
  flex-shrink: 0;
  white-space: nowrap;
}

.ai-activity__chevron {
  flex-shrink: 0;
  color: var(--v-gray-darken1);
  transition: transform 0.15s ease;

  &--open {
    transform: rotate(180deg);
  }
}

.ai-activity__more {
  display: flex;
  justify-content: center;
  padding: 12px;
  border-top: 1px solid var(--v-gray-lighten4);
}

@media (max-width: 575.98px) {
  .ai-activity__item {
    padding: 0 12px;
  }

  .ai-activity__head {
    flex-wrap: wrap;
  }

  .ai-activity__time {
    order: 3;
    width: 100%;
    padding-inline-start: 34px;
  }
}
</style>
