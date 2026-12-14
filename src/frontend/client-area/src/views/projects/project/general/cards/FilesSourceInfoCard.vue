<template>
  <SourceInfoCardShell :chip="chip">
    <SourceInfoRow
      :label="t('heading.instance.siteDetails.source.files')"
      :loading="sourceLoading"
      :title="filesLabel"
    >
      <span>{{ filesLabel }}</span>

      <template v-if="deployedAt">
        {{ ', ' }}<SourceDeployTime :at="deployedAt" />
      </template>

      <template v-else-if="view.deploy.waitingForFiles">
        {{ ', ' + t('heading.instance.siteDetails.source.waitingForFilesHint') }}
      </template>
    </SourceInfoRow>

    <SourceInfoRow
      :empty="t('heading.instance.siteDetails.source.database.notCreated')"
      :label="t('heading.instance.siteDetails.source.database')"
      :loading="sourceLoading"
      :title="view.database.label"
      :value="view.database.label"
    >
      <template
        v-if="manageContainers"
        #action
      >
        <AppButton
          kind="secondary"
          size="x-small"
          :to="containersPath(route.path, instance.id)"
        >
          {{ t('button.manage') }}
        </AppButton>
      </template>
    </SourceInfoRow>

    <template
      v-if="instance.hasRedeployPrivilege()"
      #actions
    >
      <AppButton
        block
        class="font-weight-bold"
        kind="primary"
        @click="emit('action-upload-version', instance)"
      >
        <v-icon icon="$installIcon" />
        <span>{{ t('button.uploadNewVersion') }}</span>
      </AppButton>
    </template>
  </SourceInfoCardShell>
</template>

<script lang="ts" setup>
  // app-lite only (no app counterpart). Logic in `../source-info.ts`. The upload modal is owned by
  // the General page: the card emits `action-upload-version`.
  // List layout: a status chip in the title, the Files and Database rows, the upload action only with the redeploy privilege.
  import type { InstanceResource } from '@/entities/project/instance-resource'
  import type { ProjectSource } from '@/entities/project/project-source.api'
  import { useTranslation } from 'i18next-vue'
  import { computed, onMounted, ref } from 'vue'
  import { useRoute } from 'vue-router'
  import SourceInfoCardShell from '@/views/projects/project/general/cards/SourceInfoCardShell.vue'
  import { canManageContainers, containersPath, filesSourceChip, sourceCardView } from '@/views/projects/project/general/source-info'
  import SourceDeployTime from '@/views/projects/project/general/ui/SourceDeployTime.vue'
  import SourceInfoRow from '@/views/projects/project/general/ui/SourceInfoRow.vue'
  import { getProjectSource } from '@/entities/project/project-source.api'
  import { useAppEvent } from '@/shared/events/app-events'
  import { projectHostingSections } from '@/shared/session/home-access'
  import { useSessionStore } from '@/shared/session/session.store'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'

  const props = defineProps<{
    instance: InstanceResource
  }>()

  const emit = defineEmits<{
    'action-upload-version': [instance: InstanceResource]
  }>()

  const { t } = useTranslation()
  const route = useRoute()
  const session = useSessionStore()

  // `GET /instances/{id}/source` (memo 30 s, shared with the Git card and the modals); the payload is the fallback.
  const source = ref<ProjectSource | null>(null)
  const sourceLoading = ref(false)
  let sourceRequest = 0
  const view = computed(() => sourceCardView(source.value, props.instance))
  const chip = computed(() => {
    const item = filesSourceChip(view.value.deploy)
    return item ? { status: item.status, icon: item.icon, text: t(item.key) } : null
  })
  const filesLabel = computed(() => view.value.stackLabel || t('heading.instance.siteDetails.source.uploaded', { defaultValue: 'Uploaded Archive' }))
  // The time shows only for a deploy that is not running (a running deploy has no finish time to show).
  const deployedAt = computed(() => (view.value.deploy.state === 'running' ? '' : view.value.deploy.at))
  const manageContainers = computed(() => canManageContainers(view.value.database, props.instance, projectHostingSections(session.home)))

  // Only the first load shows the skeleton; a refresh keeps the shown values.
  async function loadSource ({ fresh = false }: { fresh?: boolean } = {}): Promise<void> {
    const request = ++sourceRequest
    sourceLoading.value = source.value === null
    try {
      const data = await getProjectSource(props.instance.id, { fresh })
      if (request === sourceRequest) {
        source.value = data || null
      }
    } catch {
      if (request === sourceRequest) {
        source.value = null
      }
    } finally {
      if (request === sourceRequest) {
        sourceLoading.value = false
      }
    }
  }

  function reloadSource (): Promise<void> {
    return loadSource({ fresh: true })
  }

  useAppEvent('instance-item-changed', item => {
    if (item?.id === props.instance.id) {
      void loadSource({ fresh: true })
    }
  })

  onMounted(() => {
    void loadSource()
  })

  defineExpose({ reloadSource })
</script>
