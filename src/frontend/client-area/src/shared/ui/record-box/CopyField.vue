<template>
  <div class="copy-field d-flex align-start">
    <v-text-field
      :aria-label="label"
      class="v-input--md"
      :data-testid="valueTestid"
      density="compact"
      hide-details
      :model-value="value"
      readonly
      variant="outlined"
    />

    <copy-text-custom-button :text="value">
      <AppButton
        :aria-label="copyLabel ?? t('button.copy')"
        class="copy-field__button"
        :data-testid="copyTestid"
        icon
        kind="secondary"
        size="large"
        type="button"
      >
        <v-icon
          color="black"
          icon="$copy"
          size="20"
        />
      </AppButton>
    </copy-text-custom-button>
  </div>
</template>

<script lang="ts" setup>
  // A read-only text field with its copy button beside it, as the password toggle of the account dialogs. A code block keeps the copy icon
  // inside (`CopyTextButton`).
  import { useTranslation } from 'i18next-vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import CopyTextCustomButton from '@/shared/ui/buttons/CopyTextCustomButton.vue'

  defineProps<{
    value: string
    label?: string
    valueTestid?: string
    copyTestid?: string
    copyLabel?: string
  }>()

  const { t } = useTranslation()
</script>

<style lang="scss" scoped>
.copy-field {
  gap: 16px;
}

.copy-field__button.v-btn--icon {
  border-radius: 5px;
}
</style>
