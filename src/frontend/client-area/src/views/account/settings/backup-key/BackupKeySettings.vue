<template>
  <div
    class="backup-key-settings"
    data-testid="backup-key-settings"
  >
    <div class="backup-key-current">
      <div
        v-if="loading"
        data-testid="backup-key-skeleton"
      >
        <v-skeleton-loader
          class="backup-key-skeleton"
          type="text@3"
        />
      </div>

      <error-card
        v-else-if="!status"
        class="mb-0"
        data-testid="backup-key-error"
        :message="loadErrors.join(' ')"
      >
        <template #action>
          <AppButton
            data-testid="backup-key-retry"
            kind="field"
            type="button"
            @click="load"
          >
            {{ t('button.retry') }}
          </AppButton>
        </template>
      </error-card>

      <template v-else>
        <!-- A key without a recovery file: it stays until the export, and comes back with every rotation. -->
        <AppMessage
          v-if="needsExport"
          class="mb-4"
          data-testid="backup-key-export-needed"
          role="alert"
          variant="warning"
        >
          <p>{{ c('settings.backupKey.exportNeeded') }}</p>

          <template #action>
            <AppButton
              data-testid="backup-key-export-needed-action"
              kind="primary"
              type="button"
              @click="exportOpen = true"
            >
              {{ c('settings.backupKey.export') }}
            </AppButton>
          </template>
        </AppMessage>

        <!-- The panel cannot read what it stored: only an import brings the key back. -->
        <AppMessage
          v-if="status.state === 'unreadable'"
          class="mb-4"
          data-testid="backup-key-unreadable"
          variant="error"
        >
          <p>{{ c('settings.backupKey.unreadable') }}</p>
        </AppMessage>

        <template v-else-if="status.state === 'off'">
          <p
            class="p-2 font-weight-600"
            data-testid="backup-key-off"
          >
            {{ c('settings.backupKey.off.none') }}
          </p>

          <AppMessage
            v-if="outdated"
            class="mb-4"
            data-testid="backup-key-engine-outdated"
            variant="info"
          >
            <p>{{ c('settings.backupKey.off.engineOutdated') }}</p>
          </AppMessage>
        </template>

        <template v-else>
          <dl
            class="backup-key-facts"
            :class="exported ? 'mb-2' : 'mb-4'"
          >
            <div class="backup-key-fact d-flex">
              <dt class="p-2 text--gray-darken1">
                {{ c('settings.backupKey.fingerprint') }}
              </dt>

              <dd
                class="backup-key-mono p-2"
                data-testid="backup-key-fingerprint"
              >
                {{ status.fingerprint }}
              </dd>
            </div>

            <div class="backup-key-fact d-flex">
              <dt class="p-2 text--gray-darken1">
                {{ c('settings.backupKey.created') }}
              </dt>

              <dd
                class="p-2"
                data-testid="backup-key-created"
              >
                {{ formatDate(status.created_at, { time: true }) }}
              </dd>
            </div>

            <div
              v-if="server && server.variant === 'success'"
              class="backup-key-fact d-flex"
            >
              <dt class="p-2 text--gray-darken1">
                {{ c('settings.backupKey.server.label') }}
              </dt>

              <dd
                class="p-2"
                data-testid="backup-key-server"
              >
                {{ c(server.text) }}
              </dd>
            </div>
          </dl>

          <p
            v-if="exported"
            class="p-3 text--gray-darken1 mb-4"
            data-testid="backup-key-exported"
          >
            {{ c(exported.text, { date: formatDate(exported.at, { time: true }), by: exported.by }) }}
          </p>

          <AppMessage
            v-if="status.state === 'waiting'"
            class="mb-4"
            data-testid="backup-key-waiting"
            variant="info"
          >
            <p>{{ c('settings.backupKey.waiting') }}</p>

            <p
              v-if="notice"
              data-testid="backup-key-server-notice"
            >
              {{ notice }}
            </p>
          </AppMessage>

          <AppMessage
            v-if="server && server.variant !== 'success'"
            class="mb-4"
            data-testid="backup-key-server"
            :variant="server.variant"
          >
            <p>
              {{ c(server.text) }}
              <template v-if="server.detail">
                {{ server.detail }}
              </template>
            </p>

            <p
              v-if="notice"
              data-testid="backup-key-server-notice"
            >
              {{ notice }}
            </p>
          </AppMessage>
        </template>

        <AppMessage
          v-if="unknown.length > 0"
          class="mb-4"
          data-testid="backup-key-unknown-keys"
          variant="warning"
        >
          <p>{{ c('settings.backupKey.warnings.unknownKeys', { fingerprints: unknown.join(', ') }) }}</p>
        </AppMessage>

        <div class="backup-key-actions d-flex flex-wrap">
          <AppButton
            v-if="status.state === 'off'"
            data-testid="backup-key-enable"
            kind="primary"
            size="large"
            type="button"
            @click="confirm('enable')"
          >
            {{ c('settings.backupKey.enable') }}
          </AppButton>

          <template v-if="status.state === 'waiting' || status.state === 'active'">
            <AppButton
              data-testid="backup-key-export"
              kind="primary"
              size="large"
              type="button"
              @click="exportOpen = true"
            >
              {{ c('settings.backupKey.export') }}
            </AppButton>

            <AppButton
              data-testid="backup-key-rotate"
              :disabled="!rotatable"
              kind="field"
              size="large"
              type="button"
              @click="confirm('rotate')"
            >
              {{ c('settings.backupKey.rotate') }}
            </AppButton>

            <AppButton
              data-testid="backup-key-sync"
              kind="field"
              :loading="syncing"
              size="large"
              type="button"
              @click="sync"
            >
              {{ c('settings.backupKey.sync') }}
            </AppButton>
          </template>

          <AppButton
            data-testid="backup-key-import"
            :kind="status.state === 'unreadable' ? 'primary' : 'field'"
            size="large"
            type="button"
            @click="importOpen = true"
          >
            {{ c('settings.backupKey.import') }}
          </AppButton>
        </div>

        <p
          v-if="status.state !== 'off' && status.state !== 'unreadable' && !rotatable"
          class="p-3 text--gray-darken1 mt-2 mb-0"
          data-testid="backup-key-rotate-full"
        >
          {{ c('settings.backupKey.rotateFull', { max: status.max_keys }) }}
        </p>

        <p
          class="p-3 text--gray-darken1 mt-4 mb-0"
          data-testid="backup-key-no-disable"
        >
          {{ c('settings.backupKey.noDisable') }}
        </p>
      </template>
    </div>

    <div
      v-if="status && status.earlier.length > 0"
      class="backup-key-earlier-keys"
      data-testid="backup-key-earlier-keys"
    >
      <v-divider class="my-6" />

      <p class="p-1 mb-2 font-weight-600 heading--text">
        {{ c('settings.backupKey.sections.earlier') }}
      </p>

      <p class="p-3 text--gray-darken1">
        {{ c('settings.backupKey.earlier.about') }}
      </p>

      <div
        v-for="key in status.earlier"
        :key="key.fingerprint"
        class="backup-key-earlier d-flex align-center"
        data-testid="backup-key-earlier"
      >
        <div class="backup-key-earlier__text flex-grow-1">
          <div class="backup-key-mono p-2">
            {{ key.fingerprint }}
          </div>

          <div
            v-if="key.created_at"
            class="p-3 text--gray-darken1"
          >
            {{ c('settings.backupKey.earlier.created', { date: formatDate(key.created_at) }) }}
          </div>
        </div>

        <AppButton
          class="flex-shrink-0"
          color="error"
          :data-testid="`backup-key-remove-${key.fingerprint}`"
          kind="secondary"
          type="button"
          @click="confirm('remove', key.fingerprint)"
        >
          {{ t('button.remove') }}
        </AppButton>
      </div>
    </div>

    <backup-key-confirm-modal
      v-model="confirmOpen"
      :action="confirmAction"
      :fingerprint="confirmFingerprint"
      @done="onDone"
    />

    <backup-key-export-modal
      v-model="exportOpen"
      @exported="refresh"
    />

    <backup-key-import-modal
      v-model="importOpen"
      @imported="status = $event"
    />
  </div>
</template>

<script lang="ts" setup>
  import type { BackupKeyStatus } from './backup-key.api'
  // What the Backup key dialog of the Community Settings > Backups manages: the key the panel makes and gives to the server, which seals
  // the secret values of each backup's manifest with it. `v-model:status` shares the status with the Backup key row; without one it loads
  // it here (the status asks the server). Read again once a recovery file was exported (the panel records the export). The key itself
  // is only ever in the export dialog.
  import { useTranslation } from 'i18next-vue'
  import { computed, onMounted, ref } from 'vue'
  import { loadErrorMessages } from '@/views/account/settings/settings-errors'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import { useDateFormat } from '@/shared/time/use-date-format'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import ErrorCard from '@/shared/ui/error-card/ErrorCard.vue'
  import AppMessage from '@/shared/ui/message/AppMessage.vue'
  import { canRotate, exportedLine, exportNeeded, serverLine, serverNotice, serverOutdated, unknownKeys } from './backup-key'
  import { backupKeyText } from './backup-key-copy'
  import { getBackupKey, syncBackupKey } from './backup-key.api'
  import BackupKeyConfirmModal from './BackupKeyConfirmModal.vue'
  import BackupKeyExportModal from './BackupKeyExportModal.vue'
  import BackupKeyImportModal from './BackupKeyImportModal.vue'

  type ConfirmAction = 'enable' | 'rotate' | 'remove'

  const { t } = useTranslation()
  const c = backupKeyText(t)
  const alerts = useAlertsStore()
  const formatDate = useDateFormat()

  const status = defineModel<BackupKeyStatus | null>('status', { default: null })
  const loading = ref(status.value === null)
  const loadErrors = ref<string[]>([])
  const syncing = ref(false)

  const confirmOpen = ref(false)
  const confirmAction = ref<ConfirmAction>('enable')
  const confirmFingerprint = ref('')
  const exportOpen = ref(false)
  const importOpen = ref(false)

  const outdated = computed(() => !!status.value && serverOutdated(status.value))
  const server = computed(() => status.value ? serverLine(status.value) : null)
  const notice = computed(() => status.value ? serverNotice(status.value) : null)
  const needsExport = computed(() => !!status.value && exportNeeded(status.value))
  const exported = computed(() => status.value ? exportedLine(status.value) : null)
  const unknown = computed(() => status.value ? unknownKeys(status.value) : [])
  const rotatable = computed(() => !!status.value && canRotate(status.value))

  // Also the Retry of the load error.
  async function load (): Promise<void> {
    loading.value = true
    loadErrors.value = []
    try {
      status.value = await getBackupKey()
    } catch (error) {
      loadErrors.value = loadErrorMessages(error)
    } finally {
      loading.value = false
    }
  }

  // The status as it is now, without the skeleton: the dialogs stay as they are. A failed read keeps the status shown, and an answer that
  // a later change of the status overtook is dropped.
  let refreshes = 0
  async function refresh (): Promise<void> {
    const mine = ++refreshes
    const before = status.value
    try {
      const next = await getBackupKey()
      if (mine === refreshes && status.value === before) {
        status.value = next
      }
    } catch {
      // The warning stays until the next load.
    }
  }

  function confirm (action: ConfirmAction, fingerprint = ''): void {
    confirmAction.value = action
    confirmFingerprint.value = fingerprint
    confirmOpen.value = true
  }

  /** A new key has no recovery file yet: the export follows at once. */
  function onDone (next: BackupKeyStatus): void {
    status.value = next
    if (confirmAction.value !== 'remove') {
      exportOpen.value = true
    }
  }

  async function sync (): Promise<void> {
    if (syncing.value) {
      return
    }
    syncing.value = true
    try {
      status.value = await syncBackupKey()
      alerts.addAlert({ success: true, successMessage: c('settings.backupKey.synced') })
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      syncing.value = false
    }
  }

  onMounted(() => {
    if (status.value === null) {
      void load()
    }
  })
</script>

<style lang="scss" scoped>
.backup-key-skeleton {
  max-width: 480px;
  background: transparent;
}

.backup-key-mono {
  font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, 'Liberation Mono', monospace;
  word-break: break-all;
}

.backup-key-facts {
  margin: 0;
}

.backup-key-fact dt {
  flex: 0 0 120px;
}

.backup-key-fact dd {
  min-width: 0;
  margin: 0;
}

.backup-key-actions {
  gap: 8px;
}

.backup-key-earlier {
  gap: 16px;

  & + & {
    margin-top: 12px;
  }
}

.backup-key-earlier__text {
  min-width: 0;
}
</style>
