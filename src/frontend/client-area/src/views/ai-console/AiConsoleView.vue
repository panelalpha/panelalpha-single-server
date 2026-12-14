<template>
  <div
    class="ai-console-page"
    data-testid="ai-console-page"
  >
    <ai-console-top-bar
      :active-id="pendingId ?? store.activeId"
      :can-configure="Boolean(store.info?.can_configure)"
      :conversation="openId !== null"
      :conversations="store.conversations"
      :created-at="openSummary?.created_at ?? null"
      :loading="store.listLoading"
      :message-count="messageCount"
      :tab="tab"
      :tabs="tabs"
      :title="headerTitle"
      @all="historyModal?.open()"
      @delete="openDelete"
      @new="startNew"
      @open="openConversation"
      @rename="openRename"
      @update:tab="setTab"
    />

    <v-divider />

    <div
      class="px-6"
      data-testid="ai-console-page-content"
    >
      <div
        v-show="tab === 'chat'"
        data-testid="ai-console-chat-tab"
      >
        <ai-console-conversation-bar
          :allowed-count="(store.detail?.allowed_tools ?? []).length"
          :auto-approve="store.autoApprove"
          :context="store.detail?.context ?? null"
          :conversation="Boolean(store.detail) && !loadingDetail"
          :saving="store.savingPreferences"
          @permissions="setTab('permissions')"
          @update:auto-approve="void store.setAutoApprove($event)"
        />

        <v-container class="pt-0 pb-0">
          <div
            ref="frame"
            class="ai-console"
            data-testid="ai-console"
          >
            <main
              ref="main"
              class="ai-console__main"
              data-testid="ai-console-main"
            >
              <div class="ai-console__body">
                <div
                  v-if="loadingDetail"
                  :aria-label="t('heading.aiConsole.loadingConversation')"
                  class="ai-console__skeleton"
                  data-testid="ai-console-loading"
                  role="status"
                >
                  <div class="ai-console__skeleton-column">
                    <div class="ai-console__skeleton-user">
                      <span class="ai-console__bar ai-console__bar--bubble" />
                    </div>

                    <div class="ai-console__skeleton-turn">
                      <span class="ai-console__dot" />

                      <div class="ai-console__skeleton-lines">
                        <span class="ai-console__bar ai-console__bar--short" />
                        <span class="ai-console__bar" />
                        <span class="ai-console__bar" />
                        <span class="ai-console__bar ai-console__bar--mid" />
                      </div>
                    </div>

                    <div class="ai-console__skeleton-user">
                      <span class="ai-console__bar ai-console__bar--bubble ai-console__bar--narrow" />
                    </div>

                    <div class="ai-console__skeleton-turn">
                      <span class="ai-console__dot" />

                      <div class="ai-console__skeleton-lines">
                        <span class="ai-console__bar" />
                        <span class="ai-console__bar ai-console__bar--mid" />
                      </div>
                    </div>
                  </div>
                </div>

                <ai-console-intro
                  v-else-if="showIntro"
                  :can-configure="Boolean(store.info?.can_configure)"
                  :configured="!store.info || store.configured"
                  :disabled="!store.configured || store.sending"
                  :name="firstName"
                  :skills="store.info?.skills ?? []"
                  @suggest="composer?.sendText($event)"
                />

                <ai-console-thread
                  v-else
                  :approvals="store.pendingApprovals"
                  :approving="store.approving"
                  :compacting="store.compacting"
                  :compactions="store.detail?.compactions ?? []"
                  :conversation-id="store.detail?.id ?? null"
                  :error="failure.error"
                  :error-code="failure.code"
                  :has-more="store.hasMore"
                  :live="store.live"
                  :loading-older="store.loadingOlder"
                  :messages="store.detail?.messages ?? []"
                  :optimistic="store.optimistic"
                  :sending="store.sending"
                  :status="store.status"
                  :upgrade="failure.upgrade"
                  @answer="void store.send($event)"
                  @continue="void store.send(t('heading.aiConsole.turn.continueMessage'))"
                  @decide="(decisions, reasons, allow) => void store.approve(decisions, reasons, allow)"
                  @load-older="void store.loadOlder()"
                  @open-image="lightbox?.open($event)"
                  @retry="void store.retry()"
                />
              </div>

              <ai-console-composer
                ref="composer"
                :blocked-reason="blockedReason"
                :busy="store.busy"
                :can-compact="Boolean(store.detail && store.detail.messages.length > 0)"
                :drop-target="main"
                :sending="store.sending"
                :stopping="store.stopping"
                :submit="submit"
                @compact="void store.compact()"
                @stop="void store.stop()"
              />
            </main>
          </div>
        </v-container>
      </div>

      <ai-console-activity
        v-if="tab === 'activity' && store.detail"
        :conversation-id="store.detail.id"
        :refresh-key="sideTabsKey"
      />

      <ai-console-files
        v-else-if="tab === 'files'"
        :files="files"
        :loading="filesLoading"
        @open-image="lightbox?.open($event)"
      />

      <ai-console-permissions
        v-else-if="tab === 'permissions'"
        :auto-approve="store.autoApprove"
        :grants="grants"
        :revoking="revoking"
        :saving="store.savingPreferences"
        @revoke="revoke"
        @update:auto-approve="void store.setAutoApprove($event)"
      />
    </div>

    <ai-console-rename-modal ref="renameModal" />

    <ai-console-delete-modal
      ref="deleteModal"
      @deleted="onDeleted"
    />

    <ai-console-history-modal
      ref="historyModal"
      :active-id="pendingId ?? store.activeId"
      :conversations="store.conversations"
      :loading="store.listLoading"
      @delete="openDeleteOf"
      @open="openConversation"
      @rename="openRenameOf"
    />

    <ai-console-image-lightbox ref="lightbox" />
  </div>
</template>

<script lang="ts" setup>
  import type { AiConsoleTab } from './ai-console-tabs'
  // next-only (package `panelalpha/ai-console`): the AI Console, laid out as a project's page. The top bar (`AiConsoleTopBar`): the open
  // conversation's title with its chat switcher, when it started and its messages, New chat, History, Settings and Delete chat, then its
  // tabs (`?tab=`, so a refresh keeps the tab). Chat: the "Conversation" row (Auto-approve, the allowed tools, the context) over the console
  // card, the thread and its composer; Activity: every tool call and how it was let run; Files: the uploads and the tools' images;
  // Permissions: Auto-approve and the tools allowed in this chat. `/ai-console/:id` is a conversation,
  // `/ai-console` a new one that the first message creates. Live events come through the store.
  import type { ConversationFile, ConversationSummary } from './ai-console.api'
  import { useTranslation } from 'i18next-vue'
  import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, useTemplateRef, watch } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import { useDisplay } from 'vuetify'
  import { useSessionStore } from '@/shared/session/session.store'
  import { consoleHeight } from './ai-console-layout'
  import { turnFailure } from './ai-console-live'
  import { queryWithTab, tabFromQuery } from './ai-console-tabs'
  import { isBusyStatus } from './ai-console-timeline'
  import { getActivity, listFiles } from './ai-console.api'
  import { useAiConsoleStore } from './ai-console.store'
  import AiConsoleActivity from './AiConsoleActivity.vue'
  import AiConsoleComposer from './AiConsoleComposer.vue'
  import AiConsoleConversationBar from './AiConsoleConversationBar.vue'
  import AiConsoleDeleteModal from './AiConsoleDeleteModal.vue'
  import AiConsoleFiles from './AiConsoleFiles.vue'
  import AiConsoleHistoryModal from './AiConsoleHistoryModal.vue'
  import AiConsoleImageLightbox from './AiConsoleImageLightbox.vue'
  import AiConsoleIntro from './AiConsoleIntro.vue'
  import AiConsolePermissions from './AiConsolePermissions.vue'
  import AiConsoleRenameModal from './AiConsoleRenameModal.vue'
  import AiConsoleThread from './AiConsoleThread.vue'
  import AiConsoleTopBar from './AiConsoleTopBar.vue'

  const { t } = useTranslation()
  const route = useRoute()
  const router = useRouter()
  const store = useAiConsoleStore()
  const session = useSessionStore()
  const { mobile } = useDisplay()

  const frame = useTemplateRef<HTMLElement>('frame')
  const main = useTemplateRef<HTMLElement>('main')
  const composer = useTemplateRef('composer')
  const renameModal = useTemplateRef('renameModal')
  const deleteModal = useTemplateRef('deleteModal')
  const historyModal = useTemplateRef('historyModal')
  const lightbox = useTemplateRef('lightbox')

  const failure = computed(() => turnFailure(store.live, store.detail))

  // The row just clicked, until the route reaches it: the thread shows the skeleton at once, not the screen it leaves.
  const pendingId = ref<string | null>(null)

  // The card fills the window below the page title, so only the thread scrolls and the composer stays in view.
  const height = ref<number | null>(null)
  const frameHeight = computed(() => (height.value === null ? 'auto' : `${height.value}px`))

  const routeId = computed(() => {
    const id = route.params.id
    return typeof id === 'string' && id !== '' ? id : null
  })

  // A conversation is asked for but not read yet: the skeleton, never the empty "What can I help with?" screen.
  const loadingDetail = computed(() => {
    if (store.optimistic || store.live) {
      return false
    }
    if (pendingId.value !== null && pendingId.value !== store.detail?.id) {
      return true
    }
    return store.detailLoading || (routeId.value !== null && store.detail?.id !== routeId.value)
  })

  const showIntro = computed(() => {
    if (store.optimistic || (store.live && store.live.steps.length > 0)) {
      return false
    }
    return !store.activeId || (store.detail !== null && store.detail.messages.length === 0 && !store.busy)
  })

  /** The conversation shown or on its way (the row just clicked, the route's); `null`: a new chat. */
  const openId = computed(() => pendingId.value ?? routeId.value ?? store.detail?.id ?? null)

  /** What the top bar says about it: the stored conversation once read, its row of the list meanwhile. */
  const openSummary = computed<ConversationSummary | null>(() => {
    const id = openId.value
    if (id === null) {
      return null
    }
    return store.detail?.id === id ? store.detail : (store.conversations.find(row => row.id === id) ?? null)
  })

  const headerTitle = computed(() => {
    if (openId.value === null) {
      return t('heading.aiConsole.header.newChat')
    }
    return openSummary.value?.title || t('heading.aiConsole.untitled')
  })

  const messageCount = computed(() => {
    const detail = store.detail
    return detail && detail.id === openId.value ? (detail.message_count ?? detail.messages.length) : 0
  })

  const tab = computed<AiConsoleTab>(() => tabFromQuery(route.query, openId.value !== null))

  const grants = computed(() => {
    const detail = store.detail
    if (!detail) {
      return []
    }
    return detail.allowed_tool_grants ?? (detail.allowed_tools ?? []).map(tool => ({ tool, granted_at: null }))
  })

  // The Activity and Files tabs' counts (and the Files tab's list): read when a conversation opens and again when its turn stops.
  const activityTotal = ref(0)
  const files = shallowRef<ConversationFile[]>([])
  const filesLoading = ref(false)
  const sideTabsKey = ref(0)
  let sideRead = 0

  async function loadSideTabs (id: string | null): Promise<void> {
    const read = ++sideRead
    if (id === null) {
      activityTotal.value = 0
      files.value = []
      return
    }
    filesLoading.value = true
    const [activity, images] = await Promise.allSettled([getActivity(id, { perPage: 1 }), listFiles(id)])
    if (read !== sideRead) {
      return
    }
    activityTotal.value = activity.status === 'fulfilled' ? activity.value.meta.total : 0
    files.value = images.status === 'fulfilled' ? images.value : []
    filesLoading.value = false
  }

  watch(() => store.detail?.id ?? null, id => {
    files.value = []
    activityTotal.value = 0
    void loadSideTabs(id)
  }, { immediate: true })

  // A turn ended, paused for an approval or failed: its calls and images are stored.
  watch(() => store.status, (next, previous) => {
    if (previous !== null && previous !== undefined && next !== previous && !isBusyStatus(next) && store.detail) {
      sideTabsKey.value += 1
      void loadSideTabs(store.detail.id)
    }
  })

  const tabs = computed(() => [
    { key: 'chat' as const },
    { key: 'activity' as const, badge: activityTotal.value },
    { key: 'files' as const, badge: files.value.length },
    { key: 'permissions' as const, badge: grants.value.length },
  ])

  function setTab (next: AiConsoleTab): void {
    if (next !== tab.value) {
      void router.replace({ query: queryWithTab(route.query, next) })
    }
  }

  // The tool whose revoke is on its way (its × waits).
  const revoking = ref<string | null>(null)

  async function revoke (tool: string): Promise<void> {
    revoking.value = tool
    try {
      await store.revokeTool(tool)
    } finally {
      revoking.value = null
    }
  }

  const firstName = computed(() => {
    const name = session.user?.name
    return typeof name === 'string' ? (name.trim().split(/\s+/, 1)[0] ?? '') : ''
  })

  const blockedReason = computed(() => {
    if (store.info && !store.configured) {
      return t('heading.aiConsole.composer.hint.notConfigured')
    }
    if (store.awaitingApproval) {
      return t('heading.aiConsole.composer.hint.approval')
    }
    return null
  })

  async function submit (text: string, files: File[]): Promise<boolean> {
    const result = await store.send(text, files)
    if (typeof result === 'string') {
      await router.push(`/ai-console/${result}`)
    }
    return result !== false
  }

  function startNew (): void {
    pendingId.value = null
    void router.push('/ai-console')
  }

  function openConversation (id: string): void {
    if (id !== routeId.value) {
      pendingId.value = id
    }
  }

  function openRenameOf (row: ConversationSummary): void {
    renameModal.value?.open(row)
  }

  function openDeleteOf (row: ConversationSummary): void {
    deleteModal.value?.open(row)
  }

  function summaryOfOpen (): ConversationSummary | null {
    const open = openSummary.value
    return open ? { id: open.id, title: open.title, status: open.status, created_at: open.created_at, updated_at: open.updated_at } : null
  }

  function openRename (): void {
    const row = summaryOfOpen()
    if (row) {
      renameModal.value?.open(row)
    }
  }

  function openDelete (): void {
    const row = summaryOfOpen()
    if (row) {
      deleteModal.value?.open(row)
    }
  }

  function onDeleted (id: string): void {
    if (routeId.value === id) {
      void router.replace('/ai-console')
    }
  }

  function measure (): void {
    const element = frame.value
    if (element && element.offsetParent !== null) {
      height.value = consoleHeight(element.getBoundingClientRect().top + window.scrollY, window.innerHeight, mobile.value)
    }
  }

  watch(routeId, async id => {
    pendingId.value = null
    const opened = await store.open(id)
    if (!opened && id !== null && routeId.value === id) {
      await router.replace('/ai-console')
    }
  }, { immediate: true })

  watch(mobile, () => measure())

  // The card is measured where it shows: back on the Chat tab (hidden, it has no place on the page).
  watch(tab, next => {
    if (next === 'chat') {
      void nextTick(measure)
    }
  })

  // A navigation the history started and the router refused (or that did not change the route): drop the skeleton.
  const removeAfterEach = router.afterEach((_to, _from, failure) => {
    if (failure) {
      pendingId.value = null
    }
  })

  // The page title, a trial bar or an alert above the card can change its top after the first paint.
  let observer: ResizeObserver | null = null

  onMounted(() => {
    void store.loadInfo()
    void store.loadList()
    void nextTick(measure)
    window.addEventListener('resize', measure)
    if (typeof ResizeObserver === 'function') {
      observer = new ResizeObserver(() => measure())
      observer.observe(document.body)
    }
  })

  onBeforeUnmount(() => {
    removeAfterEach()
    window.removeEventListener('resize', measure)
    observer?.disconnect()
    store.close()
  })
</script>

<style lang="scss" scoped>
// The thread and its composer straight on the page under the "Conversation" row, as the Backups list sits under its title (no card):
// the area is as wide as the page's content, its height is set from the window (`consoleHeight`), the composer stays at its bottom and
// the thread scrolls with its scrollbar at the content's edge. The messages and the composer share one centred column
// (`--ai-console-column`).
.ai-console {
  --ai-console-column: 960px;

  display: flex;
  flex-direction: column;
  height: v-bind(frameHeight);
  min-height: 440px;
  overflow: hidden;
}

.ai-console__icon {
  flex-shrink: 0;
  color: var(--v-gray-darken1);

  // The shell paints every icon dark (`div:not(.status-indicator) .v-icon`); here an icon takes the colour of its text.
  :deep(.v-icon) {
    color: inherit;
  }
}

.ai-console__main {
  position: relative;
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  min-width: 0;
  min-height: 0;
}

.ai-console__body {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  min-height: 0;
}

// The loading thread: the shapes of a conversation (a bubble on the right, the lines of an answer), pulsing.
.ai-console__skeleton {
  flex: 1 1 auto;
  min-height: 0;
  overflow: hidden;
}

.ai-console__skeleton-column {
  display: flex;
  flex-direction: column;
  gap: 28px;
  max-width: var(--ai-console-column);
  margin: 0 auto;
  padding: 24px 0;
}

.ai-console__skeleton-user {
  display: flex;
  justify-content: flex-end;
}

.ai-console__skeleton-turn {
  display: flex;
  gap: 14px;
}

.ai-console__skeleton-lines {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  gap: 10px;
  padding-top: 4px;
}

.ai-console__dot,
.ai-console__bar {
  display: block;
  background: var(--v-skeleton-base);
  animation: ai-console-pulse 1.6s ease-in-out infinite;
}

.ai-console__dot {
  flex: 0 0 28px;
  width: 28px;
  height: 28px;
  border-radius: 50%;
}

.ai-console__bar {
  height: 14px;
  border-radius: 7px;

  &--short {
    width: 35%;
  }

  &--mid {
    width: 70%;
  }

  &--bubble {
    width: 42%;
    height: 44px;
    border-radius: 18px;
  }

  &--narrow {
    width: 28%;
  }
}

@keyframes ai-console-pulse {
  50% {
    opacity: 0.45;
  }
}

@media (prefers-reduced-motion: reduce) {
  .ai-console__dot,
  .ai-console__bar {
    animation: none;
  }
}
</style>
