<template>
  <WizardStepFrame
    :description="t('setup.wizard.connectAi.description', { defaultValue: 'Let your AI assistant manage this server.' })"
    :step="stepNumber('connect-ai')"
    :title="t('setup.wizard.connectAi.title', { defaultValue: 'Connect Your AI Assistant' })"
  >
    <FeatureCheckList
      class="ai-benefits"
      :items="checks"
    />

    <div
      class="ai-card ai-card--tiles"
      :class="{ 'ai-card--ok': wizard.aiConnected }"
      data-testid="wizard-ai-status"
    >
      <FeatureFlag>
        <template #icon>
          <FeatureCheckIcon
            v-if="wizard.aiConnected"
            class="ai-flag-icon"
          />

          <FeatureStarIcon v-else />
        </template>
        {{ wizard.aiConnected
          ? t('setup.wizard.connectAi.card.flagConnected', { defaultValue: 'Connected' })
          : t('setup.wizard.connectAi.card.flag', { defaultValue: 'Works with any MCP client' }) }}
      </FeatureFlag>

      <div class="ai-pick">
        <h3
          class="ai-card__title"
          data-testid="wizard-ai-title"
        >
          {{ t('heading.connectAi.pick.title', { defaultValue: 'Choose Your AI Tool' }) }}
        </h3>

        <AiToolTiles
          :label="t('heading.connectAi.pick.title', { defaultValue: 'Choose Your AI Tool' })"
          :model-value="selected"
          :one-click="oneClick"
          @update:model-value="selected = $event"
        />
      </div>

      <section
        class="ai-howto"
        data-testid="wizard-ai-howto"
      >
        <p
          v-if="wizard.aiConnected"
          class="ai-connected"
          data-testid="wizard-ai-connected"
          role="status"
        >
          {{ t('setup.wizard.connectAi.connected', { defaultValue: 'AI is connected to this panel.' }) }}
        </p>

        <h3 class="ai-howto__title">
          <AiToolIcon
            class="ai-howto__mark"
            :tool="selected"
          />
          {{ title }}
        </h3>

        <p class="ai-howto__lead">
          {{ tool.tag }}
        </p>

        <ToolVariantSwitch
          v-if="group.variants.length > 1"
          :label="t('heading.connectAi.pick.variant', { defaultValue: 'Select the one you use.' })"
          :model-value="selected"
          :variants="group.variants"
          @update:model-value="selected = $event"
        />

        <template v-if="oneClick">
          <template v-if="oauth.connect">
            <AppButton
              data-testid="wizard-ai-connect-link"
              :href="oauth.connect.href"
              kind="primary"
              rel="noopener"
              size="large"
              target="_blank"
            >
              {{ oauth.connect.label }}
              <WizardExternalLinkIcon class="ai-howto__icon" />
            </AppButton>

            <p
              class="ai-howto__hint"
              data-testid="wizard-ai-connect-hint"
            >
              {{ oauth.connect.hint }}
            </p>

            <button
              :aria-expanded="byHandOpen"
              class="ai-toggle"
              data-testid="wizard-ai-by-hand"
              type="button"
              @click="byHandOpen = !byHandOpen"
            >
              {{ oauth.stepsTitle }}
              <v-icon
                class="ai-toggle__chevron"
                :class="{ 'ai-toggle__chevron--open': byHandOpen }"
                icon="$chevronright"
                size="16"
              />
            </button>
          </template>

          <div
            v-if="!oauth.connect || byHandOpen"
            class="ai-howto__steps"
          >
            <McpToolSteps
              :mcp-url="serverUrl"
              prefix="wizard-ai"
              :steps="oauth.steps"
            />
          </div>

          <div
            v-if="tokenOpen"
            class="ai-howto__steps"
            data-testid="wizard-ai-token-block"
          >
            <h4 class="ai-howto__subtitle">
              {{ t('heading.connectAi.oauth.tokenTitle', { defaultValue: 'Set It Up with a Token' }) }}
            </h4>

            <McpToolSteps
              :mcp-url="serverUrl"
              prefix="wizard-ai-token"
              :steps="tokenSteps"
              @create-token="openTokenModal"
            />
          </div>

          <p class="ai-token">
            {{ t('heading.connectAi.oauth.tokenPrompt', { defaultValue: 'Your tool cannot sign in to PanelAlpha?' }) }}
            <button
              class="ai-link"
              data-testid="wizard-ai-create"
              :disabled="loadingTokens"
              type="button"
              @click="tokenOpen = !tokenOpen"
            >
              {{ tokenOpen
                ? t('heading.connectAi.oauth.hideToken', { defaultValue: 'Hide the Token Setup' })
                : t('heading.connectAi.oauth.tokenLink', { defaultValue: 'Create a token' }) }}
            </button>
          </p>
        </template>

        <template v-else>
          <div
            v-if="tool.special === 'claude'"
            class="ai-notice"
            data-testid="wizard-ai-claude-notice"
          >
            <p class="ai-notice__title">
              {{ t('heading.connectAi.instructions.claude.appTitle') }}
            </p>

            <p>{{ t('heading.connectAi.instructions.claude.appBody') }}</p>

            <p>{{ t('heading.connectAi.instructions.claude.appAlt') }}</p>

            <AppButton
              data-testid="wizard-ai-claude-code-instead"
              kind="primary"
              @click="selected = 'claudecode'"
            >
              {{ t('heading.connectAi.instructions.claude.setUpCodeInstead') }}
            </AppButton>
          </div>

          <div
            v-if="tool.steps.length > 0"
            class="ai-howto__steps"
          >
            <McpToolSteps
              :mcp-url="serverUrl"
              prefix="wizard-ai"
              :steps="tool.steps"
              @create-token="openTokenModal"
            />
          </div>
        </template>
      </section>
    </div>

    <!-- As the row under the facts on Summary: the guide on the left, "later" on the right. -->
    <div class="ai-links">
      <a
        class="ai-docs"
        data-testid="wizard-ai-link"
        :href="CONNECT_AI_DOCUMENTATION_URL"
        rel="noopener"
        target="_blank"
      >
        {{ t('setup.wizard.connectAi.documentation', { defaultValue: 'Documentation' }) }}
        <WizardExternalLinkIcon class="ai-docs__icon" />
      </a>

      <p
        v-if="!wizard.aiConnected"
        class="ai-note"
        data-testid="wizard-ai-later"
      >
        {{ t('setup.wizard.connectAi.later', { defaultValue: 'You can connect your AI assistant later in Connect AI.' }) }}
      </p>
    </div>

    <ApiTokenModal
      ref="tokenModal"
      :access="access"
      :access-loading="accessLoading"
      :api="CONNECT_AI_TOKEN_DIALOG"
      kind="mcp"
      @created="wizard.setAiConnected(true)"
    />

    <template #footer>
      <WizardFooter
        hide-previous
        @next="next"
      />
    </template>
  </WizardStepFrame>
</template>

<script lang="ts" setup>
  import type { Translate } from '@/shared/i18n/translate'
  import type { ApiAccess } from '@/entities/api-access/api-access.api'
  import { useTranslation } from 'i18next-vue'
  import { computed, onMounted, ref, watch } from 'vue'
  import { useRouter } from 'vue-router'
  import WizardExternalLinkIcon from '@/views/wizard/icons/WizardExternalLinkIcon.vue'
  import { CONNECT_AI_DOCUMENTATION_URL } from '@/views/wizard/summary-step'
  import { nextPath, stepNumber } from '@/views/wizard/wizard-steps'
  import { useWizardStore } from '@/views/wizard/wizard.store'
  import WizardFooter from '@/views/wizard/WizardFooter.vue'
  import WizardStepFrame from '@/views/wizard/WizardStepFrame.vue'
  import { emptyConnectAiAccess, loadConnectAiAccess } from '@/entities/api-access/connect-ai-access'
  import { CONNECT_AI_TOKEN_DIALOG } from '@/entities/api-access/token-api'
  import ApiTokenModal from '@/entities/api-access/ui/ApiTokenModal.vue'
  import { connectAiTools, groupOf, oauthConnect, startTool, tokenFallbackSteps, type ToolKey } from '@/entities/mcp/connect-ai-tools'
  import { hasActiveToken } from '@/entities/mcp/mcp-tokens'
  import { mcpServerUrl } from '@/entities/mcp/mcp-url'
  import { listTokens } from '@/entities/mcp/mcp.api'
  import AiToolIcon from '@/entities/mcp/ui/AiToolIcon.vue'
  import AiToolTiles from '@/entities/mcp/ui/AiToolTiles.vue'
  import McpToolSteps from '@/entities/mcp/ui/McpToolSteps.vue'
  import ToolVariantSwitch from '@/entities/mcp/ui/ToolVariantSwitch.vue'
  import { useCapabilities } from '@/shared/session/use-capabilities'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import FeatureCheckIcon from '@/shared/ui/feature-card/FeatureCheckIcon.vue'
  import FeatureCheckList from '@/shared/ui/feature-card/FeatureCheckList.vue'
  import FeatureFlag from '@/shared/ui/feature-card/FeatureFlag.vue'
  import FeatureStarIcon from '@/shared/ui/feature-card/FeatureStarIcon.vue'

  // Step 3 of the wizard: Connect AI. The benefits, then one card with the tool tiles (the picker of the Connect AI page) and the "how to"
  // of the selected tool, the guide under the card. Where the panel signs tools in with OAuth (`connect_ai.oauth`) Claude is first and
  // connects with one click; the token way stays under "Create a token". Without OAuth the token steps of the tool show. An active
  // token (read on entry, or created in the modal) marks AI as connected; Next always leads to Summary.
  const { t } = useTranslation()
  const router = useRouter()
  const tokenModal = ref<InstanceType<typeof ApiTokenModal> | null>(null)
  const serverUrl = mcpServerUrl()
  const wizard = useWizardStore()
  const loadingTokens = ref(true)

  const offered = useCapabilities()
  const oneClick = computed(() => offered.value.connect_ai !== false && offered.value.connect_ai.oauth)
  // The commands the token dialog offers; none when they cannot be read (a new token then gets every command).
  const access = ref<ApiAccess>(emptyConnectAiAccess())
  const accessLoading = ref(true)
  const selected = ref<ToolKey>(startTool(oneClick.value))
  // The "by hand" steps and the token setup are folded again when another tool is selected.
  const byHandOpen = ref(false)
  const tokenOpen = ref(false)
  watch(selected, () => {
    byHandOpen.value = false
    tokenOpen.value = false
  })

  const translate: Translate = (key, options) => t(key, options ?? {})
  const tool = computed(() => connectAiTools(translate, serverUrl)[selected.value])
  const oauth = computed(() => oauthConnect(translate, serverUrl)[selected.value])
  const tokenSteps = computed(() => tokenFallbackSteps(translate, serverUrl))
  const group = computed(() => groupOf(selected.value))
  const title = computed(() => t('heading.connectAi.connectTool', { name: tool.value.name, defaultValue: 'Connect {{name}}' }))

  const CHECKS = [
    { key: 'projects', text: 'Manage projects, domains and backups from your AI assistant' },
    { key: 'logs', text: 'Check logs, errors and server usage without opening the panel' },
    { key: 'revoke', text: 'Revoke access at any time in Connect AI' },
  ]

  // A computed, so the lines follow a change of language.
  const checks = computed(() => CHECKS.map(check => t(`setup.wizard.connectAi.card.checks.${check.key}`, { defaultValue: check.text })))

  // A failed GET quietly means "no token" (like `fetchTokens` without `alertOnError`) and keeps what the store knows. A successful GET
  // sets the flag both ways, so a token revoked on `/connect-ai` is not shown as connected. The token dialog waits for the GET; its
  // commands are read alongside.
  onMounted(async () => {
    void readAccess()
    try {
      wizard.setAiConnected(hasActiveToken(await listTokens()))
    } catch {
      // no token
    } finally {
      loadingTokens.value = false
    }
  })

  async function readAccess (): Promise<void> {
    try {
      access.value = await loadConnectAiAccess(offered.value.connect_ai !== false && offered.value.connect_ai.commands)
    } catch {
      // Nothing to pick: a new token gets every command.
    } finally {
      accessLoading.value = false
    }
  }

  function openTokenModal (): void {
    if (!loadingTokens.value) tokenModal.value?.openCreate()
  }

  async function next (): Promise<void> {
    await router.push(nextPath('connect-ai'))
    window.scrollTo(0, 0)
  }
</script>

<style lang="scss" scoped>
  @use 'sass:map';
  @use '@/app/styles/legacy/tokens/variables' as v;

  $below-sm: map.get(v.$grid-breakpoints, sm) - 0.02px;

  .ai-benefits.feature-checks {
    margin: 0 0 28px;
  }

  .ai-card {
    position: relative;
    display: grid;
    grid-template-columns: 1fr;
    gap: 32px;
    margin-top: 16px;
    padding: 32px 24px 24px;
    border: 1px solid var(--v-feature-card-border);
    border-radius: var(--v-feature-card-radius);
    background: var(--v-feature-card-bg);
    font-size: v.$font-size-sm;
    line-height: 1.5;

    @media (max-width: $below-sm) {
      padding: 28px 16px 16px;
    }
  }

  .ai-card--ok {
    border-color: var(--v-feature-card-ok-border);
  }

  .ai-card__title {
    margin: 0 0 12px;
    color: var(--v-feature-card-title);
    font-size: v.$font-size-lg;
    font-weight: v.$font-weight-bold;
    line-height: 28px;
  }

  .ai-flag-icon {
    width: 12px;
    height: 12px;
  }

  .ai-howto {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    min-width: 0;
    padding-top: 4px;
  }

  .ai-connected {
    margin: 0 0 12px;
    color: var(--v-feature-card-accent);
    font-weight: v.$font-weight-bold;
  }

  .ai-howto__title {
    display: flex;
    gap: 10px;
    align-items: center;
    margin: 0;
    color: var(--v-feature-card-title);
    font-size: v.$font-size-lg;
    font-weight: v.$font-weight-bold;
    line-height: 28px;
  }

  .ai-howto__mark {
    width: 22px;
    height: 22px;
    color: var(--v-feature-card-title);
  }

  .ai-howto__lead {
    margin: 2px 0 20px;
    color: var(--v-feature-card-lead);
  }

  .ai-howto__subtitle {
    margin: 0;
    color: var(--v-feature-card-title);
    font-size: v.$font-size-sm;
    font-weight: v.$font-weight-bold;
  }

  .ai-howto__icon {
    width: 14px;
    height: 14px;
    margin-left: 8px;
  }

  .ai-howto__hint {
    max-width: 60ch;
    margin: 12px 0 16px;
    color: var(--v-feature-card-lead);
  }

  .ai-howto__steps {
    display: grid;
    align-self: stretch;
    gap: 16px;
    max-width: 640px;
    margin-top: 16px;

    :deep(.v-divider) {
      display: none;
    }

    :deep(.step) {
      gap: 12px;
    }

    :deep(.step__num) {
      width: 24px;
      height: 24px;
      font-size: 12px;
    }

    :deep(.step__title) {
      color: var(--v-feature-card-title);
      font-size: v.$font-size-sm;
      line-height: 24px;
    }

    :deep(.step__body p) {
      color: var(--v-feature-card-lead);
      font-size: v.$font-size-sm;
      line-height: 1.5;
    }
  }

  .ai-notice {
    align-self: stretch;
    max-width: 640px;
    color: var(--v-feature-card-lead);

    p {
      margin: 0 0 12px;
    }
  }

  .ai-notice__title {
    color: var(--v-feature-card-title);
    font-weight: v.$font-weight-bold;
  }

  .ai-toggle {
    display: inline-flex;
    gap: 4px;
    align-items: center;
    padding: 0;
    border: 0;
    background: transparent;
    color: var(--v-feature-card-accent);
    font-size: inherit;
    font-weight: v.$font-weight-semibold;
    cursor: pointer;

    &:hover {
      text-decoration: underline;
    }

    &:focus-visible {
      outline: 2px solid var(--v-feature-card-accent);
      outline-offset: 2px;
    }
  }

  .ai-toggle__chevron {
    transition: transform 0.2s;

    &--open {
      transform: rotate(90deg);
    }

    @media (prefers-reduced-motion: reduce) {
      transition: none;
    }
  }

  .ai-token {
    margin: auto 0 0;
    padding-top: 28px;
    color: var(--v-feature-card-lead);
    font-size: v.$font-size-xs;
  }

  .ai-link {
    padding: 0;
    border: 0;
    background: transparent;
    color: var(--v-feature-card-accent);
    font-size: inherit;
    font-weight: v.$font-weight-semibold;
    cursor: pointer;

    &:hover {
      text-decoration: underline;
    }

    &:disabled {
      opacity: 0.6;
      cursor: default;
    }
  }

  // The row under the card, as on Summary (`SummaryStep.vue`, `.summary-links`): it wraps below `sm`, the note goes under the link.
  .ai-links {
    display: flex;
    flex-wrap: wrap;
    gap: 8px 24px;
    align-items: baseline;
    justify-content: space-between;
    margin-top: 16px;
  }

  .ai-docs {
    display: inline-flex;
    gap: 6px;
    align-items: center;
    color: var(--v-wizard-accent);
    font-size: v.$font-size-sm;
    font-weight: v.$font-weight-semibold;
    text-decoration: none;

    &:hover {
      text-decoration: underline;
    }
  }

  .ai-docs__icon {
    width: 14px;
    height: 14px;
  }

  .ai-note {
    margin: 0;
    color: var(--v-wizard-desc);
    font-size: v.$font-size-sm;
    line-height: 20px;
    text-align: right;

    @media (max-width: $below-sm) {
      text-align: left;
    }
  }
</style>
