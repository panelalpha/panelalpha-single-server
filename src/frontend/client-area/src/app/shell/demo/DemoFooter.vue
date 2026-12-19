<template>
  <div
    class="demo-footer mt-10 py-4"
    data-testid="shell-demo-footer"
  >
    <v-container class="px-0">
      <div class="demo-footer__row">
        <div class="demo-footer__copyright">
          {{ copyright }}
        </div>

        <div class="demo-footer__socials">
          <form
            :action="DEMO_NEWSLETTER_ACTION"
            class="demo-footer__subscribe mr-2"
            data-testid="shell-demo-newsletter"
            method="post"
            rel="noopener"
            target="_blank"
          >
            <v-text-field
              density="compact"
              hide-details
              name="EMAIL"
              placeholder="example@mail.com"
              prepend-inner-icon="$mail"
              required
              type="email"
              variant="outlined"
            />

            <input
              aria-hidden="true"
              class="demo-footer__honeypot"
              :name="NEWSLETTER_HONEYPOT"
              tabindex="-1"
              type="text"
              value=""
            >

            <AppButton
              class="mx-4"
              kind="primary"
              type="submit"
            >
              Subscribe
            </AppButton>
          </form>

          <div class="demo-footer__social-buttons">
            <AppButton
              v-for="link in DEMO_SOCIAL_LINKS"
              :key="link.href"
              :aria-label="link.label"
              :href="link.href"
              kind="row-action"
              rel="noopener"
              size="default"
              target="_blank"
            >
              <v-icon>{{ link.icon }}</v-icon>
            </AppButton>
          </div>
        </div>
      </div>
    </v-container>
  </div>
</template>

<script lang="ts" setup>
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import { DEMO_NEWSLETTER_ACTION, DEMO_SOCIAL_LINKS, demoCopyright, NEWSLETTER_HONEYPOT } from './demo-shell'

  const copyright = demoCopyright()
</script>

<style lang="scss" scoped>
.demo-footer {
  border-top: 1px solid var(--v-gray-lighten3);
  margin-top: auto;

  &__row {
    display: flex;
    justify-content: space-between;
    align-items: center;
  }

  &__socials,
  &__subscribe {
    display: flex;
    align-items: center;
  }

  &__subscribe :deep(.v-input) {
    min-width: 240px;
  }

  &__honeypot {
    position: absolute;
    left: -5000px;
  }

  @media (max-width: 1263px) {
    &__row {
      flex-direction: column-reverse;
    }

    &__copyright {
      margin-top: 24px;
      margin-bottom: 32px;
    }
  }

  @media (max-width: 599px) {
    &__socials {
      flex-direction: column;
      align-self: stretch;
      padding-inline: 16px;
    }

    &__subscribe {
      align-self: stretch;
      margin-right: 0 !important;
    }

    &__subscribe :deep(.v-input) {
      min-width: 0;
      flex: 1 1 auto;
    }

    &__social-buttons {
      margin-top: 16px;
    }
  }
}
</style>
