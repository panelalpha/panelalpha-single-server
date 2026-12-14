<template>
  <div :data-testid="testid">
    <v-text-field
      v-model="term"
      :aria-label="t(`apiAccess.picker.search.${kind}`)"
      class="v-input--md mb-3"
      :data-testid="`${testid}-search`"
      density="compact"
      hide-details
      :placeholder="t(`apiAccess.picker.search.${kind}`)"
      single-line
      variant="outlined"
      @keydown.enter.prevent
    >
      <template #prepend-inner>
        <v-icon
          icon="$search"
          size="20"
        />
      </template>
    </v-text-field>

    <p
      v-if="sections.length === 0"
      class="p-2 mb-0"
      :data-testid="`${testid}-empty`"
    >
      {{ items.length === 0 ? t('apiAccess.picker.nothingOffered') : t('apiAccess.picker.noMatches') }}
    </p>

    <ul
      v-else
      class="risk-checklist"
    >
      <li
        v-for="section in sections"
        :key="section.risk"
        class="risk-checklist__group"
        :data-testid="`${testid}-group-${section.risk}`"
      >
        <div class="d-flex align-center ga-2 risk-checklist__header">
          <checkbox
            :aria-label="t('apiAccess.picker.groupSwitch', { group: t(`apiAccess.risk.group.${section.risk}`) })"
            color="primary"
            :data-testid="`${testid}-group-${section.risk}-check`"
            :disabled="disabled"
            :indeterminate="stateOf(section.items) === 'some'"
            :model-value="stateOf(section.items) === 'all'"
            @update:model-value="toggleAll(section.items, $event)"
          />

          <span class="p-2">{{ t(`apiAccess.risk.group.${section.risk}`) }}</span>

          <StatusLabel
            :data-testid="`${testid}-group-${section.risk}-level`"
            :status="riskStatus(section.risk)"
            :value="t(`apiAccess.risk.level.${riskLevel(section.risk)}`)"
          />

          <span
            class="p-3 text--gray-darken1 ml-auto"
            :data-testid="`${testid}-group-${section.risk}-count`"
          >{{ t('apiAccess.picker.groupCount', { count: countIn(section.items), total: section.items.length }) }}</span>

          <AppButton
            :aria-expanded="isOpen(section.risk) ? 'true' : 'false'"
            :aria-label="t('apiAccess.picker.toggleGroup', { group: t(`apiAccess.risk.group.${section.risk}`) })"
            :data-testid="`${testid}-group-${section.risk}-toggle`"
            kind="row-action"
            @click="toggleOpen(section.risk)"
          >
            <v-icon
              :class="{ 'risk-checklist__chevron--open': isOpen(section.risk) }"
              icon="$chevrondown"
            />
          </AppButton>
        </div>

        <ul
          v-if="isOpen(section.risk)"
          class="risk-checklist__items"
        >
          <li
            v-for="row in section.items"
            :key="row.key"
            :data-testid="`${testid}-row-${row.key}`"
          >
            <checkbox
              color="primary"
              :data-testid="`${testid}-item-${row.key}`"
              :disabled="disabled"
              :label="row.label"
              :model-value="selected.has(row.key)"
              :tooltip="row.description ?? ''"
              @update:model-value="toggleAll([row], $event)"
            />
          </li>
        </ul>
      </li>
    </ul>
  </div>
</template>

<script lang="ts" setup>
  // A plain checklist of MCP commands or REST operations grouped by risk, for the token dialog: a search, then one row per risk group
  // with its checkbox (every item of the group the search leaves), its level, how many are picked, and the items when opened.
  // `v-model` is the list of picked keys. The OAuth consent screen keeps `RiskGroupedPicker`.
  import type { GroupState, PickerItem } from '@/entities/api-access/api-access'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref } from 'vue'
  import { groupState, itemLabel, matchesTerm, toggleKeys } from '@/entities/api-access/api-access'
  import { groupByRisk, type RiskGroup, riskLevel, riskStatus } from '@/entities/api-access/risk-groups'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import Checkbox from '@/shared/ui/form/Checkbox.vue'
  import StatusLabel from '@/shared/ui/status-label/StatusLabel.vue'

  interface Row extends PickerItem {
    label: string
    description: string | null
  }

  const props = withDefaults(defineProps<{
    items: PickerItem[]
    testid: string
    kind: 'mcp' | 'rest'
    disabled?: boolean
  }>(), {
    disabled: false,
  })

  const model = defineModel<string[]>({ required: true })

  const { t } = useTranslation()

  const term = ref('')
  const opened = ref<RiskGroup[]>([])

  const selected = computed(() => new Set(model.value))
  const rows = computed<Row[]>(() => props.items.map(item => {
    const label = itemLabel(item, t)
    return { ...item, label, description: item.summary && item.summary !== label ? item.summary : null }
  }))
  const sections = computed(() => groupByRisk(rows.value.filter(row => matchesTerm(row, row.label, term.value))))

  function countIn (list: readonly Row[]): number {
    return list.filter(row => selected.value.has(row.key)).length
  }

  function stateOf (list: readonly Row[]): GroupState {
    return groupState(list.map(row => row.key), selected.value)
  }

  function isOpen (risk: RiskGroup): boolean {
    return term.value.trim() !== '' || opened.value.includes(risk)
  }

  function toggleOpen (risk: RiskGroup): void {
    opened.value = opened.value.includes(risk) ? opened.value.filter(open => open !== risk) : [...opened.value, risk]
  }

  function toggleAll (list: readonly Row[], on: boolean): void {
    model.value = toggleKeys(model.value, list.map(row => row.key), on)
  }
</script>

<style lang="scss" scoped>
.risk-checklist,
.risk-checklist__items {
  list-style: none;
  margin: 0;
  padding: 0;
}

.risk-checklist {
  border: 1px solid var(--v-gray-lighten3);
  border-radius: 6px;
}

.risk-checklist__group + .risk-checklist__group {
  border-top: 1px solid var(--v-gray-lighten3);
}

.risk-checklist__header {
  min-height: 48px;
  padding: 0 8px 0 12px;
}

.risk-checklist__items {
  padding: 0 12px 8px 44px;
}

.risk-checklist__chevron--open {
  transform: rotate(180deg);
}
</style>
