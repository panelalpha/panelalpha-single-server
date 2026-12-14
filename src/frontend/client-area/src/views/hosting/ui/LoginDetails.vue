<template>
  <div
    class="login-details"
    data-testid="login-details"
  >
    <p
      v-safe-html="lead"
      class="mb-4"
      data-testid="login-details-lead"
    />

    <LabeledField
      v-for="row in rows"
      :key="row.field"
      class="mb-4"
      :data-testid="`login-details-${row.field}`"
      :label="row.label"
    >
      <div class="d-flex align-start login-details__row">
        <code
          v-if="row.field === 'command'"
          class="base--text p-2 login-details__command"
          :data-testid="`login-details-${row.field}-value`"
        >{{ row.value }}</code>

        <v-text-field
          v-else
          :aria-label="row.label"
          class="v-input--md"
          :data-testid="`login-details-${row.field}-value`"
          density="compact"
          hide-details
          :model-value="row.value"
          readonly
          variant="outlined"
        />

        <CopyTextCustomButton :text="row.value">
          <AppButton
            :aria-label="`${t('button.copy')} ${row.label}`"
            class="login-details__button"
            :data-testid="`login-details-${row.field}-copy`"
            icon
            kind="secondary"
            size="large"
          >
            <v-icon
              color="primary"
              icon="$copy"
              size="20"
            />
          </AppButton>
        </CopyTextCustomButton>
      </div>
    </LabeledField>

    <p
      class="mb-0"
      data-testid="login-details-password-note"
    >
      {{ t(`heading.hosting.loginDetails.passwordNote.${kind === 'ftp' ? 'ftp' : 'sftp'}`) }}
    </p>
  </div>
</template>

<script lang="ts" setup>
  import type { LoginDetails } from './login-details'
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import { escapeHtml } from '@/shared/format/escape-html'
  import { vSafeHtml } from '@/shared/html/v-safe-html'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import CopyTextCustomButton from '@/shared/ui/buttons/CopyTextCustomButton.vue'
  import LabeledField from '@/shared/ui/form/LabeledField.vue'
  import { loginDetailsCommand } from './login-details'

  const props = defineProps<LoginDetails>()

  const { t } = useTranslation()

  // The account name is escaped here, so the interpolation can stay raw and keep the `<b>` of the text.
  const lead = computed(() => t('heading.hosting.loginDetails.lead', {
    protocol: props.kind.toUpperCase(),
    user: escapeHtml(props.username),
    interpolation: { escapeValue: false },
  }))

  const rows = computed(() => {
    const command = loginDetailsCommand(props.kind, props.username, props.host, props.port)
    const list = [
      { field: 'host', value: props.host },
      { field: 'port', value: String(props.port) },
      { field: 'username', value: props.username },
      ...(command === null ? [] : [{ field: 'command', value: command }]),
    ]
    return list.map(row => ({ ...row, label: t(`heading.hosting.loginDetails.${row.field}`) }))
  })
</script>

<style lang="scss" scoped>
.login-details__row {
  gap: 16px;
}

.login-details__command {
  flex: 1 1 auto;
  min-width: 0;
  overflow-wrap: anywhere;
  align-self: center;
}

// The icon button is round by default; the field beside it has a 5px radius, as in CopyField.
.login-details__button.v-btn--icon {
  border-radius: 5px;
}
</style>
