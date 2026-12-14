<template>
  <div>
    <div class="ca-title">
      <AiToolIcon
        v-if="oauth"
        class="ca-title__icon"
        :tool="toolKey"
      />

      <PageTitle
        :title="t('heading.connectAi.connectTool', { name: tool.name })"
        title-testid="connect-ai-panel-title"
      />
    </div>

    <p class="p-3 text--gray-darken1 mt-0 mb-6">
      {{ tool.tag }}
    </p>

    <ToolVariantSwitch
      v-if="group.variants.length > 1"
      :label="t('heading.connectAi.pick.variant', { defaultValue: 'Select the one you use.' })"
      :model-value="toolKey"
      :variants="group.variants"
      @update:model-value="emit('select', $event)"
    />

    <v-card elevation="4">
      <v-card-text class="text--gray-darken2">
        <div
          v-if="!oauth"
          class="quick d-flex align-center justify-space-between mb-6"
          data-testid="connect-ai-quick"
        >
          <div class="quick__text d-flex align-center">
            <v-icon
              class="mr-3"
              color="gray"
              icon="$bolt"
              size="22"
            />

            <div>
              <div class="font-weight-bold">
                {{ t('heading.connectAi.oneClickConnect.title') }}
              </div>

              <div class="p-2 text--gray-darken1 mb-0">
                {{ t('heading.connectAi.oneClickConnect.subtitle') }}
              </div>
            </div>
          </div>

          <v-chip
            class="quick__badge ma-0"
            label
            size="small"
            variant="outlined"
          >
            {{ t('general.comingSoon') }}
          </v-chip>
        </div>

        <div
          v-if="oauth"
          class="ca-oauth mb-6"
          data-testid="connect-ai-oauth"
        >
          <template v-if="oauth.connect">
            <AppButton
              data-testid="connect-ai-connect-link"
              :href="oauth.connect.href"
              kind="primary"
              rel="noopener"
              size="large"
              target="_blank"
            >
              {{ oauth.connect.label }}
              <v-icon
                class="ca-oauth__icon"
                icon="$arrowRightUp"
                size="14"
              />
            </AppButton>

            <p
              class="ca-oauth__hint"
              data-testid="connect-ai-connect-hint"
            >
              {{ oauth.connect.hint }}
            </p>

            <button
              :aria-expanded="stepsOpen"
              class="ca-toggle"
              data-testid="connect-ai-steps-title"
              type="button"
              @click="stepsOpen = !stepsOpen"
            >
              {{ oauth.stepsTitle }}
              <v-icon
                class="ca-toggle__chevron"
                :class="{ 'ca-toggle__chevron--open': stepsOpen }"
                icon="$chevronright"
                size="16"
              />
            </button>
          </template>

          <div
            v-if="!oauth.connect || stepsOpen"
            class="ca-steps"
            :class="{ 'ca-steps--folded': oauth.connect }"
          >
            <mcp-tool-steps
              :mcp-url="mcpUrl"
              prefix="connect-ai-oauth"
              :steps="oauth.steps"
            />
          </div>

          <section
            v-if="tokenOpen"
            class="ca-steps ca-steps--folded"
            data-testid="connect-ai-option-token"
          >
            <div>
              <h6 class="mb-1">
                {{ t('heading.connectAi.oauth.tokenTitle', { defaultValue: 'Set It Up with a Token' }) }}
              </h6>

              <p class="p-2 text--gray-darken1 mb-0">
                {{ t('heading.connectAi.oauth.options.tokenBody') }}
              </p>
            </div>

            <mcp-tool-steps
              :mcp-url="mcpUrl"
              prefix="connect-ai-token"
              settings-link
              :steps="tokenSteps"
              @create-token="emit('create-token')"
            />
          </section>

          <p class="ca-token">
            {{ t('heading.connectAi.oauth.tokenPrompt', { defaultValue: 'Your tool cannot sign in to PanelAlpha?' }) }}
            <button
              class="ca-link"
              data-testid="connect-ai-use-token"
              type="button"
              @click="tokenOpen = !tokenOpen"
            >
              {{ tokenOpen
                ? t('heading.connectAi.oauth.hideToken', { defaultValue: 'Hide the Token Setup' })
                : t('heading.connectAi.oauth.tokenLink', { defaultValue: 'Create a token' }) }}
            </button>
          </p>
        </div>

        <div
          v-if="tool.special === 'claude' && !oauth"
          class="connect-ai-claude-notice"
          data-testid="connect-ai-claude-notice"
        >
          <div class="d-flex align-start">
            <v-icon
              class="mr-3"
              color="gray"
              icon="$lock"
              size="19"
            />

            <div class="flex-grow-1">
              <div class="font-weight-600 mb-2">
                {{ t('heading.connectAi.instructions.claude.appTitle') }}
              </div>

              <p class="text--gray-darken2 mb-3">
                {{ t('heading.connectAi.instructions.claude.appBody') }}
              </p>

              <p class="text--gray-darken2 mb-0">
                {{ t('heading.connectAi.instructions.claude.appAlt') }}
              </p>

              <AppButton
                class="mt-4"
                data-testid="connect-ai-claude-code-instead"
                kind="primary"
                @click="emit('go-claude-code')"
              >
                <v-icon
                  class="mr-2"
                  icon="$terminal"
                  size="18"
                />
                {{ ' ' + t('heading.connectAi.instructions.claude.setUpCodeInstead') }}
              </AppButton>
            </div>
          </div>
        </div>

        <mcp-tool-steps
          :has-active-token="hasActiveToken"
          :mcp-url="mcpUrl"
          prefix="connect-ai"
          :steps="manualSteps"
          @create-token="emit('create-token')"
          @go-tokens="emit('go-tokens')"
        />

        <div
          v-if="tool.docs"
          class="mt-6"
        >
          <AppButton
            class="pl-0"
            data-testid="connect-ai-docs"
            :href="tool.docs"
            kind="link"
            rel="noopener"
            target="_blank"
          >
            <v-icon
              class="mr-2"
              icon="$filetext"
              size="18"
            />
            {{ t('heading.connectAi.tool.readDocs') }}
            <v-icon
              class="ml-1"
              icon="$arrowRightUp"
              size="16"
            />
          </AppButton>
        </div>
      </v-card-text>
    </v-card>
  </div>
</template>

<script lang="ts" setup>
  import type { OAuthConnect, ToolConfig, ToolKey } from '@/entities/mcp/connect-ai-tools'
  // One tool's header, its variant tabs, the "One-click connect" block and its numbered steps, and the token fallback.
  import { useTranslation } from 'i18next-vue'
  import { computed, ref, watch } from 'vue'
  import { groupOf, tokenFallbackSteps } from '@/entities/mcp/connect-ai-tools'
  import AiToolIcon from '@/entities/mcp/ui/AiToolIcon.vue'
  import McpToolSteps from '@/entities/mcp/ui/McpToolSteps.vue'
  import ToolVariantSwitch from '@/entities/mcp/ui/ToolVariantSwitch.vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import PageTitle from '@/shared/ui/title-row/PageTitle.vue'

  const props = defineProps<{
    tool: ToolConfig
    toolKey: ToolKey
    mcpUrl: string
    hasActiveToken?: boolean
    // Community: the panel signs the tool in with OAuth; every OAuth tool also has the "Create a token" link for the token way.
    oauth?: OAuthConnect
  }>()
  const emit = defineEmits<{
    'create-token': []
    'go-tokens': []
    'go-claude-code': []
    'select': [key: ToolKey]
  }>()

  const { t } = useTranslation()

  const manualSteps = computed(() => props.oauth ? [] : props.tool.steps)
  const group = computed(() => groupOf(props.toolKey))
  const tokenSteps = computed(() => tokenFallbackSteps(t, props.mcpUrl))

  // The "by hand" steps and the token setup are folded again when another tool is selected.
  const stepsOpen = ref(false)
  const tokenOpen = ref(false)
  watch(() => props.toolKey, () => {
    stepsOpen.value = false
    tokenOpen.value = false
  })
</script>

<style lang="scss" scoped>
// The icon inherits the button colour. V2 also kept the space between the icon and the label (`.v-btn__content` is
// `white-space: break-spaces`), which V3 compiles away: it is written out in the template.
.v-btn .v-icon {
  color: inherit !important;
}

// V2 `.v-card__text:last-child` kept its 24px bottom padding; V4 ends the card with `.v-card__overlay`, so the text is no longer the last child.
.v-card-text {
  padding-bottom: 24px;
}

// V2 `outlined small label` chip: 24px high, 12px side padding, 20px line and the V2 theme text and border colours
// (V4 outlines with `currentColor` and pads 10px).
.v-chip {
  height: 24px;
  padding: 0 12px;
  line-height: 20px;
  color: var(--v-text-default);
  border-color: var(--v-chip-outlined-border);
}

// V4 text variant paints the border colour black.
.v-btn.pl-0 {
  border-color: currentColor;
}

// The V4 chip is `overflow: hidden` + `nowrap`, so in a narrow row it shrank and cut the label ("Coming Soan").
// The badge keeps its width and the text column shrinks (and wraps) instead.
.quick__badge {
  flex-shrink: 0;
}

.quick__text {
  min-width: 0;
}

.quick {
  gap: 14px;
  padding: 16px 18px;
  border: 1px solid var(--v-gray-lighten3);
  border-radius: 4px;
  background: var(--v-gray-lighten6);
}

.connect-ai-claude-notice {
  background-color: var(--v-gray-lighten6);
  border: 1px solid var(--v-gray-lighten3);
  border-radius: 4px;
  padding: 16px 18px;

  p {
    line-height: 1.6;
  }
}

.ca-title {
  display: flex;
  align-items: center;
  gap: 12px;
}

.ca-title__icon {
  width: 26px;
  height: 26px;
  margin-bottom: 4px;
  color: var(--v-text-default);
}

.ca-oauth {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
}

.ca-oauth__icon {
  width: 14px;
  height: 14px;
  margin-left: 8px;
}

.ca-oauth__hint {
  max-width: 64ch;
  margin: 12px 0 16px;
  color: var(--v-gray-darken1);
  font-size: 14px;
  line-height: 1.5;
}

.ca-toggle,
.ca-link {
  padding: 0;
  border: 0;
  background: transparent;
  color: rgb(var(--v-theme-primary));
  cursor: pointer;
  font-size: 14px;
  font-weight: 600;

  &:hover {
    text-decoration: underline;
  }

  &:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 2px;
  }
}

.ca-toggle {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}

.ca-toggle__chevron {
  transition: transform 0.2s;

  &--open {
    transform: rotate(90deg);
  }

  @media (prefers-reduced-motion: reduce) {
    transition: none;
  }
}

.ca-steps {
  display: grid;
  align-self: stretch;
  max-width: 720px;
  gap: 20px;

  :deep(.v-divider) {
    display: none;
  }

  &--folded {
    margin-top: 16px;
  }
}

.ca-token {
  margin: 28px 0 0;
  color: var(--v-gray-darken1);
  font-size: 13px;
}

@media (max-width: 767px) {
  // Legacy also set `align-items: flex-start`, but the template's `align-center` (`!important`) won in V2 and wins now, so it is omitted.
  .quick {
    flex-direction: column;
  }
}
</style>
