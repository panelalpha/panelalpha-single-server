<template>
  <ChoiceCardGrid
    :aria-label="label"
    class="ai-tiles"
  >
    <CheckboxBig
      v-for="group in TOOL_GROUPS"
      :key="group.key"
      :checked="isChecked(group)"
      class="ai-tiles__card"
      :data-testid="`ai-tile-${group.key}`"
      name="ai-tool"
      :value="group.key"
      @check="pick(group)"
    >
      <template #custom>
        <div class="ai-tiles__body">
          <div class="ai-tiles__head">
            <AiToolIcon
              class="ai-tiles__icon"
              :tool="group.key"
            />

            <span class="ai-tiles__name">
              {{ t(`heading.connectAi.toolNames.${group.key}`, { defaultValue: NAME_DEFAULTS[group.key] }) }}
            </span>

            <span
              v-if="group.key === 'claude' && oneClick"
              class="ai-tiles__tag"
            >
              {{ t('heading.connectAi.pick.oneClick', { defaultValue: 'One Click' }) }}
            </span>
          </div>

          <p class="ai-tiles__text">
            {{ tileText(t, group.key) }}
          </p>
        </div>
      </template>
    </CheckboxBig>
  </ChoiceCardGrid>
</template>

<script lang="ts" setup>
  import type { ToolGroup, ToolGroupKey, ToolKey } from '@/entities/mcp/connect-ai-tools'
  // The six tiles of the tool picker, shared by the wizard step and the Connect AI page.
  // A tile holds one or two tools: it is checked while `modelValue` is one of them, and a click on another tile picks its first tool (`pickTool`).
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import { groupOf, pickTool, tileText, TOOL_GROUPS } from '@/entities/mcp/connect-ai-tools'
  import AiToolIcon from '@/entities/mcp/ui/AiToolIcon.vue'
  import CheckboxBig from '@/shared/ui/buttons/CheckboxBig.vue'
  import ChoiceCardGrid from '@/shared/ui/selection/ChoiceCardGrid.vue'

  const props = defineProps<{
    modelValue: ToolKey
    label: string
    /** OAuth is on: the Claude tile shows the "One click" tag and the Claude app is a valid pick. */
    oneClick: boolean
  }>()

  const emit = defineEmits<{ 'update:model-value': [key: ToolKey] }>()

  const { t } = useTranslation()

  const NAME_DEFAULTS: Record<ToolGroupKey, string> = {
    claude: 'Claude',
    chatgpt: 'ChatGPT',
    cursor: 'Cursor',
    vscode: 'VS Code',
    windsurf: 'Windsurf',
    other: 'Other Tool',
  }

  const current = computed(() => groupOf(props.modelValue))

  function isChecked (group: ToolGroup): boolean {
    return current.value.key === group.key
  }

  function pick (group: ToolGroup): void {
    const next = pickTool(group, props.modelValue, props.oneClick)
    if (next) emit('update:model-value', next)
  }
</script>

<style lang="scss" scoped>
  // Two classes (`.ai-tiles.selection-box`) beat the single-class rules of `ChoiceCardGrid` (2 columns, 1 under 700px).
  .ai-tiles.selection-box {
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 12px;

    @media (max-width: 900px) {
      grid-template-columns: repeat(2, minmax(0, 1fr));
    }

    @media (max-width: 480px) {
      grid-template-columns: 1fr;
    }
  }

  .ai-tiles__card.checkbox-big {
    --checkbox-big-padding-y: 16px;
    --checkbox-big-padding-x: 18px;
    align-items: stretch;
    justify-content: flex-start;
  }

  .ai-tiles__body {
    text-align: left;
  }

  .ai-tiles__head {
    display: flex;
    margin-bottom: 6px;
    gap: 10px;
    align-items: center;
  }

  .ai-tiles__icon {
    width: 22px;
    height: 22px;
    color: rgb(var(--v-theme-primary));
  }

  .ai-tiles__name {
    color: var(--v-text-darken2);
    font-size: 15px;
    font-weight: 700;
  }

  .ai-tiles__tag {
    margin-right: 18px;
    margin-left: auto;
    color: var(--v-primary-darken1);
    font-size: 11px;
    font-weight: 700;
    white-space: nowrap;
  }

  .ai-tiles__text {
    margin: 0;
    color: var(--v-gray-darken1);
    font-size: 13px;
    line-height: 1.45;
  }
</style>
