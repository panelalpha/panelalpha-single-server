<template>
  <router-link
    class="api-docs-back"
    data-testid="api-docs-back"
    :to="backend.docs.back"
  >
    <v-icon
      class="api-docs-back__icon"
      icon="$arrowleft"
      size="16"
    />

    <span>{{ t(backend.text('settings.api.docs.back')) }}</span>
  </router-link>
</template>

<script lang="ts" setup>
  // The way back from the REST API reference to the REST tokens of My Account's API tab: one line (arrow and label) at every width,
  // drawn by the panel inside Scalar's sidebar or above a state card.
  import { useTranslation } from 'i18next-vue'
  import { useApiBackend } from '@/views/account/settings/api/api-backend'

  const backend = useApiBackend()
  const { t } = useTranslation()
</script>

<style lang="scss" scoped>
@use '@/app/styles/legacy/tokens/variables' as v;

.api-docs-back {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  max-width: 100%;
  white-space: nowrap;
  font-size: 14px;
  line-height: 20px;
  font-weight: v.$font-weight-semibold;
  color: rgb(var(--v-theme-primary));
  text-decoration: none;

  &:hover {
    text-decoration: underline;
  }

  &:focus-visible {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 2px;
    border-radius: 4px;
  }
}

.api-docs-back__icon {
  flex-shrink: 0;
  color: inherit;
}
</style>
