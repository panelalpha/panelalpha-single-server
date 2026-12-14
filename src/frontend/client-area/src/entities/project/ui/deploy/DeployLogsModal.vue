<template>
  <AppDialog
    :model-value="isOpen"
    scroll-lock="mobile"
    transition="custom-dialog-transition"
    @close="close"
  >
    <BasicModal
      close-testid="deploy-logs-close-icon"
      custom-class="deploy-logs-modal"
      data-testid="deploy-logs-modal"
      :title="t('deployLogs.title')"
      title-testid="deploy-logs-title"
      width="680px"
      @modal-close="close"
    >
      <template #title-suffix>
        <DeployLogsLiveBadge v-if="running" />
      </template>

      <template #custom>
        <DeployLogsLiveHint v-if="live && running" />

        <!-- Until the deploy is read (history: the log is looked up, then read; live: the first answer of the engine) the steps
             and the console are skeletons, not a spinner and not the "no lines" / "preparing" text of the empty console. -->
        <deploy-logs-skeleton v-if="loadingContent" />

        <div
          v-else-if="noLogs"
          class="d-flex flex-column align-center py-12 text-center"
          data-testid="deploy-logs-empty"
        >
          <v-icon
            class="mb-3"
            color="gray"
            icon="$filetext"
            size="32"
          />

          <p class="font-weight-bold heading--text mb-1">
            {{ t('deployLogs.noDeploys') }}
          </p>

          <p class="text-gray-darken-2 mb-0">
            {{ t('deployLogs.noDeploysSubtitle') }}
          </p>
        </div>

        <deploy-logs-viewer
          v-else
          :current-stage="currentStage"
          :error="error"
          :lines="lines"
          :live="liveMode"
          :source="source"
          :stages="stages"
          :status="status"
          :warning="warning"
        />
      </template>

      <template #actions>
        <DeployLogsActions
          v-model:confirming="confirmingCancel"
          :cancelling="cancelling"
          :download-log-id="downloadLogId"
          :downloading="downloading"
          :running="live && running"
          @cancel-deploy="emit('cancel-deploy')"
          @close="close"
          @download="emit('download')"
        />
      </template>
    </BasicModal>
  </AppDialog>
</template>

<script lang="ts" setup>
  import type { DeployLogLine } from './deploy-log.types'
  import type { DeploySource, DeployStage } from './deploy-steps'
  // On the kit `DeployLogsViewer`. Props only: the data
  // layer of the viewer (polling, websocket push, history load, cancel, download) stays with the screen that opens the modal,
  // which feeds the viewer state in and acts on `cancel-deploy` / `download`.
  import { useTranslation } from 'i18next-vue'
  import { computed, watch } from 'vue'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'
  import DeployLogsActions from './DeployLogsActions.vue'
  import DeployLogsLiveBadge from './DeployLogsLiveBadge.vue'
  import DeployLogsLiveHint from './DeployLogsLiveHint.vue'
  import DeployLogsSkeleton from './DeployLogsSkeleton.vue'
  import DeployLogsViewer from './DeployLogsViewer.vue'

  const props = withDefaults(defineProps<{
    isOpen: boolean
    // follow the running deploy
    live?: boolean
    logId?: number | string | null
    // the instance has no deploy to show
    noLogs?: boolean
    // viewer state, from `useDeployLogs`
    stages?: DeployStage[]
    currentStage?: string | null
    status?: string
    /** The project's source (`source.type`): a files project's `cloning` stage unpacks the archive, not a repository. */
    source?: DeploySource | null
    lines?: DeployLogLine[]
    error?: string | null
    /** What the Engine reported for a deploy it finished with warnings (`useDeployLogs` `warning`). */
    warning?: string | null
    // Live mode (`live && !logId`)
    liveMode?: boolean
    // Running (live mode and status `running`)
    running?: boolean
    downloadLogId?: number | string | null
    cancelling?: boolean
    downloading?: boolean
    // the history log is being read (`useDeployLogs` `contentLoading`)
    contentLoading?: boolean
  }>(), {
    live: false,
    logId: null,
    noLogs: false,
    stages: () => [],
    currentStage: null,
    status: 'running',
    source: null,
    lines: () => [],
    error: null,
    warning: null,
    liveMode: false,
    running: false,
    downloadLogId: null,
    cancelling: false,
    downloading: false,
    contentLoading: false,
  })

  const emit = defineEmits<{
    'close': []
    'cancel-deploy': []
    'download': []
  }>()

  // The "Cancel deploy" confirmation row; the screen resets it once the cancel succeeded.
  const confirmingCancel = defineModel<boolean>('confirmingCancel', { default: false })

  const { t } = useTranslation()

  // History mode while the log to show is still being looked up.
  const resolving = computed(() => !props.live && !props.logId && !props.noLogs)
  // Live mode: skeletons until the first answer of the engine (`contentLoading` ends with it), then the console with its
  // "preparing" line until the engine sends the first lines (legacy). Lines or stages pushed earlier end the skeleton too.
  const loadingContent = computed(() => {
    if (props.noLogs) {
      return false
    }
    if (!props.live) {
      return resolving.value || props.contentLoading
    }
    return props.contentLoading && props.lines.length === 0 && props.stages.length === 0
  })

  watch(() => props.isOpen, open => {
    if (!open) {
      confirmingCancel.value = false
    }
  })

  function close (): void {
    emit('close')
  }
</script>

<style lang="scss" scoped>
.deploy-logs-modal :deep(.v-card-actions) {
  justify-content: flex-start;
}
</style>
