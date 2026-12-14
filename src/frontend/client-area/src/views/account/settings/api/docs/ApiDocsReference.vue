<template>
  <div
    class="api-docs-reference"
    data-testid="api-docs-reference"
  >
    <api-reference
      :key="dark ? 'dark' : 'light'"
      :configuration="configuration"
    >
      <template #sidebar-start>
        <slot name="sidebar-start" />
      </template>
    </api-reference>
  </div>
</template>

<script lang="ts" setup>
  import type { OpenApiDocument } from './api-docs.api'
  // Scalar's API reference of the document, in the panel's light or dark mode (no toggle of its own, no telemetry, no fonts of its own).
  // `sidebar-start` goes into the head of Scalar's sidebar, under its search. Only the docs page imports this component, lazily:
  // Scalar and its styles stay in that page's chunk.
  import { ApiReference } from '@scalar/api-reference'
  import { computed } from 'vue'
  import { scalarConfiguration } from './api-docs-config'
  import '@scalar/api-reference/style.css'

  const props = defineProps<{
    document: OpenApiDocument
    dark: boolean
  }>()

  const configuration = computed(() => scalarConfiguration(props.document, props.dark))
</script>
