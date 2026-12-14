<template>
  <div
    class="api-docs"
    data-testid="api-docs"
  >
    <h1
      class="d-sr-only"
      data-testid="api-docs-title"
    >
      {{ t(backend.text('settings.api.docs.title')) }}
    </h1>

    <api-docs-reference
      v-if="!loading && !failure && document && hasOperations(document)"
      :dark="dark"
      :document="document"
    >
      <template #sidebar-start>
        <div class="api-docs__sidebar-back">
          <api-docs-back />
        </div>
      </template>
    </api-docs-reference>

    <api-docs-skeleton v-else-if="loading" />

    <div
      v-else
      class="api-docs__state"
    >
      <api-docs-back class="mb-4" />

      <v-card
        v-if="failure"
        elevation="4"
      >
        <EmptyState
          :data-testid="`api-docs-${failure}`"
          :desc="t(backend.text(`settings.api.docs.${failure}.desc`))"
          :title="t(backend.text(`settings.api.docs.${failure}.title`))"
          title-tag="h6"
          variant="panel"
        >
          <template
            v-if="failure !== 'too-old'"
            #action
          >
            <AppButton
              data-testid="api-docs-retry"
              kind="field"
              type="button"
              @click="load"
            >
              {{ t('button.retry') }}
            </AppButton>
          </template>
        </EmptyState>
      </v-card>

      <v-card
        v-else
        elevation="4"
      >
        <EmptyState
          data-testid="api-docs-empty"
          :desc="t(backend.text('settings.api.docs.empty.desc'))"
          :title="t(backend.text('settings.api.docs.empty.title'))"
          title-tag="h6"
          variant="panel"
        />
      </v-card>
    </div>
  </div>
</template>

<script lang="ts" setup>
  import type { ApiDocsFailure, OpenApiDocument } from './api-docs.api'
  // The REST API reference of the Community panel (Settings, API, REST) or of a paid edition's API page (its `ApiBackend`): the panel's
  // OpenAPI document drawn by Scalar over the whole width under the navbar, in the panel's light or dark mode, with the way back to
  // the tokens in the head of Scalar's sidebar. Scalar
  // is loaded only here, after the document. The states (loading, an Engine too old to describe its API (404) with nothing to retry,
  // no answer from it (503) and other failures with Retry, a document without operations) are cards with the way back above them.
  import { useTranslation } from 'i18next-vue'
  import { computed, defineAsyncComponent, onMounted, ref, shallowRef } from 'vue'
  import { useTheme } from 'vuetify'
  import { useApiBackend } from '@/views/account/settings/api/api-backend'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import EmptyState from '@/shared/ui/empty-state/EmptyState.vue'
  import { apiDocsFailure, hasOperations } from './api-docs.api'
  import ApiDocsBack from './ApiDocsBack.vue'
  import ApiDocsSkeleton from './ApiDocsSkeleton.vue'

  const ApiDocsReference = defineAsyncComponent({
    loader: () => import('./ApiDocsReference.vue').then(module => module.default),
    loadingComponent: ApiDocsSkeleton,
    delay: 0,
  })

  const backend = useApiBackend()
  const { t } = useTranslation()
  const theme = useTheme()

  const loading = ref(true)
  const failure = ref<ApiDocsFailure | null>(null)
  const document = shallowRef<OpenApiDocument | null>(null)

  const dark = computed(() => theme.global.current.value.dark)

  async function load (): Promise<void> {
    loading.value = true
    failure.value = null
    try {
      document.value = await backend.docs.load()
    } catch (error) {
      document.value = null
      failure.value = apiDocsFailure(error)
    } finally {
      loading.value = false
    }
  }

  onMounted(() => {
    void load()
  })
</script>

<style lang="scss" scoped>
// Scalar takes the whole width under the navbar: no page frame, no container, no gutters.
.api-docs {
  width: 100%;
}

// Lined up with the items of Scalar's sidebar, under its search.
.api-docs__sidebar-back {
  padding: 4px 12px 8px;
}

.api-docs__state {
  padding: 24px;
}
</style>
