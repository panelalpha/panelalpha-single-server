<template>
  <div
    class="app-access-details"
    data-testid="app-access-details"
  >
    <LabeledField
      v-for="(row, index) in rows"
      :key="`${row.kind}-${index}`"
      class="mb-6"
      :data-testid="`app-access-details-${row.kind}`"
      :label="t(`heading.instance.accessDetails.field.${row.kind}`)"
    >
      <template #label-append>
        <FormHelpIcon :text="row.kind === 'password' ? t('heading.instance.accessDetails.info') : t('heading.instance.accessDetails.loginInfo')" />
      </template>

      <div class="d-flex align-center app-access-details__row">
        <v-text-field
          class="v-input--md"
          :data-testid="`app-access-details-${row.kind}-value`"
          density="compact"
          hide-details
          :model-value="row.value ?? ''"
          readonly
          :type="row.kind === 'password' ? 'password' : 'text'"
          variant="outlined"
        />

        <CopyTextCustomButton
          v-if="row.value !== null"
          :text="row.value"
        >
          <AppButton
            :aria-label="`${t('button.copy')} ${t(`heading.instance.accessDetails.field.${row.kind}`)}`"
            class="app-access-details__button"
            :data-testid="`app-access-details-${row.kind}-copy`"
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
      v-if="credentials && !credentials.available"
      class="p-2 mb-4"
      data-testid="app-access-details-unavailable"
    >
      {{ t('heading.instance.accessDetails.unavailable') }}
    </p>

    <p
      v-if="credentials?.note"
      class="p-2 mb-4"
      data-testid="app-access-details-note"
    >
      {{ credentials.note }}
    </p>

    <AppButton
      v-if="!credentials && !loading"
      data-testid="app-access-details-reveal"
      kind="link"
      size="small"
      @click="reveal"
    >
      {{ t('button.showAccessDetails') }}
    </AppButton>
  </div>
</template>

<script lang="ts" setup>
  // The login an app's recipe had the Engine generate, for the "Access details" popup (`AccessDetailsPopup`). The project
  // payload carries the pointer only (the field kinds); the values are read when the user asks for them
  // (`autoload` asks at once, as the popup does; "Show Access Details" asks again after a failed read) and are kept in
  // this component only: each read is recorded in the project's activity log. The password is always masked; both
  // fields can be copied.
  import type { AppCredentialKind, AppCredentials, AppCredentialsPointer } from '@/entities/project/app-credentials.api'
  import { useTranslation } from 'i18next-vue'
  import { computed, onMounted, ref } from 'vue'
  import { revealAppCredentials } from '@/entities/project/app-credentials.api'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import CopyTextCustomButton from '@/shared/ui/buttons/CopyTextCustomButton.vue'
  import FormHelpIcon from '@/shared/ui/form/FormHelpIcon.vue'
  import LabeledField from '@/shared/ui/form/LabeledField.vue'

  const props = withDefaults(defineProps<{
    instanceId: number | string
    pointer: AppCredentialsPointer
    /** Read the values when mounted (the popup), instead of on "Show Access Details". */
    autoload?: boolean
  }>(), {
    autoload: false,
  })

  interface Row {
    kind: AppCredentialKind
    value: string | null
  }

  const { t } = useTranslation()
  const alerts = useAlertsStore()

  const credentials = ref<AppCredentials | null>(null)
  const loading = ref(false)

  /** Before the read, the pointer's kinds, masked; after it, the values the Engine reported. */
  const rows = computed<Row[]>(() => credentials.value
    ? credentials.value.fields.map(field => ({ kind: field.kind, value: field.value }))
    : props.pointer.fields.map(field => ({ kind: field.kind, value: null })))

  async function reveal (): Promise<void> {
    if (loading.value) {
      return
    }
    loading.value = true
    try {
      credentials.value = await revealAppCredentials(props.instanceId)
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      loading.value = false
    }
  }

  onMounted(() => {
    if (props.autoload) {
      void reveal()
    }
  })
</script>

<style lang="scss" scoped>
.app-access-details__row {
  gap: 16px;
}

// The icon button is round by default; the field beside it has a 5px radius, as in CopyField.
.app-access-details__button.v-btn--icon {
  border-radius: 5px;
}
</style>
