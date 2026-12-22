<template>
  <div>
    <AdvancedPageLayout :title="t('heading.instance.advanced.developer.title')">
      <InstanceModeCard
        v-if="instance.hasManageDebugModePrivilege()"
        :load-error="debugMode.loadError"
        :loading="debugMode.fetching"
        :saving="debugMode.saving"
        :status="debugMode.status"
        subtitle-key="heading.instance.advanced.developer.debug.subtitle"
        title-key="heading.instance.advanced.developer.debug.title"
        @retry="fetchMode('debug-mode')"
        @toggle="onModeToggle('debug-mode')"
      />

      <InstanceModeCard
        v-if="instance.hasManageMaintenanceModePrivilege()"
        :load-error="maintenanceMode.loadError"
        :loading="maintenanceMode.fetching"
        :saving="maintenanceMode.saving"
        :status="maintenanceMode.status"
        subtitle-key="heading.instance.advanced.developer.maintenance.subtitle"
        title-key="heading.instance.advanced.developer.maintenance.title"
        @retry="fetchMode('maintenance-mode')"
        @toggle="onModeToggle('maintenance-mode')"
      />

      <SsoLoginCard
        v-if="instance.hasControlPanelSsoPrivilege()"
        button-key="button.login.controlPanel"
        :loading="controlPanelLoading"
        subtitle-key="heading.instance.advanced.developer.controlpanel.subtitle"
        title-key="heading.instance.advanced.developer.controlpanel.title"
        @login="onControlPanelLogin"
      />

      <template v-if="phpHosting">
        <PhpVersionCard
          v-if="instance.hasChangePhpVersionPrivilege()"
          :current-version="phpCurrentVersion"
          :loading="phpCurrentVersionLoading"
          :versions-loading="phpVersionsLoading"
          @manage="openPhpVersionModal"
        />

        <v-col
          v-if="instance.hasManagePhpSettingsPrivilege()"
          class="pb-2"
          cols="12"
        >
          <PhpSettingsCard :instance="instance" />
        </v-col>
      </template>

      <SearchReplaceCard
        v-if="showSearchReplace"
        :instance="instance"
      />
    </AdvancedPageLayout>

    <PhpVersionModal
      v-if="phpHosting && instance.hasChangePhpVersionPrivilege()"
      v-model:open="phpVersionModalOpen"
      :current-version="phpCurrentVersion"
      :instance="instance"
      :versions="phpVersions"
      @update:current-version="phpCurrentVersion = $event"
    />
  </div>
</template>

<script lang="ts" setup>
  import type { InstanceMode } from '@/entities/project/instance-modes.api'
  import type { InstanceResource } from '@/entities/project/instance-resource'
  import { useTranslation } from 'i18next-vue'
  import { computed, onMounted, reactive, ref } from 'vue'
  import AdvancedPageLayout from '@/views/projects/project/advanced/ui/AdvancedPageLayout.vue'
  import { clearInstanceModeCache, getInstanceMode, updateInstanceMode } from '@/entities/project/instance-modes.api'
  import { useControlPanelSso } from '@/entities/sso/use-control-panel-sso'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import { useMobileScrollLock } from '@/shared/ui/modal/mobile-scroll-lock'
  import { getPhpVersion, getPhpVersions, type PhpVersion } from './developer-settings.api'
  import InstanceModeCard from './InstanceModeCard.vue'
  import PhpSettingsCard from './PhpSettingsCard.vue'
  import PhpVersionCard from './PhpVersionCard.vue'
  import PhpVersionModal from './PhpVersionModal.vue'
  import SearchReplaceCard from './SearchReplaceCard.vue'
  import SsoLoginCard from './SsoLoginCard.vue'

  const props = defineProps<{
    instance: InstanceResource
  }>()

  const { t } = useTranslation()
  const alerts = useAlertsStore()

  // The API refuses the PHP version and settings of a container (dind) project, whose PHP comes from its own image.
  const phpHosting = computed(() => !props.instance.isContainer)

  // Search and replace is a WordPress tool and needs the config privilege.
  const showSearchReplace = computed(() => (props.instance.type || 'wordpress') === 'wordpress' && props.instance.hasManageConfigPrivilege())

  // One shared composable, the loader is its `loading`.
  const { open: openControlPanel, loading: controlPanelLoading } = useControlPanelSso()

  function onControlPanelLogin (): void {
    void openControlPanel(props.instance.hostingId as number)
  }

  interface ModeState {
    fetching: boolean
    saving: boolean
    status: boolean | null
    loadError: string | null
  }

  const debugMode = reactive<ModeState>({ fetching: true, saving: false, status: null, loadError: null })
  const maintenanceMode = reactive<ModeState>({ fetching: true, saving: false, status: null, loadError: null })

  function stateOf (mode: InstanceMode): ModeState {
    return mode === 'debug-mode' ? debugMode : maintenanceMode
  }

  /** A plain GET with its own skeleton. A failure alerts, keeps `null` and shows the error with Retry in place of the switch. */
  async function fetchMode (mode: InstanceMode): Promise<void> {
    const state = stateOf(mode)
    state.fetching = true
    state.loadError = null
    try {
      state.status = await getInstanceMode(props.instance.id, mode)
    } catch (error) {
      state.loadError = getErrorMessage(error)
      alerts.addAlert({ success: false, errorMessage: state.loadError })
    } finally {
      state.fetching = false
    }
  }

  /** Unlike legacy, the setter gets the new value and the cached mode is cleared. */
  async function saveMode (mode: InstanceMode): Promise<void> {
    const state = stateOf(mode)
    const next = !state.status
    state.saving = true
    try {
      await updateInstanceMode(props.instance.id, mode, next)
      if (mode === 'debug-mode') {
        props.instance.setDebugMode(next)
      } else {
        props.instance.setMaintenanceMode(next)
      }
      clearInstanceModeCache(props.instance.id, mode)
      state.status = next
      alerts.addAlert({ success: true, successMessage: t('notification.instance.settings.update') })
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      state.saving = false
    }
  }

  /** Guard: a click while that mode is saving does nothing, so there is no second PUT. An unknown state does nothing too. */
  function onModeToggle (mode: InstanceMode): void {
    if (stateOf(mode).saving || stateOf(mode).status === null) {
      return
    }
    void saveMode(mode)
  }

  const phpCurrentVersion = ref<PhpVersion | null>(null)
  const phpCurrentVersionLoading = ref(true)
  const phpVersions = ref<PhpVersion[]>([])
  const phpVersionsLoading = ref(false)
  const phpVersionModalOpen = ref(false)

  useMobileScrollLock(phpVersionModalOpen)

  /** A cached GET with its own skeleton. A failure alerts and keeps `null`. */
  async function fetchPhpVersion (): Promise<void> {
    phpCurrentVersionLoading.value = true
    try {
      phpCurrentVersion.value = await getPhpVersion(props.instance.hostingId as number, props.instance.domain ?? '')
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      phpCurrentVersionLoading.value = false
    }
  }

  /** The list loads behind the Manage loader; the modal opens only after it arrives. */
  async function openPhpVersionModal (): Promise<void> {
    phpVersionsLoading.value = true
    try {
      phpVersions.value = await getPhpVersions(props.instance.hostingId as number)
      phpVersionModalOpen.value = true
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      phpVersionsLoading.value = false
    }
  }

  onMounted(() => {
    if (phpHosting.value && props.instance.hasChangePhpVersionPrivilege()) {
      void fetchPhpVersion()
    } else {
      phpCurrentVersionLoading.value = false
    }
    if (props.instance.hasManageDebugModePrivilege()) {
      void fetchMode('debug-mode')
    } else {
      debugMode.fetching = false
    }
    if (props.instance.hasManageMaintenanceModePrivilege()) {
      void fetchMode('maintenance-mode')
    } else {
      maintenanceMode.fetching = false
    }
  })
</script>
