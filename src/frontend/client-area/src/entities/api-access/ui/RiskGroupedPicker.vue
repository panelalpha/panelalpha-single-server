<template>
  <div
    class="risk-picker"
    :data-testid="testid"
  >
    <div class="risk-picker__header d-flex align-center flex-wrap">
      <div class="d-flex align-center ga-2">
        <span class="risk-picker__title font-weight-600">{{ heading }}</span>

        <StatusLabel
          :data-testid="`${testid}-total`"
          status="primary"
          :value="items.length"
        />
      </div>

      <div
        :aria-label="t('apiAccess.picker.mode.label')"
        class="risk-picker__modes d-flex ml-auto"
        role="group"
      >
        <AppButton
          v-for="option in MODES"
          :key="option"
          :aria-pressed="mode === option ? 'true' : 'false'"
          :class="{ 'risk-picker__mode--active': mode === option }"
          :color="mode === option ? 'primary' : undefined"
          :data-testid="`${testid}-mode-${option}`"
          kind="text"
          size="small"
          @click="mode = option"
        >
          {{ t(`apiAccess.picker.mode.${option}`) }}
        </AppButton>
      </div>
    </div>

    <p class="p-3 mb-2 text--gray-darken1">
      {{ info ?? t(`apiAccess.picker.info.${kind}`) }}
    </p>

    <p
      class="p-2 mb-3 font-weight-600"
      :data-testid="`${testid}-count`"
    >
      {{ t(`apiAccess.picker.enabled.${kind}`, { count: selectedCount, total: items.length }) }}
    </p>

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
      v-if="visible.length === 0"
      class="p-2 mb-0"
      :data-testid="`${testid}-empty`"
    >
      {{ items.length === 0 ? t('apiAccess.picker.nothingOffered') : t('apiAccess.picker.noMatches') }}
    </p>

    <template v-else-if="mode === 'groups'">
      <div
        v-for="section in sections"
        :key="section.risk"
        class="risk-group"
        :class="`risk-group--${section.risk}`"
        :data-testid="`${testid}-group-${section.risk}`"
      >
        <div class="risk-group__header d-flex align-center flex-wrap">
          <AppButton
            :aria-expanded="isOpen(section.risk) ? 'true' : 'false'"
            :aria-label="t('apiAccess.picker.toggleGroup', { group: t(`apiAccess.risk.group.${section.risk}`) })"
            :data-testid="`${testid}-group-${section.risk}-toggle`"
            kind="row-action"
            @click="toggleOpen(section.risk)"
          >
            <v-icon
              :class="{ 'risk-group__chevron--open': isOpen(section.risk) }"
              icon="$chevrondown"
            />
          </AppButton>

          <span class="risk-group__name font-weight-600">{{ t(`apiAccess.risk.group.${section.risk}`) }}</span>

          <StatusLabel
            :data-testid="`${testid}-group-${section.risk}-level`"
            :status="riskStatus(section.risk)"
            :value="t(`apiAccess.risk.level.${riskLevel(section.risk)}`)"
          />

          <span
            class="p-3 text--gray-darken1"
            :data-testid="`${testid}-group-${section.risk}-count`"
          >{{ t('apiAccess.picker.groupCount', { count: countIn(section.items), total: section.items.length }) }}</span>

          <div class="risk-group__switch d-flex align-center ml-auto">
            <span
              class="p-3 mr-3"
              :data-testid="`${testid}-group-${section.risk}-state`"
            >{{ t(`apiAccess.picker.state.${stateOf(section.items)}`) }}</span>

            <AppSwitch
              :aria-label="t('apiAccess.picker.groupSwitch', { group: t(`apiAccess.risk.group.${section.risk}`) })"
              class="my-0 py-0"
              :data-testid="`${testid}-group-${section.risk}-switch`"
              :disabled="disabled"
              :indeterminate="stateOf(section.items) === 'some'"
              kind="toggle"
              :model-value="stateOf(section.items) === 'all'"
              @update:model-value="toggleAll(section.items, Boolean($event))"
            />
          </div>
        </div>

        <ul
          v-if="isOpen(section.risk)"
          class="risk-picker__items"
        >
          <li
            v-for="row in section.items"
            :key="row.key"
            class="risk-picker__row d-flex align-start"
            :data-testid="`${testid}-row-${row.key}`"
          >
            <checkbox
              :aria-label="row.label"
              color="primary"
              :data-testid="`${testid}-item-${row.key}`"
              :disabled="disabled"
              :model-value="selected.has(row.key)"
              @update:model-value="toggleAll([row], $event)"
            />

            <div class="risk-picker__text">
              <div class="d-flex align-center flex-wrap ga-2">
                <span
                  class="risk-picker__label"
                  data-testid="picker-label"
                >{{ row.label }}</span>

                <code
                  class="risk-picker__key"
                  data-testid="picker-key"
                >{{ row.key }}</code>
              </div>

              <p
                v-if="row.description"
                class="p-3 mb-0 text--gray-darken1"
                data-testid="picker-summary"
              >
                {{ row.description }}
              </p>
            </div>
          </li>
        </ul>
      </div>
    </template>

    <ul
      v-else
      class="risk-picker__items risk-picker__items--flat"
      :data-testid="`${testid}-flat`"
    >
      <li
        v-for="row in flat"
        :key="row.key"
        class="risk-picker__row d-flex align-start"
        :data-testid="`${testid}-row-${row.key}`"
      >
        <checkbox
          :aria-label="row.label"
          color="primary"
          :data-testid="`${testid}-item-${row.key}`"
          :disabled="disabled"
          :model-value="selected.has(row.key)"
          @update:model-value="toggleAll([row], $event)"
        />

        <div class="risk-picker__text">
          <div class="d-flex align-center flex-wrap ga-2">
            <span
              class="risk-picker__label"
              data-testid="picker-label"
            >{{ row.label }}</span>

            <code
              class="risk-picker__key"
              data-testid="picker-key"
            >{{ row.key }}</code>

            <StatusLabel
              data-testid="picker-risk"
              :status="riskStatus(row.risk)"
              :value="t(`apiAccess.risk.group.${row.risk}`)"
            />
          </div>

          <p
            v-if="row.description"
            class="p-3 mb-0 text--gray-darken1"
            data-testid="picker-summary"
          >
            {{ row.description }}
          </p>
        </div>
      </li>
    </ul>
  </div>
</template>

<script lang="ts" setup>
  // The one choice of MCP commands or REST operations, grouped by the damage they can do (risk groups) or as one alphabetical list.
  // The caller passes what may be picked (the Engine's catalogue); `v-model` is the list of picked keys. A group switch and a search act on
  // the rows the search leaves.
  import type { GroupState, PickerItem } from '@/entities/api-access/api-access'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref } from 'vue'
  import { alphabetical, groupState, itemLabel, matchesTerm, toggleKeys } from '@/entities/api-access/api-access'
  import { groupByRisk, type RiskGroup, riskLevel, riskStatus } from '@/entities/api-access/risk-groups'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import AppSwitch from '@/shared/ui/buttons/AppSwitch.vue'
  import Checkbox from '@/shared/ui/form/Checkbox.vue'
  import StatusLabel from '@/shared/ui/status-label/StatusLabel.vue'

  interface Row extends PickerItem {
    label: string
    description: string | null
  }

  const MODES = ['groups', 'flat'] as const

  const props = withDefaults(defineProps<{
    items: PickerItem[]
    testid: string
    kind: 'mcp' | 'rest'
    title?: string
    info?: string
    disabled?: boolean
  }>(), {
    title: undefined,
    info: undefined,
    disabled: false,
  })

  const model = defineModel<string[]>({ required: true })

  const { t } = useTranslation()

  const mode = ref<typeof MODES[number]>('groups')
  const term = ref('')
  const opened = ref<RiskGroup[]>([])

  const heading = computed(() => props.title ?? t(`apiAccess.picker.title.${props.kind}`))
  const selected = computed(() => new Set(model.value))
  const selectedCount = computed(() => props.items.filter(item => selected.value.has(item.key)).length)
  const rows = computed<Row[]>(() => props.items.map(item => {
    const label = itemLabel(item, t)
    return { ...item, label, description: item.summary && item.summary !== label ? item.summary : null }
  }))
  const visible = computed(() => rows.value.filter(row => matchesTerm(row, row.label, term.value)))
  const sections = computed(() => groupByRisk(visible.value))
  const flat = computed(() => alphabetical(visible.value))

  function keysOf (list: readonly Row[]): string[] {
    return list.map(row => row.key)
  }

  function countIn (list: readonly Row[]): number {
    return list.filter(row => selected.value.has(row.key)).length
  }

  function stateOf (list: readonly Row[]): GroupState {
    return groupState(keysOf(list), selected.value)
  }

  function isOpen (risk: RiskGroup): boolean {
    return term.value.trim() !== '' || opened.value.includes(risk)
  }

  function toggleOpen (risk: RiskGroup): void {
    opened.value = opened.value.includes(risk) ? opened.value.filter(open => open !== risk) : [...opened.value, risk]
  }

  function toggleAll (list: readonly Row[], on: boolean): void {
    model.value = toggleKeys(model.value, keysOf(list), on)
  }
</script>

<style lang="scss" scoped>
.risk-picker {
  border: 1px solid var(--v-gray-lighten3);
  border-radius: 8px;
  padding: 16px;
}

.risk-picker__header {
  gap: 12px;
  margin-bottom: 8px;
}

.risk-picker__title {
  font-size: 16px;
}

.risk-picker__modes {
  border: 1px solid var(--v-gray-lighten3);
  border-radius: 6px;
  padding: 2px;
  gap: 2px;
}

.risk-picker__mode--active {
  background-color: var(--v-primary-lighten4);
}

.risk-group {
  border: 1px solid var(--v-gray-lighten3);
  border-left-width: 4px;
  border-radius: 6px;
  margin-bottom: 8px;
  overflow: hidden;
}

.risk-group__header {
  column-gap: 8px;
  min-height: 48px;
  padding: 4px 12px 4px 4px;
}

.risk-group--read {
  border-left-color: var(--v-success-base);

  .risk-group__header {
    background-color: var(--v-success-lighten5);
  }
}

.risk-group--create {
  border-left-color: var(--v-info-base);

  .risk-group__header {
    background-color: var(--v-info-lighten5);
  }
}

.risk-group--update {
  border-left-color: var(--v-warning-base);

  .risk-group__header {
    background-color: var(--v-warning-lighten5);
  }
}

.risk-group--delete,
.risk-group--secret {
  border-left-color: var(--v-error-base);

  .risk-group__header {
    background-color: var(--v-error-lighten5);
  }
}

.risk-group--other {
  border-left-color: var(--v-gray-darken1);

  .risk-group__header {
    background-color: var(--v-gray-lighten5);
  }
}

.risk-group__chevron--open {
  transform: rotate(180deg);
}

.risk-picker__items {
  list-style: none;
  margin: 0;
  padding: 4px 12px 8px 16px;
}

.risk-picker__items--flat {
  padding: 0;
}

.risk-picker__row {
  column-gap: 8px;
  padding: 6px 0;
  border-top: 1px solid var(--v-gray-lighten5);

  &:first-child {
    border-top: none;
  }
}

.risk-picker__text {
  min-width: 0;
  padding-top: 2px;
}

.risk-picker__label {
  font-weight: 600;
}

.risk-picker__key {
  font-family: ui-monospace, Menlo, monospace;
  font-size: 12px;
  color: var(--v-gray-darken1);
  word-break: break-all;
}
</style>
