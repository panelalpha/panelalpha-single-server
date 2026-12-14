<template>
  <div
    class="error-page"
    data-testid="connection-error"
    role="alert"
  >
    <div class="wrapper">
      <div class="card">
        <v-icon
          class="error-logo"
          color="error"
          icon="$alertcircle"
          size="64"
        />

        <p
          class="error-text"
          data-testid="connection-error-title"
        >
          {{ t('heading.errorPage.title', { defaultValue: 'Something went wrong.' }) }}
        </p>

        <p
          class="error-subtext"
          data-testid="connection-error-info"
        >
          {{ t('heading.errorPage.subtitle', { defaultValue: 'Try again in a minute' }) }}
        </p>

        <AppButton
          data-testid="connection-error-retry"
          kind="primary"
          :loading="retrying"
          size="large"
          @click="retry"
        >
          <span class="font-weight-600">{{ t('button.tryAgain', { defaultValue: 'Try Again' }) }}</span>
        </AppButton>
      </div>
    </div>
  </div>
</template>

<script lang="ts" setup>
  // The page `App.vue` shows instead of the shell when the boot `GET /home` failed (offline, or the server answered with an
  // error). The translations come from the same server and may be missing too, so every text has its English default. Try
  // again loads the requested URL again: the translations and `/home` both start over. No logo: the branding is in `/home`.
  // The layout is the one of the 404 page (`PageNotFoundView`).
  import { useTranslation } from 'i18next-vue'
  import { ref } from 'vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'

  const props = withDefaults(defineProps<{
    /** Loads the page again; a prop so a test can see the call. */
    reload?: () => void
  }>(), {
    reload: () => window.location.reload(),
  })

  const { t } = useTranslation()

  const retrying = ref(false)

  function retry (): void {
    retrying.value = true
    props.reload()
  }
</script>

<style lang="scss" scoped>
  @use '@/app/styles/legacy/tokens/variables' as v;

  .error-page {
    height: 100vh;
    max-height: 100vh;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    padding: 24px;

    .wrapper {
      max-height: 600px;
      height: 100%;
      display: flex;
      flex-direction: column;
      justify-content: center;
    }

    // The background comes from the global `.v-application .error-page .card` rule, as on the 404 page.
    .card {
      align-self: center;
      border-radius: 4px;
      max-width: 480px;
      width: 100%;
      padding: 16px;
      display: flex;
      align-items: center;
      flex-direction: column;

      .error-logo {
        margin-bottom: 40px;
      }

      .error-text {
        color: var(--v-gray-darken2);
        text-align: center;
        font-size: v.$font-size-h1 !important;
        line-height: v.$line-height-h1;
        font-weight: v.$font-weight-bold;
      }

      .error-subtext {
        text-align: center;
        color: var(--v-gray-darken1);
        font-size: v.$font-size-base;
        line-height: v.$line-height-base;
        max-width: 278px;
        margin-bottom: 40px;
      }
    }
  }
</style>
