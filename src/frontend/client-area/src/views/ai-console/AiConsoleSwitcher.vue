<template>
  <div
    class="ai-switcher"
    data-testid="ai-console-switcher"
  >
    <v-text-field
      ref="search"
      v-model="query"
      :aria-label="t('heading.aiConsole.search.label')"
      class="ai-switcher__search"
      data-testid="ai-console-switcher-search"
      hide-details
      :placeholder="t('heading.aiConsole.switcher.search')"
      prepend-inner-icon="$search"
      variant="underlined"
      @keydown.esc.stop="query = ''"
    />

    <nav
      :aria-label="t('heading.aiConsole.conversations')"
      class="ai-switcher__list"
    >
      <div
        v-if="loading && conversations.length === 0"
        class="ai-switcher__loading"
        role="status"
      >
        <span
          v-for="index in 3"
          :key="index"
          class="ai-switcher__placeholder"
        />
      </div>

      <p
        v-else-if="conversations.length === 0"
        class="ai-switcher__empty p-3 gray-text"
      >
        {{ t('heading.aiConsole.noConversations') }}
      </p>

      <p
        v-else-if="groups.length === 0"
        class="ai-switcher__empty p-3 gray-text"
        data-testid="ai-console-switcher-empty"
      >
        {{ t('heading.aiConsole.search.empty', { query: query.trim() }) }}
      </p>

      <section
        v-for="group in groups"
        :key="group.key"
        class="ai-switcher__group"
      >
        <h6 class="ai-switcher__group-title">
          {{ t(`heading.aiConsole.switcher.${group.key}`) }}
        </h6>

        <router-link
          v-for="row in group.items"
          :key="row.id"
          :aria-current="row.id === activeId ? 'page' : undefined"
          class="ai-switcher__row"
          :class="{ 'ai-switcher__row--active': row.id === activeId }"
          :data-testid="`ai-console-switcher-row-${row.id}`"
          :title="titleOf(row)"
          :to="`/ai-console/${row.id}`"
          @click="emit('open', row.id)"
        >
          <span class="ai-switcher__title">{{ titleOf(row) }}</span>

          <StatusLabel
            v-if="isBusyStatus(row.status)"
            class="ai-switcher__working"
            data-testid="ai-console-switcher-working"
            status="primary"
            :value="t('heading.aiConsole.status.running')"
          >
            <template #prepend>
              <v-progress-circular
                class="mr-1"
                color="primary"
                indeterminate
                size="10"
                width="2"
              />
            </template>
          </StatusLabel>

          <v-icon
            v-if="row.id === activeId"
            class="ai-switcher__check"
            data-testid="ai-console-switcher-current"
            icon="$check"
            size="16"
          />
        </router-link>
      </section>
    </nav>

    <div class="ai-switcher__footer">
      <AppButton
        data-testid="ai-console-switcher-all"
        kind="text"
        size="small"
        @click="emit('all')"
      >
        {{ t('button.aiConsole.seeAllChats') }}
      </AppButton>
    </div>
  </div>
</template>

<script lang="ts" setup>
  // The chat switcher under the title (and the History action) of the AI Console top bar, like a project's search under its title: a
  // search, the chats in Today / Earlier with a spinner and "Working" on a running one and a tick on the open one, then "See all chats"
  // (the full history with its rename and delete).
  import type { ConversationSummary } from './ai-console.api'
  import { useTranslation } from 'i18next-vue'
  import { computed, onMounted, ref, useTemplateRef } from 'vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import StatusLabel from '@/shared/ui/status-label/StatusLabel.vue'
  import { filterConversations, isBusyStatus, switcherGroups } from './ai-console-timeline'

  const props = defineProps<{
    conversations: ConversationSummary[]
    activeId: string | null
    loading: boolean
  }>()

  const emit = defineEmits<{
    open: [id: string]
    all: []
  }>()

  const { t } = useTranslation()

  const query = ref('')
  const search = useTemplateRef<{ focus: () => void }>('search')

  const groups = computed(() => switcherGroups(filterConversations(props.conversations, query.value, t('heading.aiConsole.untitled'))))

  function titleOf (row: ConversationSummary): string {
    return row.title || t('heading.aiConsole.untitled')
  }

  onMounted(() => search.value?.focus())
</script>

<style lang="scss" scoped>
// The panel lives in the overlay container, outside the top bar: its rules stand on their own class.
.ai-switcher {
  display: flex;
  flex-direction: column;
  width: 100%;
  max-height: min(480px, calc(100dvh - 160px));
  background: var(--v-sheet-surface);

  // The shell paints every icon dark (`div:not(.status-indicator) .v-icon`); here an icon takes the colour of its text.
  :deep(.v-icon) {
    color: inherit;
  }
}

.ai-switcher__search {
  flex: 0 0 auto;
  padding: 0 16px;
}

.ai-switcher__list {
  flex: 1 1 auto;
  min-height: 0;
  padding: 8px;
  overflow-y: auto;
  overscroll-behavior: contain;
}

.ai-switcher__loading {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 8px;
}

.ai-switcher__placeholder {
  height: 14px;
  border-radius: 7px;
  background: var(--v-skeleton-base);

  &:nth-child(odd) {
    width: 70%;
  }
}

.ai-switcher__empty {
  margin: 8px;
}

.ai-switcher__group + .ai-switcher__group {
  margin-top: 8px;
}

.ai-switcher__group-title {
  margin: 4px 8px;
  color: var(--v-gray-darken1);
  font-size: 12px;
  font-weight: 700;
  line-height: 20px;
}

.ai-switcher__row {
  display: flex;
  align-items: center;
  gap: 8px;
  min-height: 40px;
  padding: 0 10px;
  border-radius: 8px;
  color: var(--v-text-base);
  text-decoration: none;
  transition: background-color 0.12s ease;

  &:hover {
    background: var(--v-gray-lighten5);
  }

  &:focus-visible {
    outline: 2px solid var(--v-primary-base);
    outline-offset: -2px;
  }

  &--active {
    color: var(--v-text-darken1);
    font-weight: 700;
  }
}

.ai-switcher__title {
  flex: 1 1 auto;
  min-width: 0;
  overflow: hidden;
  font-size: 14px;
  line-height: 20px;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.ai-switcher__working {
  flex-shrink: 0;
}

.ai-switcher__check {
  flex-shrink: 0;
  color: var(--v-primary-base);
}

.ai-switcher__footer {
  display: flex;
  flex: 0 0 auto;
  justify-content: center;
  padding: 6px 8px;
  border-top: 1px solid var(--v-gray-lighten4);
}
</style>
