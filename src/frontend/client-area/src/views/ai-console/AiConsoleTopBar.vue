<template>
  <div
    class="w-100 top-bar"
    data-testid="ai-console-top-bar"
  >
    <div class="px-6">
      <v-container
        class="top-bar__container px-0"
        :class="{
          'mt-8': !lgAndDown,
          'mt-6': lg,
          'mt-4': mdAndDown,
        }"
      >
        <v-row
          class="justify-space-between mx-0 align-start"
          :class="[mdAndDown ? 'flex-column' : 'flex-nowrap', conversation ? 'mb-6' : 'mb-4']"
        >
          <div class="d-flex align-center top-bar-title ai-top-bar__title">
            <router-link
              v-if="conversation && !mdAndDown"
              :aria-label="t('heading.aiConsole.header.back')"
              class="mr-6 back-button"
              data-testid="ai-console-back"
              to="/ai-console"
              @click="emit('new')"
            >
              <v-icon
                icon="$arrowleft"
                size="24"
              />
            </router-link>

            <div class="ai-top-bar__heading">
              <v-menu
                v-model="switcherOpen"
                :close-on-content-click="false"
                location="bottom start"
                max-width="calc(100vw - 32px)"
                :offset="4"
                transition="slide-y-transition"
                :width="420"
              >
                <template #activator="{ props: menuProps }">
                  <h1
                    v-bind="menuProps"
                    :aria-label="t('heading.aiConsole.header.switch', { title })"
                    class="top-bar-title__button ai-top-bar__name"
                    data-testid="ai-console-title"
                    role="button"
                    tabindex="0"
                    @keydown.enter.prevent="switcherOpen = true"
                    @keydown.space.prevent="switcherOpen = true"
                  >
                    <span class="ai-top-bar__name-text">{{ title }}</span>

                    <v-icon
                      class="ai-top-bar__chevron"
                      icon="$chevrondown"
                      size="24"
                    />
                  </h1>
                </template>

                <ai-console-switcher
                  :active-id="activeId"
                  :conversations="conversations"
                  :loading="loading"
                  @all="seeAll"
                  @open="pick"
                />
              </v-menu>

              <div
                v-if="conversation"
                class="d-flex flex-wrap align-center ai-top-bar__meta"
              >
                <span
                  class="p-3 gray-text mr-4 mt-3"
                  data-testid="ai-console-subtitle"
                >{{ subtitle }}</span>

                <AppButton
                  class="mt-3"
                  data-testid="ai-console-rename"
                  kind="field"
                  size="small"
                  @click="emit('rename')"
                >
                  <span class="text--heading p-4 font-weight-bold text-no-wrap">{{ t('button.aiConsole.rename') }}</span>
                </AppButton>
              </div>
            </div>
          </div>

          <div
            class="d-flex justify-start justify-lg-end align-center flex-wrap ai-top-bar__actions"
            :class="mdAndDown ? 'mt-4' : ''"
          >
            <BaseIconButton
              v-if="conversation"
              :aria-label="t('button.aiConsole.newChat')"
              class="top-bar__btn"
              data-testid="ai-console-new"
              icon="$pluscircle"
              :small="smAndDown"
              :text="t('button.aiConsole.newChat')"
              @click="emit('new')"
            />

            <BaseIconButton
              :aria-label="t('button.aiConsole.history')"
              class="top-bar__btn"
              data-testid="ai-console-history-toggle"
              icon="$clock"
              :small="smAndDown"
              :text="t('button.aiConsole.history')"
              @click.stop="switcherOpen = true"
            />

            <BaseIconButton
              v-if="canConfigure"
              :aria-label="t('button.aiConsole.settings')"
              class="top-bar__btn"
              data-testid="ai-console-model-settings"
              icon="$settings"
              :small="smAndDown"
              :text="t('button.aiConsole.settings')"
              :to="AI_CONSOLE_SETTINGS"
            />

            <BaseIconButton
              v-if="conversation"
              :aria-label="t('button.aiConsole.deleteChat')"
              class="top-bar__btn"
              color="error"
              data-testid="ai-console-delete"
              icon="$xcircle"
              :small="smAndDown"
              :text="t('button.aiConsole.deleteChat')"
              @click="emit('delete')"
            />
          </div>
        </v-row>

        <v-row
          v-if="conversation"
          class="row--small top-bar__tabs mt-0 px-0 mx-0"
        >
          <v-col
            class="py-0 px-0 d-flex"
            cols="12"
          >
            <v-tabs
              :aria-label="t('heading.aiConsole.tabs.label')"
              center-active
              data-testid="ai-console-tabs"
              :model-value="tab"
              next-icon="$chevronright"
              prev-icon="$chevronleft"
              show-arrows
              @update:model-value="emit('update:tab', $event as AiConsoleTab)"
            >
              <v-tab
                v-for="item in tabs"
                :key="item.key"
                v-ripple="false"
                class="p-1 font-weight-600 top-bar__item"
                :data-testid="`ai-console-tab-${item.key}`"
                :value="item.key"
              >
                {{ t(`heading.aiConsole.tabs.${item.key}`) }}

                <StatusLabel
                  v-if="item.badge !== undefined && item.badge > 0"
                  class="top-bar__chip ml-2"
                  :data-testid="`ai-console-tab-${item.key}-badge`"
                  status="gray"
                  :value="item.badge"
                />
              </v-tab>
            </v-tabs>
          </v-col>
        </v-row>
      </v-container>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import type { AiConsoleTab } from './ai-console-tabs'
  // The AI Console's top bar, laid out as a project's (`InstanceTopBar`): the back arrow (to a new chat), the conversation's title whose ▾
  // opens the chat switcher, "Started 2 hours ago · 12 messages" with a small Rename button under it, the labelled icon actions on the
  // right (New chat, History – the same switcher –, Settings, a red Delete chat) and the tab strip with its count badges. A new chat shows
  // only its title, History and Settings. Below 976px the back arrow goes (as a project's) and on a phone the actions are icons.
  import type { ConversationSummary } from './ai-console.api'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref } from 'vue'
  import { useDisplay } from 'vuetify'
  import { fromNow } from '@/shared/time/from-now'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import BaseIconButton from '@/shared/ui/buttons/BaseIconButton.vue'
  import StatusLabel from '@/shared/ui/status-label/StatusLabel.vue'
  import { AI_CONSOLE_SETTINGS } from './ai-console-layout'
  import AiConsoleSwitcher from './AiConsoleSwitcher.vue'

  const props = withDefaults(defineProps<{
    title: string
    /** A stored conversation is open: its subtitle, its actions and the tabs show. */
    conversation: boolean
    tab: AiConsoleTab
    tabs?: { key: AiConsoleTab, badge?: number }[]
    createdAt?: string | null
    messageCount?: number
    conversations?: ConversationSummary[]
    activeId?: string | null
    loading?: boolean
    canConfigure?: boolean
  }>(), {
    tabs: () => [],
    createdAt: null,
    messageCount: 0,
    conversations: () => [],
    activeId: null,
    loading: false,
    canConfigure: false,
  })

  const emit = defineEmits<{
    'new': []
    'open': [id: string]
    'all': []
    'rename': []
    'delete': []
    'update:tab': [tab: AiConsoleTab]
  }>()

  const { t } = useTranslation()
  const { lg, lgAndDown, mdAndDown, smAndDown } = useDisplay()

  const switcherOpen = ref(false)

  const subtitle = computed(() => {
    const messages = t('heading.aiConsole.header.messages', { count: props.messageCount })
    return props.createdAt ? `${t('heading.aiConsole.header.started', { time: fromNow(props.createdAt) })} · ${messages}` : messages
  })

  function pick (id: string): void {
    switcherOpen.value = false
    emit('open', id)
  }

  function seeAll (): void {
    switcherOpen.value = false
    emit('all')
  }
</script>

<style lang="scss" scoped>
// The project top bar's container (`InstanceTopBar`): legacy V2 `.container` has 12px on top and `.row` a -16px top margin.
.top-bar__container {
  padding-top: 12px;
  padding-bottom: 12px;

  > .v-row:not(.top-bar__tabs) {
    margin-top: -16px;
    gap: 0;
  }
}

// `InstanceTopBarTabs`: the row keeps the -12px bottom, the strip takes the row, a tab is 4px either side.
.top-bar__tabs {
  margin-bottom: -12px;

  .v-tabs {
    flex: 1 1 auto;
    min-width: 0;
  }
}

.v-tab {
  min-width: unset;
}

.top-bar__item.v-tab {
  padding-left: 4px !important;
  padding-right: 4px !important;

  &:hover,
  &.v-tab--selected {
    color: var(--v-primary-darken1);
  }
}

// `TopBarTitle`: the back arrow is grey and turns primary on hover.
.back-button {
  .v-icon {
    color: var(--v-back-icon-color);
  }

  &:hover .v-icon {
    color: rgb(var(--v-theme-primary));
  }
}

.ai-top-bar__title {
  min-width: 0;
  max-width: 100%;
}

.ai-top-bar__heading {
  min-width: 0;
  max-width: 100%;
}

// The h1 is the switcher's activator, as a project's title is its search's.
.ai-top-bar__name {
  display: flex;
  align-items: center;
  gap: 10px;
  width: max-content;
  max-width: 100%;
  min-width: 0;
  cursor: pointer;

  &:focus-visible {
    outline: 2px solid var(--v-primary-base);
    outline-offset: 2px;
  }
}

.ai-top-bar__name-text {
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.ai-top-bar__chevron {
  flex-shrink: 0;
}

.ai-top-bar__meta {
  margin-top: -4px;
}

.ai-top-bar__actions {
  flex-shrink: 0;
}

// A phone: the actions are icons (their names stay as `aria-label`), the title shrinks to its row.
@media (max-width: 575.98px) {
  .ai-top-bar__name {
    font-size: 26px;
    line-height: 34px;
  }

  // `BaseIconButton`'s own rules are three classes deep: these name one more.
  .ai-top-bar__actions.d-flex :deep(.v-btn.v-btn--vertical .v-btn__text) {
    display: none;
  }

  .ai-top-bar__actions.d-flex :deep(.v-btn.v-btn--vertical .v-icon) {
    margin-bottom: 0;
  }

  .ai-top-bar__actions.d-flex :deep(.v-btn.v-btn--vertical) {
    min-height: 44px;
  }
}

// A tab's count: the kit status chip at its own 24px (the project tabs' state chips are 32px with an icon).
.v-chip.status-label.top-bar__chip {
  --v-chip-height: 24px;

  height: 24px;
  padding: 0 8px;
}
</style>
