<template>
  <div
    class="table-item item--status"
    :class="main ? 'group-start' : ''"
  >
    <div class="item">
      <p
        v-if="item.hasActionInProgress()"
        class="item__value"
      >
        <v-icon
          class="text--gray-lighten1"
          icon="$loader"
          :size="20"
        />
      </p>

      <!-- A failed project or staging copy has no health issues, so the indicator below would show the green check. The failed
           state shows instead, and its hover says why with the actions of the card's failed menu. -->
      <v-menu
        v-else-if="failed"
        :close-on-content-click="false"
        location="bottom"
        :max-width="292"
        open-delay="150"
        open-on-hover
        transition="custom-tooltip"
      >
        <template #activator="{ props: activatorProps }">
          <span
            class="status-indicator-container item__failed"
            data-testid="status-item-failed"
            v-bind="activatorProps"
          >
            <v-icon
              :aria-label="t('message.status.failed')"
              color="error"
              icon="$alerterror"
              size="20"
            />
          </span>
        </template>

        <div class="py-3 px-4 p-sm text-center item__failed-content">
          {{ t(item.staging ? 'message.status.staging.failed' : 'message.status.instanceInstall.failed') }}

          <FailureReasons
            class="mt-2 text-left"
            data-testid="status-item-failure-reasons"
            :reasons="item.statusWarnings"
          />

          <div
            v-if="item.hasInstallFailed()"
            class="d-flex w-100 justify-center mt-2"
          >
            <AppButton
              class="mr-2 px-2"
              kind="primary"
              max-height="24px"
              size="x-small"
              @click="emit('restart-installation', item)"
            >
              <span class="p-5">{{ t('button.try') }}</span>
            </AppButton>

            <AppButton
              class="px-2"
              kind="danger"
              max-height="24px"
              size="x-small"
              @click="emit('cancel-installation', item)"
            >
              <span class="p-5">{{ t('button.installation.cancel') }}</span>
            </AppButton>
          </div>
        </div>
      </v-menu>

      <status-indicator
        v-else
        ref="issueIndicator"
        :instance="item"
        same-size
        show-ok
        :submitting="issueResolve.isSubmitting(item.id)"
        @action="onIssueAction"
        @error="issueResolve.onError"
        @resolve="payload => issueResolve.onResolve(item.id, payload, issueIndicator)"
      />
    </div>
  </div>
</template>

<script lang="ts" setup>
  import type { InstanceResource } from '@/entities/project/instance-resource'
  import type { HydratedIssue } from '@/entities/project/ui/status-issues/issue-registry'
  import type { IssueIndicator } from '@/entities/project/use-issue-resolve'
  import { useTranslation } from 'i18next-vue'
  import { computed, useTemplateRef } from 'vue'
  import { useRouter } from 'vue-router'
  import FailureReasons from '@/entities/project/ui/FailureReasons.vue'
  import StatusIndicator from '@/entities/project/ui/status-issues/StatusIndicator.vue'
  import { useIssueResolve } from '@/entities/project/use-issue-resolve'
  import { preferredSpaBase } from '@/shared/session/preferred-spa-base'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'

  const props = defineProps<{
    item: InstanceResource
    main?: boolean
  }>()

  // Try again and Cancel only emit: the table knows whether the row is the project or its staging copy.
  const emit = defineEmits<{
    'restart-installation': [instance: InstanceResource]
    'cancel-installation': [instance: InstanceResource]
  }>()

  const { t } = useTranslation()
  const router = useRouter()

  // The install or staging copy failed (`async_status`), or the project failed to be made (`display_status`).
  const failed = computed(() => props.item.hasInstallFailed() || props.item.failed)
  // Not `statusIndicator`: a setup binding of that name would shadow the `<status-indicator>` tag.
  const issueIndicator = useTemplateRef<IssueIndicator>('issueIndicator')
  const issueResolve = useIssueResolve()

  /** The kit `StatusIndicator` leaves navigation to the host. */
  function onIssueAction (issue: HydratedIssue): void {
    if (issue.action?.type === 'navigate') {
      void router.push(`${preferredSpaBase()}/${issue.action.to(props.item)}`)
    }
  }
</script>

<style lang="scss" scoped>
.item__failed {
  display: inline-flex;
  cursor: pointer;
}

.item__failed-content {
  white-space: normal;
}
</style>
