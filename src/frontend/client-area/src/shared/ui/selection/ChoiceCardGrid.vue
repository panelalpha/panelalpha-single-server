<template>
  <div
    class="selection-box"
    :class="{ 'selection-box--column': column }"
    role="radiogroup"
  >
    <slot />
  </div>
</template>

<script lang="ts" setup>
  // Option cards of an onboarding choice step: the legacy `.selection-box` around `CheckboxBig` cards:
  // two columns with a 20px gap (a parent sets `--choice-card-grid-gap` to change it), one column under 700px, 8px card radius.
  // `column`: a column of full-width, top-left aligned cards (the installation type step and the Choose Backup list). The cards keep
  // their height: a parent that limits the column's height makes it scroll instead of squeezing them.
  // The cards are radios of one group per step, so the box is their `radiogroup` (`aria-labelledby` names it).
  withDefaults(defineProps<{ column?: boolean }>(), { column: false })
</script>

<style lang="scss" scoped>
  .selection-box {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: var(--choice-card-grid-gap, 20px);

    @media (max-width: 700px) {
      grid-template-columns: 1fr;
    }

    :deep(.checkbox-big) {
      border-radius: 8px;
    }
  }

  .selection-box--column {
    display: flex;
    flex-direction: column;

    :deep(.checkbox-big) {
      width: 100%;
      min-width: unset;
      align-items: flex-start;
      justify-content: flex-start;
      // The cards have `overflow: hidden`, so their minimum height is 0: in the 360px Choose Backup list they were squeezed (note 614272).
      flex-shrink: 0;
    }

    :deep(.checkbox-big__title:empty) {
      display: none;
    }
  }
</style>
