<template>
  <div
    class="ai-history"
    data-testid="ai-console-history"
  >
    <div class="ai-history__top">
      <p class="ai-history__heading">
        {{ t('heading.aiConsole.conversations') }}
      </p>

      <div
        v-if="conversations.length > 0"
        class="ai-history__search"
      >
        <v-icon
          class="ai-history__search-icon"
          icon="$search"
          size="16"
        />

        <input
          v-model="query"
          :aria-label="t('heading.aiConsole.search.label')"
          class="ai-history__search-input"
          data-testid="ai-console-search"
          :placeholder="t('heading.aiConsole.search.placeholder')"
          type="search"
          @keydown.esc.stop="query = ''"
        >
      </div>
    </div>

    <nav
      :aria-label="t('heading.aiConsole.conversations')"
      class="ai-history__list"
    >
      <div
        v-if="loading && conversations.length === 0"
        class="ai-history__loading"
        role="status"
      >
        <span
          v-for="index in 5"
          :key="index"
          class="ai-history__placeholder"
        />
      </div>

      <p
        v-else-if="conversations.length === 0"
        class="ai-history__empty"
      >
        {{ t('heading.aiConsole.noConversations') }}
      </p>

      <p
        v-else-if="groups.length === 0"
        class="ai-history__empty"
        data-testid="ai-console-search-empty"
      >
        {{ t('heading.aiConsole.search.empty', { query: query.trim() }) }}
      </p>

      <section
        v-for="group in groups"
        :key="group.key"
        class="ai-history__group"
      >
        <h2 class="ai-history__group-title">
          {{ t(`heading.aiConsole.groups.${group.key}`) }}
        </h2>

        <div
          v-for="row in group.items"
          :key="row.id"
          class="ai-history__row"
          :class="{ 'ai-history__row--active': row.id === activeId, 'ai-history__row--menu': menuFor === row.id }"
          :data-testid="`ai-console-row-${row.id}`"
        >
          <router-link
            :aria-current="row.id === activeId ? 'page' : undefined"
            class="ai-history__link"
            :title="titleOf(row)"
            :to="`/ai-console/${row.id}`"
            @click="emit('open', row.id)"
          >
            <span class="ai-history__title">{{ titleOf(row) }}</span>

            <span
              v-if="isBusyStatus(row.status)"
              :aria-label="t(`heading.aiConsole.status.${row.status}`)"
              class="ai-history__status"
              role="img"
            >
              <v-progress-circular
                color="primary"
                indeterminate
                size="12"
                width="2"
              />
            </span>

            <span
              v-else-if="row.status === 'awaiting_approval' || row.status === 'failed'"
              :aria-label="t(`heading.aiConsole.status.${row.status}`)"
              class="ai-history__status"
              role="img"
            >
              <span
                class="ai-history__dot"
                :class="`ai-history__dot--${row.status}`"
              />
            </span>
          </router-link>

          <v-menu
            location="bottom end"
            @update:model-value="menuFor = $event ? row.id : null"
          >
            <template #activator="{ props: menuProps }">
              <AppButton
                v-bind="menuProps"
                :aria-label="t('heading.aiConsole.menu.more', { title: titleOf(row) })"
                class="ai-history__menu"
                :data-testid="`ai-console-row-menu-${row.id}`"
                kind="row-action"
                size="x-small"
              >
                <v-icon
                  icon="$morevertical"
                  size="16"
                />
              </AppButton>
            </template>

            <v-list density="compact">
              <v-list-item
                data-testid="ai-console-row-rename"
                prepend-icon="$edit"
                :title="t('heading.aiConsole.menu.rename')"
                @click="emit('rename', row)"
              />

              <v-list-item
                base-color="error"
                data-testid="ai-console-row-delete"
                prepend-icon="$trash"
                :title="t('heading.aiConsole.menu.delete')"
                @click="emit('delete', row)"
              />
            </v-list>
          </v-menu>
        </div>
      </section>
    </nav>
  </div>
</template>

<script lang="ts" setup>
  // The conversations of the AI Console, in the "See all chats" dialog: a search, then the conversations newest first in Today / Yesterday /
  // Previous 7 days / Older. A row links to its conversation and shows what runs there (spinner, an amber dot waiting for approval, a red
  // dot after a failure); its menu renames or deletes it.
  import type { ConversationSummary } from './ai-console.api'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref } from 'vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import { filterConversations, groupConversations, isBusyStatus } from './ai-console-timeline'

  const props = defineProps<{
    conversations: ConversationSummary[]
    activeId: string | null
    loading: boolean
  }>()

  const emit = defineEmits<{
    open: [id: string]
    rename: [row: ConversationSummary]
    delete: [row: ConversationSummary]
  }>()

  const { t } = useTranslation()

  const query = ref('')
  const menuFor = ref<string | null>(null)

  const groups = computed(() => groupConversations(filterConversations(props.conversations, query.value, t('heading.aiConsole.untitled'))))

  function titleOf (row: ConversationSummary): string {
    return row.title || t('heading.aiConsole.untitled')
  }
</script>

<style lang="scss" scoped>
// The shell paints every icon dark (`div:not(.status-indicator) .v-icon`); here an icon takes the colour of its text.
.ai-history :deep(.v-icon) {
  color: inherit;
}

.ai-history {
  display: flex;
  flex-direction: column;
  max-height: min(560px, calc(100dvh - 140px));
  border: 1px solid var(--v-gray-lighten4);
  border-radius: 12px;
  background: var(--v-sheet-surface);
  box-shadow: var(--v-ai-console-composer-shadow);
  overflow: hidden;
}

.ai-history__top {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 14px 12px 8px;
}

.ai-history__heading {
  margin: 0 4px;
  color: var(--v-text-darken1);
  font-size: 14px;
  font-weight: 700;
  line-height: 20px;
}

.ai-history__search {
  position: relative;
  display: flex;
  align-items: center;
}

.ai-history__search-icon {
  position: absolute;
  inset-inline-start: 10px;
  color: var(--v-gray-darken1);
  pointer-events: none;
}

.ai-history__search-input {
  width: 100%;
  height: 36px;
  padding: 0 10px 0 34px;
  border: 1px solid transparent;
  border-radius: 10px;
  background: var(--v-gray-lighten5);
  color: var(--v-text-base);
  font-size: 14px;
  outline: none;
  transition: border-color 0.15s ease, background-color 0.15s ease;

  &::placeholder {
    color: var(--v-gray-darken1);
  }

  &:focus {
    border-color: var(--v-primary-base);
    background: var(--v-sheet-surface);
  }
}

.ai-history__list {
  flex: 1 1 auto;
  min-height: 0;
  padding: 0 8px 10px;
  overflow-y: auto;
  overscroll-behavior: contain;
}

.ai-history__loading {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 12px 8px;
}

.ai-history__placeholder {
  height: 14px;
  border-radius: 7px;
  background: var(--v-skeleton-base);

  &:nth-child(odd) {
    width: 80%;
  }
}

.ai-history__empty {
  margin: 8px 8px 12px;
  color: var(--v-gray-darken1);
  font-size: 14px;
  line-height: 20px;
}

.ai-history__group + .ai-history__group {
  margin-top: 12px;
}

.ai-history__group-title {
  margin: 4px 8px;
  color: var(--v-gray-darken1);
  font-size: 12px;
  font-weight: 700;
  letter-spacing: 0.02em;
  line-height: 20px;
}

.ai-history__row {
  position: relative;
  display: flex;
  align-items: center;
  border-radius: 10px;
  transition: background-color 0.12s ease;

  &:hover,
  &--menu {
    background: var(--v-gray-lighten5);
  }

  &--active,
  &--active:hover {
    background: var(--v-primary-lighten4);
  }
}

.ai-history__link {
  display: flex;
  flex: 1 1 auto;
  align-items: center;
  gap: 8px;
  min-width: 0;
  height: 38px;
  padding: 0 10px;
  border-radius: 10px;
  color: var(--v-text-base);
  text-decoration: none;

  &:focus-visible {
    outline: 2px solid var(--v-primary-base);
    outline-offset: -2px;
  }
}

.ai-history__title {
  flex: 1 1 auto;
  min-width: 0;
  overflow: hidden;
  font-size: 14px;
  line-height: 20px;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.ai-history__row--active .ai-history__title {
  color: var(--v-text-darken1);
  font-weight: 700;
}

.ai-history__status {
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  width: 16px;
  height: 16px;
}

.ai-history__dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;

  &--awaiting_approval {
    background: var(--v-warning-base);
    box-shadow: 0 0 0 3px var(--v-warning-lighten5);
  }

  &--failed {
    background: var(--v-error-base);
    box-shadow: 0 0 0 3px var(--v-error-lighten5);
  }
}

// The ⋮ of a row shows on hover, on focus and while its menu is open; it takes the place of the status so the title keeps its width.
.ai-history__menu {
  position: absolute;
  inset-inline-end: 4px;
  opacity: 0;
  transition: opacity 0.12s ease;

  .ai-history__row:hover &,
  .ai-history__row:focus-within &,
  .ai-history__row--menu & {
    opacity: 1;
  }
}

.ai-history__row:hover .ai-history__link,
.ai-history__row:focus-within .ai-history__link,
.ai-history__row--menu .ai-history__link {
  padding-inline-end: 36px;
}

.ai-history__row:hover .ai-history__status,
.ai-history__row:focus-within .ai-history__status,
.ai-history__row--menu .ai-history__status {
  visibility: hidden;
}

@media (hover: none) {
  .ai-history__menu {
    opacity: 1;
  }

  .ai-history__link {
    padding-inline-end: 36px;
  }
}
</style>
