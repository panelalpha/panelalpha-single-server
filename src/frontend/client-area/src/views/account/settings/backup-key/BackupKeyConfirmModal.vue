<template>
  <AppDialog
    v-model="open"
    :overlay="!saving"
    :persistent="saving"
    scroll-lock="mobile"
    transition="custom-dialog-transition"
  >
    <basic-modal
      :buttons="buttons"
      class="backup-key-confirm-modal card-width-560"
      :color="action === 'remove' ? 'error' : 'primary'"
      confirm-required
      :confirmed="confirmed"
      :data-testid="`backup-key-${action}-modal`"
      :icon="action === 'remove' ? '$alertwarning' : '$lockoutline'"
      :submitting="saving"
      :title="c(`settings.backupKey.${action}Modal.title`)"
      @button-click="onButton"
      @modal-close="close"
    >
      <template #custom>
        <div data-testid="backup-key-confirm-text">
          <template v-if="action === 'enable'">
            <p class="p-2">
              {{ c('settings.backupKey.about') }}
            </p>

            <p class="p-2">
              {{ c('settings.backupKey.notEncrypted') }}
            </p>

            <p class="p-2">
              {{ c('settings.backupKey.enableModal.permanent') }}
            </p>
          </template>

          <template v-else-if="action === 'rotate'">
            <p class="p-2">
              {{ c('settings.backupKey.rotateModal.text') }}
            </p>

            <p class="p-2">
              {{ c('settings.backupKey.rotateModal.export') }}
            </p>
          </template>

          <template v-else>
            <p class="p-2">
              {{ c('settings.backupKey.removeModal.text', { fingerprint }) }}
            </p>

            <p
              class="p-2"
              data-testid="backup-key-remove-safe"
            >
              {{ c('settings.backupKey.removeModal.safe') }}
            </p>

            <!-- What still needs the key on the server, counted when the dialog opens, and what could not be counted. -->
            <AppMessage
              class="mt-2"
              :data-state="usageState"
              data-testid="backup-key-remove-usage"
              :variant="usageVariant"
            >
              <p v-if="usageState === 'loading'">
                {{ c('settings.backupKey.removeModal.usage.counting') }}
              </p>

              <p v-else-if="usageState === 'failed'">
                {{ c('settings.backupKey.removeModal.usage.failed') }}
              </p>

              <template v-else-if="usage">
                <p
                  v-if="usage.backups > 0"
                  data-testid="backup-key-remove-usage-used"
                >
                  {{ count('settings.backupKey.removeModal.usage.used', usage.backups) }}
                </p>

                <p
                  v-else
                  data-testid="backup-key-remove-usage-none"
                >
                  {{ c('settings.backupKey.removeModal.usage.none') }}
                </p>

                <p
                  v-if="usage.backups_unknown > 0"
                  data-testid="backup-key-remove-usage-unknown"
                >
                  {{ count('settings.backupKey.removeModal.usage.unknown', usage.backups_unknown) }}
                </p>

                <p
                  v-if="usage.engines_unread.length > 0"
                  data-testid="backup-key-remove-usage-unread"
                >
                  {{ c('settings.backupKey.removeModal.usage.unread') }}
                </p>

                <p
                  v-if="usage.engines_not_counted.length > 0"
                  data-testid="backup-key-remove-usage-not-counted"
                >
                  {{ c('settings.backupKey.removeModal.usage.notCounted') }}
                </p>
              </template>
            </AppMessage>
          </template>
        </div>

        <v-form class="d-flex flex-column">
          <div class="last-child d-flex flex-column align-start w-100 pb-4">
            <p class="p-2">
              <b>{{ t('message.confirmAction') }}</b>
            </p>

            <div class="base--text d-flex align-center p-2">
              <checkbox
                color="primary"
                data-testid="backup-key-confirm-check"
                :label="c(`settings.backupKey.${action}Modal.acknowledge`)"
                :model-value="confirmed"
                @update:model-value="confirmed = $event"
              />
            </div>
          </div>
        </v-form>

        <div
          v-if="error"
          class="text-error p-2 mt-4"
          data-testid="backup-key-confirm-error"
        >
          {{ error }}
        </div>
      </template>
    </basic-modal>
  </AppDialog>
</template>

<script lang="ts" setup>
  import type { BackupKeyStatus, BackupKeyUsage } from './backup-key.api'
  import type { MessageVariant } from '@/shared/ui/message/app-message'
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  // The confirmation of the three changes of the key that cannot be taken back: making it (it is never switched off), rotating it (the
  // recovery file in hand no longer holds the current key) and removing an earlier one (its backups can no longer be restored elsewhere;
  // the dialog counts on the server what still needs it).
  // The dialog sends the request and shows its refusal; the tab gets the new status (`done`).
  import { useTranslation } from 'i18next-vue'
  import { computed, ref, watch } from 'vue'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import Checkbox from '@/shared/ui/form/Checkbox.vue'
  import AppMessage from '@/shared/ui/message/AppMessage.vue'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'
  import { backupKeyCount, backupKeyText } from './backup-key-copy'
  import { enableBackupKey, getBackupKeyUsage, removeBackupKey, rotateBackupKey } from './backup-key.api'

  const props = withDefaults(defineProps<{
    action: 'enable' | 'rotate' | 'remove'
    /** The earlier key to remove. */
    fingerprint?: string
  }>(), {
    fingerprint: '',
  })

  const emit = defineEmits<{
    done: [status: BackupKeyStatus]
  }>()

  const open = defineModel<boolean>({ default: false })

  const { t } = useTranslation()
  const c = backupKeyText(t)
  const count = backupKeyCount(t)
  const alerts = useAlertsStore()

  // The removal's count: asked for when the dialog opens; a dialog opened again takes only its own answer.
  const usage = ref<BackupKeyUsage | null>(null)
  const usageState = ref<'' | 'loading' | 'done' | 'failed'>('')
  let usageRequest = 0
  const usageVariant = computed<MessageVariant>(() => {
    if (usageState.value !== 'done' || !usage.value) {
      return 'info'
    }
    if (usage.value.backups > 0) {
      return 'error'
    }
    const uncertain = usage.value.backups_unknown > 0 || usage.value.engines_unread.length > 0 || usage.value.engines_not_counted.length > 0
    return uncertain ? 'warning' : 'info'
  })

  async function loadUsage (fingerprint: string): Promise<void> {
    const mine = ++usageRequest
    usage.value = null
    usageState.value = 'loading'
    try {
      const answer = await getBackupKeyUsage(fingerprint)
      if (mine === usageRequest) {
        usage.value = {
          ...answer,
          engines_unread: Array.isArray(answer.engines_unread) ? answer.engines_unread : [],
          engines_not_counted: Array.isArray(answer.engines_not_counted) ? answer.engines_not_counted : [],
        }
        usageState.value = 'done'
      }
    } catch {
      if (mine === usageRequest) {
        usageState.value = 'failed'
      }
    }
  }

  const saving = ref(false)
  const error = ref('')
  const confirmed = ref(false)

  const DONE = {
    enable: 'settings.backupKey.enabled',
    rotate: 'settings.backupKey.rotated',
    remove: 'settings.backupKey.removed',
  } as const

  const buttons = computed<ModalButton[]>(() => [
    { id: 'confirm', label: c(`settings.backupKey.${props.action}Modal.confirm`), color: props.action === 'remove' ? 'error' : 'primary', testId: 'backup-key-confirm', disabled: saving.value },
    { id: 'cancel', label: t('button.cancel'), color: 'normal', type: 'cancel', testId: 'backup-key-confirm-cancel', disabled: saving.value },
  ])

  function onButton (id: string): void {
    if (id === 'confirm') {
      void submit()
      return
    }
    close()
  }

  function close (): void {
    if (!saving.value) {
      open.value = false
    }
  }

  watch(open, isOpen => {
    usageRequest += 1
    usage.value = null
    usageState.value = ''
    if (isOpen) {
      saving.value = false
      error.value = ''
      confirmed.value = false
      if (props.action === 'remove' && props.fingerprint !== '') {
        void loadUsage(props.fingerprint)
      }
    }
  }, { immediate: true })

  function request (): Promise<BackupKeyStatus> {
    if (props.action === 'enable') {
      return enableBackupKey()
    }
    return props.action === 'rotate' ? rotateBackupKey() : removeBackupKey(props.fingerprint)
  }

  async function submit (): Promise<void> {
    if (saving.value || !confirmed.value) {
      return
    }
    error.value = ''
    saving.value = true
    let status: BackupKeyStatus
    try {
      status = await request()
    } catch (error_) {
      error.value = getErrorMessage(error_)
      saving.value = false
      return
    }
    saving.value = false
    alerts.addAlert({ success: true, successMessage: c(DONE[props.action]) })
    emit('done', status)
    open.value = false
  }
</script>
