<template>
  <deploy-logs-viewer
    :current-stage="logs.currentStage.value"
    :error="logs.error.value"
    :lines="logs.lines.value"
    live
    :source="source"
    :stages="logs.stages.value"
    :status="logs.status.value"
    :warning="logs.warning.value"
  />
</template>

<script lang="ts" setup>
  import type { DeploySource } from '@/entities/project/ui/deploy/deploy-steps'
  // Data host of the custom deploy progress. It is a child on purpose: `useDeployLogs` registers its lifecycle hooks in setup, so the modal's custom branch mounts and
  // unmounts this host (no polling outlives it). Without an instance id the viewer shows the preparing state.
  import { onBeforeUnmount, watch } from 'vue'
  import DeployLogsViewer from '@/entities/project/ui/deploy/DeployLogsViewer.vue'
  import { useDeployLogs } from '@/entities/project/use-deploy-logs'

  const props = defineProps<{
    instanceId: number | string | null
    /** The modal is open and the deploy is still running. */
    active: boolean
    /** The flow's source: the step names of a files deploy have no repository. */
    source?: DeploySource | null
  }>()

  const emit = defineEmits<{
    terminal: [status: string]
  }>()

  const logs = useDeployLogs({
    instanceId: () => props.instanceId,
    live: () => true,
    logId: () => null,
    active: () => props.active,
    onTerminal: status => emit('terminal', status),
  })

  /** Cancels still waiting for the deploy request to name its project, settled on unmount. */
  const waiting = new Set<() => void>()

  /**
   * Without an instance id the deploy request is still on its way: the cancel waits for the project it names and
   * cancels that deploy. A request that failed (the progress is no longer active) has nothing to cancel.
   */
  function cancel (): Promise<boolean> {
    if (props.instanceId) {
      return logs.cancelDeploy()
    }
    return new Promise(resolve => {
      const settle = (cancelled: Promise<boolean> | boolean): void => {
        stop()
        waiting.delete(done)
        resolve(cancelled)
      }
      const done = (): void => settle(true)
      const stop = watch(() => [props.instanceId, props.active] as const, ([id, active]) => {
        if (id) {
          settle(logs.cancelDeploy())
        } else if (!active) {
          settle(true)
        }
      })
      waiting.add(done)
    })
  }

  onBeforeUnmount(() => {
    for (const done of waiting) {
      done()
    }
  })

  defineExpose({ cancel, readFinal: () => logs.readFinal() })
</script>
