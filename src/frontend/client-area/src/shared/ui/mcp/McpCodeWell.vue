<template>
  <div
    class="mcp-code-well well well--gray d-flex py-2 px-4"
    :class="multiline ? 'mcp-code-well--block align-start' : 'align-center'"
    :data-testid="wellTestid"
  >
    <mcp-code
      :block="multiline"
      :data-testid="codeTestid"
      :html="html ?? renderMcpCode(code)"
    />

    <copy-text-button
      :aria-label="copyLabel"
      class="flex-shrink-0"
      color="gray"
      :data-testid="copyTestid"
      size="16"
      :text="code"
    />
  </div>
</template>

<script lang="ts" setup>
  // The grey well of one copyable value of the MCP screens: a one-line value (an address, a command) is centred with its copy icon, as the
  // server URL well; a value of several lines (a configuration) is a block with the icon on its first line. `html` replaces the escaped code.
  import { computed } from 'vue'
  import CopyTextButton from '@/shared/ui/buttons/CopyTextButton.vue'
  import { renderMcpCode } from './mcp-code'
  import McpCode from './McpCode.vue'

  const props = withDefaults(defineProps<{
    code: string
    html?: string
    codeTestid?: string
    copyTestid?: string
    wellTestid?: string
    copyLabel?: string
  }>(), {
    html: undefined,
    codeTestid: undefined,
    copyTestid: undefined,
    wellTestid: undefined,
    copyLabel: undefined,
  })

  const multiline = computed(() => props.code.includes('\n'))
</script>

<style lang="scss" scoped>
@use '@/app/styles/legacy/tokens/variables' as v;
@use 'sass:map';

// The `YOUR_TOKEN` placeholder of `renderMcpCode`.
.mcp-code-well :deep(.tok-ph) {
  color: map.get(v.$primary, darken1);
  border-radius: 4px;
  padding: 0 4px;
  font-weight: 700;
}

// The copy icon is 28px high and a code line 20px: the block's first line sits 4px lower, centred on the icon as the one-line well is.
.mcp-code-well--block :deep(.mcp-code) {
  margin: 0;
  padding: 4px 0;
}
</style>
