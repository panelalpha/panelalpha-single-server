<template>
  <div
    class="hub-diagram"
    :class="{ 'hub-diagram--ok': ok }"
    :data-testid="testid ?? 'hub-diagram'"
  >
    <HubIllustration
      class="hub-diagram__image"
      :label="alt"
    />
  </div>
</template>

<script lang="ts" setup>
  import HubIllustration from './HubIllustration.vue'

  // The frame of the PanelAlpha Hub picture (`HubIllustration.vue`). The picture has no text, so it has one label (`alt`) for all of it.
  // The frame colour comes from `--v-feature-card-diagram-bg`, which has a light and a dark value.
  // `ok` (the connected card) uses the green frame `--v-feature-card-ok-diagram-bg`, so the picture does not sit in a gray box on the green card.
  defineProps<{
    alt: string
    testid?: string
    ok?: boolean
  }>()
</script>

<style lang="scss" scoped>
  // The frame keeps the radius and the colour around the picture.
  .hub-diagram {
    overflow: hidden;
    padding: 20px 16px;
    border-radius: var(--v-feature-card-diagram-radius);
    background: var(--v-feature-card-diagram-bg);
  }

  .hub-diagram--ok {
    background: var(--v-feature-card-ok-diagram-bg);
  }

  .hub-diagram__image {
    display: block;
    width: 100%;
    max-width: 440px;
    height: auto;
    margin: 0 auto;
  }
</style>
