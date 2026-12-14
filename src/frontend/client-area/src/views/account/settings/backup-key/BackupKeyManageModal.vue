<template>
  <AppDialog
    v-model="open"
    overlay
    scroll-lock="mobile"
    transition="custom-dialog-transition"
  >
    <basic-modal
      :buttons="buttons"
      class="backup-key-manage-modal card-width-724"
      data-testid="backup-key-manage-modal"
      icon="$lockoutline"
      :title="c('settings.backupKey.sections.key')"
      @button-click="open = false"
      @modal-close="open = false"
    >
      <template #custom>
        <backup-key-settings
          v-model:status="status"
          class="pb-4"
        />
      </template>
    </basic-modal>
  </AppDialog>
</template>

<script lang="ts" setup>
  import type { BackupKeyStatus } from './backup-key.api'
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  // Manage of the Backup key row: everything the key offers (enable, export, rotate, sync, import, the earlier keys), on the status the
  // row shares with it.
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'
  import { backupKeyText } from './backup-key-copy'
  import BackupKeySettings from './BackupKeySettings.vue'

  const open = defineModel<boolean>({ default: false })
  const status = defineModel<BackupKeyStatus | null>('status', { default: null })

  const { t } = useTranslation()
  const c = backupKeyText(t)

  const buttons = computed<ModalButton[]>(() => [
    { id: 'close', label: t('button.close'), color: 'normal', type: 'cancel', testId: 'backup-key-manage-close' },
  ])
</script>
