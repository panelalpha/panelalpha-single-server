<template>
  <template
    v-for="(step, idx) in steps"
    :key="idx"
  >
    <v-divider
      v-if="idx > 0"
      class="my-4"
    />

    <mcp-step
      :num="idx + 1"
      :num-test-id="`${prefix}-step-num`"
      :title="step.title"
      :title-test-id="`${prefix}-step-title`"
    >
      <div
        v-if="step.kind === 'token'"
        class="mt-2 d-flex align-center flex-wrap"
      >
        <AppButton
          :data-testid="`${prefix}-create-token`"
          kind="primary"
          @click="emit('create-token')"
        >
          <v-icon
            class="mr-2"
            icon="$bolt"
            size="18"
          />
          {{ ' ' + t('heading.connectAi.createToken') }}
        </AppButton>

        <template v-if="settingsLink">
          <span class="mx-3">{{ t('heading.connectAi.or') }}</span>

          <router-link
            class="text-primary font-weight-600"
            :data-testid="`${prefix}-settings-tokens`"
            :to="ACCOUNT_MCP_TOKENS"
          >
            {{ t('heading.connectAi.oauth.options.manageTokens') }}
          </router-link>
        </template>

        <template v-else-if="hasActiveToken">
          <span class="mx-3">{{ t('heading.connectAi.or') }}</span>

          <a
            class="text-primary font-weight-600"
            :data-testid="`${prefix}-use-existing`"
            href="#"
            @click.prevent="emit('go-tokens')"
          >{{ t('heading.connectAi.tool.useExistingToken') }}</a>
        </template>
      </div>

      <mcp-code-well
        v-else-if="step.kind === 'url'"
        class="mt-2"
        :code="mcpUrl"
        :code-testid="`${prefix}-url`"
        :copy-label="t('button.copyUrl')"
      />

      <template v-else-if="step.kind === 'code'">
        <mcp-code-well
          class="mt-2"
          :code="step.code"
          :code-testid="`${prefix}-code`"
          :copy-testid="`${prefix}-copy`"
        />

        <template v-if="step.or">
          <p
            class="p-2 mb-0 mt-3"
            :data-testid="`${prefix}-or`"
          >
            {{ step.or.body }}
          </p>

          <mcp-code-well
            class="mt-2"
            :code="step.or.code"
            :code-testid="`${prefix}-code`"
            :copy-testid="`${prefix}-copy`"
          />
        </template>

        <p
          v-if="step.code.includes('YOUR_TOKEN')"
          class="p-2 text--gray-darken1 mb-0 mt-2"
          :data-testid="`${prefix}-replace-token`"
        >
          {{ t('heading.connectAi.instructions.replaceToken') }}
        </p>
      </template>

      <p
        v-else
        v-safe-html="step.body"
        class="p-2 mb-0 mt-1"
      />
    </mcp-step>
  </template>
</template>

<script lang="ts" setup>
  import type { ToolStep } from '@/entities/mcp/connect-ai-tools'
  // The numbered steps of one way to connect a tool. `prefix` names the test ids, so the OAuth and the token way of a tool stay apart.
  // `settingsLink` (Community): the tokens are managed in My Account, API; otherwise an existing token is picked in the tokens view.
  import { useTranslation } from 'i18next-vue'
  import { ACCOUNT_MCP_TOKENS } from '@/entities/mcp/connect-ai-tools'
  import { vSafeHtml } from '@/shared/html/v-safe-html'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import McpCodeWell from '@/shared/ui/mcp/McpCodeWell.vue'
  import McpStep from '@/shared/ui/mcp/McpStep.vue'

  withDefaults(defineProps<{
    steps: ToolStep[]
    mcpUrl: string
    prefix: string
    hasActiveToken?: boolean
    settingsLink?: boolean
  }>(), {
    hasActiveToken: false,
    settingsLink: false,
  })

  const emit = defineEmits<{
    'create-token': []
    'go-tokens': []
  }>()

  const { t } = useTranslation()
</script>

<style lang="scss" scoped>
// The icon inherits the button colour (the global V4 `.v-icon` colour wins over `inherit` without `!important`, as in McpToolPanel.vue).
.v-btn .v-icon {
  color: inherit !important;
}

.v-theme--dark .step :deep(.step__num) {
  background-color: var(--v-mcp-step-num-dark-bg);
  color: var(--v-primary-base);
}
</style>
