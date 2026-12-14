<template>
  <settings-section
    class="backup-key-section"
    data-testid="backup-key-section"
    :divider="divider"
    :title="c('settings.backupKey.sections.key')"
  >
    <template #title-append>
      <span data-testid="backup-key-help">
        <FormHelpIcon :text="help" />
      </span>
    </template>

    <!-- The same two columns as the Backup storage section, so the buttons line up. -->
    <v-row class="my-0 align-center">
      <v-col
        class="py-0"
        cols="12"
        sm="6"
      >
        <v-skeleton-loader
          v-if="loading"
          class="backup-key-skeleton__summary"
          type="text"
        />

        <template v-else>
          <p
            class="p-2 mb-0 font-weight-600 heading--text"
            data-testid="backup-key-status"
          >
            {{ statusText }}
          </p>

          <p
            class="p-3 mb-0 text-gray-darken-1"
            data-testid="backup-key-summary"
          >
            {{ c('settings.backupKey.summary') }}
          </p>

          <p
            v-if="summary?.attention"
            class="mb-0 mt-1 text-warning body-2"
            data-testid="backup-key-attention"
          >
            {{ c(summary.attention) }}
          </p>
        </template>
      </v-col>

      <v-col
        class="py-0"
        :class="xs ? 'mt-4' : ''"
        cols="12"
        sm="6"
      >
        <v-skeleton-loader
          v-if="loading"
          class="backup-key-skeleton__button"
          type="image"
        />

        <AppButton
          v-else
          block
          data-testid="backup-key-manage"
          kind="field"
          size="large"
          type="button"
          @click="manageOpen = true"
        >
          {{ t('button.manage') }}
        </AppButton>
      </v-col>
    </v-row>

    <backup-key-manage-modal
      v-model="manageOpen"
      v-model:status="status"
    />
  </settings-section>
</template>

<script lang="ts" setup>
  import type { BackupKeyStatus } from './backup-key.api'
  // The Backup key section of Settings > Backups: the state of the key in a few words, what needs the owner, and Manage, which opens every
  // action of the key in a dialog. What the key is for is the help icon's tooltip. The status loads once here and is shared with the
  // dialog; a failed load leaves the dialog to say why and retry.
  import { useTranslation } from 'i18next-vue'
  import { computed, onMounted, ref } from 'vue'
  import { useDisplay } from 'vuetify'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import FormHelpIcon from '@/shared/ui/form/FormHelpIcon.vue'
  import SettingsSection from '@/shared/ui/settings-section/SettingsSection.vue'
  import { backupKeySummary } from './backup-key'
  import { backupKeyText } from './backup-key-copy'
  import { getBackupKey } from './backup-key.api'
  import BackupKeyManageModal from './BackupKeyManageModal.vue'

  withDefaults(defineProps<{
    divider?: boolean
  }>(), {
    divider: true,
  })

  const { t } = useTranslation()
  const { xs } = useDisplay()
  const c = backupKeyText(t)

  const loading = ref(true)
  const status = ref<BackupKeyStatus | null>(null)
  const manageOpen = ref(false)

  const summary = computed(() => status.value ? backupKeySummary(status.value) : null)
  const statusText = computed(() => summary.value
    ? c(summary.value.status, { fingerprint: status.value?.fingerprint ?? '' })
    : c('settings.backupKey.status.unknown'))
  const help = computed(() => [
    c('settings.backupKey.about'),
    c('settings.backupKey.notEncrypted'),
    c('settings.backupKey.keepSafe'),
  ].join(' '))

  onMounted(async () => {
    try {
      status.value = await getBackupKey()
    } catch {
      // The dialog loads it again and shows the error with Retry.
    } finally {
      loading.value = false
    }
  })
</script>

<style lang="scss" scoped>
.backup-key-skeleton {
  &__summary,
  &__button {
    background: transparent;
  }

  &__summary :deep(.v-skeleton-loader__text) {
    height: 12px;
    margin: 6px 0;
    max-width: 60%;
  }

  &__button :deep(.v-skeleton-loader__image) {
    height: 48px;
  }
}
</style>
