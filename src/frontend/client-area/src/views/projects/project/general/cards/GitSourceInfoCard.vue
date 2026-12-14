<template>
  <SourceInfoCardShell :chip="chip">
    <SourceInfoRow
      :label="t('heading.instance.siteDetails.source.repository')"
      :title="repository"
    >
      <span>{{ repositoryLine }}</span>

      <template v-if="deployedAt">
        {{ ', ' }}<SourceDeployTime :at="deployedAt" />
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
      v-if="action"
      #actions
    >
      <AppButton
        v-if="action === 'manage'"
        block
        class="font-weight-bold"
        kind="primary"
        @click="goToGitPage"
      >
        <span>{{ t('button.manageGit') }}</span>
      </AppButton>

      <AppButton
        v-else
        block
        class="font-weight-bold"
        :disabled="openingRedeploy || deployRunning"
        kind="primary"
        :loading="openingRedeploy"
        @click="openRedeploy"
      >
        <v-icon
          icon="$update"
          size="16"
        />

        <span>{{ redeployText }}</span>
      </AppButton>
    </template>
  </SourceInfoCardShell>
</template>

<script lang="ts" setup>
  // app-lite only (no app counterpart). Logic in `../source-info.ts`. The redeploy modal is owned by the
  // General page: the card emits `action-redeploy` and the owner calls `finishRedeploy()` when the modal closes (legacy
  // `await $refs.redeployModal.open()` toggles `openingRedeploy`); `reloadStatus()` reads the status and the source again, without the emit.
  // The source (`GET /instances/{id}/source`, memo 30 s in `project-source.api.ts`) feeds the deploy state, the database and the base values;
  // until the first answer the database row shows a skeleton, a refresh keeps the shown values.
  // List layout: a status chip in the title, the Repository and Database rows, one action.
  import type { InstanceResource } from '@/entities/project/instance-resource'
  import type { ProjectSource } from '@/entities/project/project-source.api'
  import { useTranslation } from 'i18next-vue'
  import { computed, onMounted, ref } from 'vue'
  import { useRoute, useRouter } from 'vue-router'
  import SourceInfoCardShell from '@/views/projects/project/general/cards/SourceInfoCardShell.vue'
  import {
    canManageContainers,
    containersPath,
    gitCardAction,
    gitPageRouteName,
    gitSourceChip,
    initialGitLiveStatus,
    isGitConnected,
    parseCommitsBehind,
    repoName,
    repositoryFullName,
    showBehind,
    sourceBranch,
    sourceCardView,
  } from '@/views/projects/project/general/source-info'
  import SourceDeployTime from '@/views/projects/project/general/ui/SourceDeployTime.vue'
  import SourceInfoRow from '@/views/projects/project/general/ui/SourceInfoRow.vue'
  import { getGitSourceStatus } from '@/views/projects/project/instance.api'
  import { forgetProjectSource, getProjectSource } from '@/entities/project/project-source.api'
  import { useAppEvent } from '@/shared/events/app-events'
  import { projectHostingSections } from '@/shared/session/home-access'
  import { useSessionStore } from '@/shared/session/session.store'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'

  const props = defineProps<{
    instance: InstanceResource
  }>()

  const emit = defineEmits<{
    'action-redeploy': [instance: InstanceResource]
  }>()

  const { t } = useTranslation()
  const route = useRoute()
  const router = useRouter()
  const session = useSessionStore()

  const connected = computed(() => isGitConnected(props.instance.git_repository))
  const repository = computed(() => repositoryFullName(props.instance.git_repository?.repo_url, repoName(props.instance.source)))
  const branch = computed(() => sourceBranch(props.instance.source, props.instance.git_repository))
  const source = ref<ProjectSource | null>(null)
  const sourceLoading = ref(false)
  let sourceRequest = 0
  const view = computed(() => sourceCardView(source.value, props.instance))
  // "owner/name, main": the deploy time follows in the template (it is a tooltip component).
  const repositoryLine = computed(() => [repository.value, branch.value].filter(Boolean).join(', '))
  const deployRunning = computed(() => view.value.deploy.state === 'running')
  // No time while a deploy runs: the last finish says nothing about the running one.
  const deployedAt = computed(() => (deployRunning.value ? '' : view.value.deploy.at))
  const manageContainers = computed(() => canManageContainers(view.value.database, props.instance, projectHostingSections(session.home)))
  const action = computed(() => gitCardAction(connected.value, {
    manageGit: props.instance.hasManageGitPrivilege(),
    redeploy: props.instance.hasRedeployPrivilege(),
  }))

  const status = ref(initialGitLiveStatus(connected.value))
  const chip = computed(() => {
    const item = gitSourceChip(connected.value, view.value.deploy, status.value)
    if (!item) {
      return null
    }
    const text = item.count === undefined
      ? t(item.key)
      : t(item.key, { count: item.count, defaultValue_one: '{{count}} new commit', defaultValue_other: '{{count}} new commits' })
    return { status: item.status, icon: item.icon, text }
  })
  const redeployText = computed(() => (showBehind(status.value)
    ? t('heading.instance.siteDetails.source.deployNew', { defaultValue: 'Deploy New Commits' })
    : t('button.redeploy')))
  const openingRedeploy = ref(false)

  // A request error leaves `commits_behind` unknown (no line), the status is "loaded" either way.
  async function loadGitStatus (): Promise<void> {
    if (!connected.value) {
      return
    }
    status.value = { loading: true, loaded: false, commitsBehind: null }
    let commitsBehind: number | null = null
    try {
      commitsBehind = parseCommitsBehind(await getGitSourceStatus(props.instance.id))
    } catch {
      commitsBehind = null
    }
    status.value = { loading: false, loaded: true, commitsBehind }
  }

  // Only the first load shows the skeleton; a refresh keeps the shown values and drops out of date answers.
  // A failed request falls back to the project payload (`sourceCardView`).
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

  // The live status and the source are read again.
  async function reloadStatus (): Promise<void> {
    await Promise.all([loadGitStatus(), loadSource({ fresh: true })])
  }

  useAppEvent('instance-item-changed', item => {
    if (item?.id === props.instance.id) {
      void loadSource({ fresh: true })
    }
  })

  // The lite route names `ProjectGit` / `Git` are `project-git` / `instance-git` here.
  function goToGitPage (): void {
    const name = gitPageRouteName(route.path) === 'ProjectGit' ? 'project-git' : 'instance-git'
    void router.push({ name, params: { id: props.instance.id } })
  }

  function openRedeploy (): void {
    if (openingRedeploy.value) {
      return
    }
    openingRedeploy.value = true
    emit('action-redeploy', props.instance)
  }

  // Legacy: the modal closed (deployed or not), the next read of `/source` must be a fresh one.
  function finishRedeploy (): void {
    forgetProjectSource(props.instance.id)
    openingRedeploy.value = false
  }

  onMounted(() => {
    void loadGitStatus()
    void loadSource()
  })

  defineExpose({ reloadStatus, finishRedeploy })
</script>
