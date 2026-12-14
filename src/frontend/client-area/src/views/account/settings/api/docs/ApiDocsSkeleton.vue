<template>
  <div
    class="api-docs-skeleton"
    data-testid="api-docs-loading"
  >
    <api-docs-back class="mb-4" />

    <v-card
      class="pa-6"
      elevation="4"
    >
      <v-skeleton-loader
        v-for="n in 3"
        :key="n"
        class="api-docs-skeleton__block"
        type="article"
      />
    </v-card>
  </div>
</template>

<script lang="ts" setup>
  // The docs page while the document or Scalar's chunk loads: the way back, then a card of placeholder text.
  import ApiDocsBack from './ApiDocsBack.vue'
</script>

<style lang="scss" scoped>
.api-docs-skeleton {
  padding: 24px;
}

.api-docs-skeleton__block {
  background: transparent;
}
</style>
