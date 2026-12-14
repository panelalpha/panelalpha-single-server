<template>
  <div class="address-list__heading">
    <h6
      v-bind="$attrs"
      class="address-list__title"
    >
      <slot />
    </h6>

    <slot name="actions" />
  </div>
</template>

<script lang="ts" setup>
  // The bold section heading under an address list, with a top border. Attrs (data-testid) go to the `h6`, so a test that reads the title
  // does not read the buttons of the `actions` slot.
  defineOptions({ inheritAttrs: false })
</script>

<style lang="scss" scoped>
.address-list__heading {
  margin: 8px 0 16px;
  padding-top: 24px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  border-top: 1px solid var(--v-gray-lighten2);
  text-align: start;
}

.address-list__title {
  margin: 0;
}
</style>
