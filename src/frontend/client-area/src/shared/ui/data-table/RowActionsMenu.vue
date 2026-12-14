<template>
  <v-menu
    content-class="row-actions-menu"
    :content-props="{ 'data-testid': menuTestid }"
    location="bottom end"
    :min-width="200"
    :offset="4"
    :transition="false"
  >
    <template #activator="{ props: activatorProps }">
      <AppButton
        v-bind="activatorProps"
        :aria-label="label"
        :data-testid="testid"
        kind="row-action"
      >
        <v-icon icon="$morevertical" />
      </AppButton>
    </template>

    <v-list class="v-list--small row-actions-menu__list">
      <v-list-item
        v-for="item in items"
        :key="item.id"
        :class="{ 'text-error row-actions-menu__item--destructive': item.destructive }"
        :data-testid="item.testid"
        @click="emit('select', item.id)"
      >
        <template #prepend>
          <v-icon
            class="row-actions-menu__icon"
            :icon="item.icon"
            size="20"
          />
        </template>

        <v-list-item-title class="row-actions-menu__label">
          {{ item.label }}
        </v-list-item-title>
      </v-list-item>
    </v-list>
  </v-menu>
</template>

<script lang="ts" setup>
  import type { RowAction } from './row-actions'
  // The ⋮ menu of a table row: one line per action, the icon left of its label, every label in the text colour and a destructive action
  // (delete) in the error colour. Texts come in translated; `select` names the chosen action.
  import AppButton from '@/shared/ui/buttons/AppButton.vue'

  withDefaults(defineProps<{
    items: RowAction[]
    /** Accessible name of the ⋮ button. */
    label: string
    testid?: string
    menuTestid?: string
  }>(), {
    testid: undefined,
    menuTestid: undefined,
  })

  const emit = defineEmits<{ select: [id: string] }>()
</script>

<style lang="scss">
// The menu is teleported out of the component, so its rules are scoped by the `row-actions-menu` content class.
.v-menu > .v-overlay__content.row-actions-menu {
  .v-list-item {
    min-height: 40px;
  }

  .v-list-item__prepend > .row-actions-menu__icon {
    color: inherit;
    opacity: 1;
  }

  .v-list-item__spacer {
    width: 12px;
  }

  .row-actions-menu__item--destructive .row-actions-menu__label {
    color: var(--v-error-base);
  }
}
</style>
