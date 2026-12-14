<template>
  <page-frame
    testid-prefix="connect-ai"
    :title="t('heading.connectAi.title')"
  >
    <template #sidebar>
      <mcp-tool-sidebar
        :active-view="activeView"
        :one-click="oneClick"
        @select="selectView"
      />
    </template>

    <AppMessage
      v-if="mcpOff && (isToolKey(activeView) || activeView === 'tokens')"
      class="mb-6"
      data-testid="connect-ai-mcp-off"
      role="alert"
      variant="warning"
    >
      <p>{{ t('heading.connectAi.mcpOff.text') }}</p>

      <template #action>
        <AppButton
          data-testid="connect-ai-mcp-off-settings"
          kind="primary"
          size="small"
          :to="ACCOUNT_MCP_TOKENS"
        >
          {{ t('heading.connectAi.mcpOff.openSettings') }}
        </AppButton>
      </template>
    </AppMessage>

    <template v-if="isToolKey(activeView)">
      <section class="connect-ai-tiles">
        <PageTitle
          :title="t('heading.connectAi.pick.title', { defaultValue: 'Choose Your AI Tool' })"
          title-testid="connect-ai-pick-title"
        />

        <AiToolTiles
          :label="t('heading.connectAi.pick.title', { defaultValue: 'Choose Your AI Tool' })"
          :model-value="activeView"
          :one-click="oneClick"
          @update:model-value="pickView"
        />
      </section>

      <mcp-tool-panel
        :has-active-token="store.hasActiveToken"
        :mcp-url="url"
        :oauth="oauth?.[activeView]"
        :tool="tools[activeView]"
        :tool-key="activeView"
        @create-token="openCreateModal"
        @go-claude-code="pickView('claudecode')"
        @go-tokens="selectView('tokens')"
        @select="pickView"
      />
    </template>

    <div v-else-if="activeView === 'tokens'">
      <PageTitle
        :title="t('heading.connectAi.serverUrl')"
        title-testid="connect-ai-server-url-title"
      />

      <mcp-code-well
        :code="url"
        code-testid="connect-ai-url"
        :copy-label="t('button.copyUrl')"
      />

      <p class="p-3 text--gray-darken1 mt-3 mb-8">
        {{ t('heading.connectAi.serverUrlHint') }}
      </p>

      <PageTitle
        :title="t('heading.connectAi.tokens')"
        title-testid="connect-ai-tokens-title"
      >
        <template #filters>
          <PageAddButton
            data-testid="connect-ai-create-token"
            :label="t('button.connectAi.createToken')"
            @click="openCreateModal"
          />
        </template>
      </PageTitle>

      <mcp-tokens-section
        @token-delete="deleteModal?.open($event)"
        @token-revoke="revokeModal?.open($event)"
      />
    </div>

    <mcp-capabilities v-else-if="activeView === 'capabilities'" />

    <mcp-activity-log v-else-if="activeView === 'activity-log'" />

    <api-token-modal
      ref="createModal"
      :access="access"
      :access-loading="accessLoading"
      :api="CONNECT_AI_TOKEN_DIALOG"
      kind="mcp"
      @created="onTokenMutated"
    />

    <mcp-token-revoke-modal
      ref="revokeModal"
      @token-revoked="onTokenMutated"
    />

    <mcp-token-delete-modal
      ref="deleteModal"
      @token-deleted="onTokenMutated"
    />
  </page-frame>
</template>

<script lang="ts" setup>
  import type { Translate } from '@/shared/i18n/translate'
  // The frame of the Connect AI screen. `activeView` is local state
  // (a reload starts on the first tool again), the tool panels and the three manage views are switched by it.
  import type { ApiAccess } from '@/entities/api-access/api-access.api'
  import { useTranslation } from 'i18next-vue'
  import { computed, onMounted, ref, useTemplateRef } from 'vue'
  import { emptyConnectAiAccess, loadConnectAiAccess } from '@/entities/api-access/connect-ai-access'
  import { CONNECT_AI_TOKEN_DIALOG } from '@/entities/api-access/token-api'
  import ApiTokenModal from '@/entities/api-access/ui/ApiTokenModal.vue'
  import { ACCOUNT_MCP_TOKENS, connectAiTools, isToolKey, oauthConnect, startTool, type ViewKey } from '@/entities/mcp/connect-ai-tools'
  import { useConnectAiStore } from '@/entities/mcp/connect-ai.store'
  import { mcpServerUrl } from '@/entities/mcp/mcp-url'
  import AiToolTiles from '@/entities/mcp/ui/AiToolTiles.vue'
  import McpTokenDeleteModal from '@/entities/mcp/ui/McpTokenDeleteModal.vue'
  import McpTokenRevokeModal from '@/entities/mcp/ui/McpTokenRevokeModal.vue'
  import McpTokensSection from '@/entities/mcp/ui/McpTokensSection.vue'
  import { useCapabilities } from '@/shared/session/use-capabilities'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import PageAddButton from '@/shared/ui/buttons/PageAddButton.vue'
  import McpCodeWell from '@/shared/ui/mcp/McpCodeWell.vue'
  import AppMessage from '@/shared/ui/message/AppMessage.vue'
  import PageFrame from '@/shared/ui/page-frame/PageFrame.vue'
  import PageTitle from '@/shared/ui/title-row/PageTitle.vue'
  import McpActivityLog from './McpActivityLog.vue'
  import McpCapabilities from './McpCapabilities.vue'
  import McpToolPanel from './McpToolPanel.vue'
  import McpToolSidebar from './McpToolSidebar.vue'

  const { t } = useTranslation()
  const store = useConnectAiStore()

  const url = computed(() => mcpServerUrl())
  const translate: Translate = key => t(key)
  const tools = computed(() => connectAiTools(translate, url.value))
  // `connect_ai` of `/home`: `oauth` where the panel is the OAuth authorization server of its `/mcp` (One-click connect), `commands`
  // where a token's commands are chosen from the owner's API settings.
  const offered = useCapabilities()
  const ownerSettings = computed(() => offered.value.connect_ai !== false && offered.value.connect_ai.commands)
  const oauth = computed(() => offered.value.connect_ai !== false && offered.value.connect_ai.oauth ? oauthConnect(translate, url.value) : null)
  const oneClick = computed(() => oauth.value !== null)
  // Claude (one click) where the panel signs tools in with OAuth, Claude Code where it does not.
  const activeView = ref<ViewKey>(startTool(oneClick.value))
  // The commands the token dialog offers (nothing until they are read, or when the read failed) and, where they are the owner's API
  // settings, the MCP switch; `null` while the read runs or after it failed.
  const access = ref<ApiAccess>(emptyConnectAiAccess())
  const accessLoading = ref(true)
  const mcpEnabled = ref<boolean | null>(null)
  const mcpOff = computed(() => ownerSettings.value && mcpEnabled.value === false)

  function selectView (key: ViewKey): void {
    activeView.value = key
    window.scrollTo({ top: 0, behavior: 'smooth' })
  }

  // A tile or a tab: the page stays where it is.
  function pickView (key: ViewKey): void {
    activeView.value = key
  }

  const createModal = useTemplateRef('createModal')
  const revokeModal = useTemplateRef('revokeModal')
  const deleteModal = useTemplateRef('deleteModal')

  /** Read once, on entry; the dialog holds its permissions' place while the read runs. */
  async function readAccess (): Promise<void> {
    try {
      access.value = await loadConnectAiAccess(ownerSettings.value)
      if (ownerSettings.value) {
        mcpEnabled.value = access.value.mcp.enabled
      }
    } catch {
      // The dialog offers no command choice: a new token gets every command.
    } finally {
      accessLoading.value = false
    }
  }

  function openCreateModal (): void {
    createModal.value?.openCreate()
  }

  // The frame's silent fetch plus the section's alerting one, when the section is mounted
  // (the tokens view). One request here, alerting only on that view.
  function onTokenMutated (): void {
    void store.fetchTokens({ alertOnError: activeView.value === 'tokens' })
  }

  onMounted(() => {
    // Silent, a failure only means "no active token".
    void store.fetchTokens()
    void readAccess()
  })
</script>

<style lang="scss" scoped src="./ConnectAiView.scss" />
