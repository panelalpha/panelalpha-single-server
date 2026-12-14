<template>
  <div class="table-preview">
    <!-- The real headers with grey rows. Out of the tab order and the reading order, as it only hints at the page. -->
    <div
      aria-hidden="true"
      class="table-preview__table"
      data-testid="table-preview-table"
      inert
    >
      <DataTable
        :headers="headers"
        hide-footer
        :item-slots="cellValues"
        :items="rows"
        :items-per-page="rows.length"
        :items-total="rows.length"
        :page="1"
        :possible-items-per-page="[[rows.length]]"
        search-term=""
      >
        <template
          v-for="value in cellValues"
          :key="value"
          #[`item.${value}`]
        >
          <span
            :class="boneClass(value)"
          />
        </template>

        <template #actions>
          <span class="table-preview__bone table-preview__bone--action" />
        </template>

        <template #mobile>
          <div
            v-for="value in cellValues"
            :key="value"
            class="table-preview__mobile-row"
          >
            <span
              :class="boneClass(value)"
            />
          </div>
        </template>
      </DataTable>
    </div>

    <div class="table-preview__overlay">
      <v-card
        class="table-preview__card"
        elevation="8"
      >
        <slot />
      </v-card>
    </div>
  </div>
</template>

<script lang="ts" setup>
  // A grey table with a card on top: the headers of a real table, eight rows of grey bars and the overlay content in a card. For a page that
  // shows what it would list but cannot (locked DNS and Email in Community, an app without user management). It makes no API call and knows
  // no feature: the headers and the card content come from the page.
  import type { LegacySortHeader } from '@/shared/ui/data-iterator/sort-model'
  import { computed } from 'vue'
  import DataTable from '@/shared/ui/data-table/DataTable.vue'

  const props = defineProps<{
    headers: LegacySortHeader[]
    /** Extra class per column value, for the page to set that bar's width (the shell draws every bar 100px wide). */
    boneClasses?: Record<string, string>
  }>()

  // Every column but the actions gets a grey bar; the actions have their own slot.
  const cellValues = computed(() => props.headers.map(header => String(header.value)).filter(value => value !== 'actions'))
  // Eight rows: the table draws its header row only when it has rows.
  const rows = Array.from({ length: 8 }, (_, index) => ({ id: index }))

  function boneClass (value: string): string[] {
    const extra = props.boneClasses?.[value]
    return extra ? ['table-preview__bone', extra] : ['table-preview__bone']
  }
</script>

<style lang="scss" scoped>
.table-preview {
  position: relative;
  min-height: 560px;
}

.table-preview__table {
  pointer-events: none;
  user-select: none;
}

.table-preview__overlay {
  position: absolute;
  inset: 0;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 24px;
}

.table-preview__card {
  width: 100%;
  max-width: 520px;
  padding: 8px 24px;
}

.table-preview__bone {
  display: inline-block;
  max-width: 100%;
  height: 12px;
  border-radius: 6px;
  background: rgba(var(--v-theme-on-surface), 0.08);
  vertical-align: middle;
  width: 100px;
}

.table-preview__bone--action {
  width: 64px;
}

.table-preview__mobile-row {
  padding: 6px 0;
}

// Below the mobile card width (976px, `display-options.ts`) the grey table is one tall stack of cards, and a centred card would sit far below
// the first screen. So the card goes to the top and the grey table is cut short.
@media (max-width: 975.98px) {
  .table-preview {
    min-height: 0;
  }

  .table-preview__table {
    max-height: 560px;
    overflow: hidden;
  }

  .table-preview__overlay {
    align-items: flex-start;
    padding: 16px;
  }
}
</style>
