<template>
  <div class="w-100 top-bar">
    <TopBarSubinstanceBar
      :fetching="fetching"
      :instance="instance"
      @action-button-cancel-staging="emit('action-button-cancel-staging', $event)"
      @action-button-retry-staging="emit('action-button-retry-staging', $event)"
      @action-button-staging="emit('action-button-staging', $event)"
    />

    <template v-if="!fetching && instance">
      <div class="px-6">
        <v-container
          class="top-bar__container px-0"
          :class="{
            'mt-8': !lgAndDown,
            'mt-6': lg,
            'mt-4': mdAndDown,
          }"
        >
          <v-row
            class="justify-space-between mx-0 mb-6 align-start"
            :class="mdAndDown ? 'flex-column' : 'flex-nowrap'"
          >
            <TopBarTitle
              :fetching="fetching"
              :instance="instance"
              @dns-propagation-in-progress="isDnsPropagationInProgress = true"
              @instance-published="emit('instance-published', $event)"
            />

            <div
              class="top-bar-title__box d-flex justify-start justify-lg-end align-center"
              :class="smAndDown ? 'flex-wrap' : ''"
            >
              <div
                v-if="smAndDown"
                class="d-flex mt-4"
              >
                <div
                  v-if="instance.sharedAccess?.length"
                  class="align-self-center mr-6 cursor-pointer"
                  data-testid="top-bar-shares"
                  @click="emit('action-button-share', instance)"
                >
                  <SharesLabelBig :instance="instance" />
                </div>
              </div>

              <!-- `flex-wrap`: the row of seven icon buttons is wider than a narrow window (and than the space left of the title below
                   1200px); wrapped, it takes a second line instead of reaching past the page. -->
              <div
                class="d-flex justify-start justify-lg-end align-center flex-wrap"
                :class="mdAndDown ? 'mt-4' : ''"
              >
                <!-- Layout A (Collaborate on): the shares of the project, then Collaborate; Share moves into the "more" menu. -->
                <template v-if="collaborateLayout">
                  <div
                    v-if="!smAndDown && instance.hasManageSharedAccessPrivilege() && instance.sharedAccess?.length"
                    class="align-self-center mr-6 cursor-pointer"
                    data-testid="top-bar-shares-inline"
                    @click="emit('action-button-share', instance)"
                  >
                    <SharesLabelBig :instance="instance" />
                  </div>

                  <BaseIconButton
                    v-if="instance.hasCollaborationPrivilege()"
                    class="top-bar__btn"
                    color-darken
                    data-testid="top-bar-collaborate"
                    :disabled="!instance.isActive"
                    icon="$collaborate"
                    :text="t('button.collaborate')"
                    @click="collaboration.open(instance.id)"
                  />
                </template>

                <BaseIconButton
                  v-if="!collaborateLayout && instance.hasManageSharedAccessPrivilege()"
                  class="top-bar__btn"
                  color="info"
                  data-testid="top-bar-share"
                  icon="$shareIcon"
                  :small="smAndDown"
                  :text="t('button.share')"
                  @click="emit('action-button-share', instance)"
                />

                <!-- Community: no sharing, so a Pro teaser stands where Share would be. -->
                <div
                  v-if="shareLocked"
                  class="top-bar__locked"
                >
                  <BaseIconButton
                    :aria-label="t('proFeature.projectSharing.lockedLabel', { defaultValue: 'Share, Pro Feature' })"
                    class="top-bar__btn"
                    color="info"
                    data-testid="top-bar-share-locked"
                    icon="$shareIcon"
                    :small="smAndDown"
                    :text="t('button.share')"
                    @click="emitAppEvent('pro-feature-open', 'project-sharing')"
                  />

                  <!-- Hidden from screen readers: the button label already says "Pro feature". -->
                  <ProBadge
                    aria-hidden="true"
                    class="top-bar__locked-badge"
                  />
                </div>

                <BaseIconButton
                  v-if="offered.open_project"
                  data-testid="top-bar-open-project"
                  :disabled="!instance.isActive"
                  icon="$externallink"
                  :text="t('button.openProject')"
                  @click="emit('action-button-open-project', instance)"
                />

                <BaseIconButton
                  v-if="showPreviewSiteButton"
                  data-testid="top-bar-preview"
                  :disabled="!instance.isActive"
                  icon="$previewDetails"
                  :text="t('button.preview')"
                  @click="emit('action-button-preview', instance)"
                />

                <BaseIconButton
                  v-if="!collaborateLayout && showAdminArea"
                  class="top-bar__btn"
                  :class="smAndDown ? 'ml-3' : ''"
                  color="info"
                  data-testid="top-bar-admin-area"
                  :disabled="!instance.isActive"
                  :icon="adminSso.icon"
                  :loading="loginLoading"
                  :small="smAndDown"
                  :text="t(adminSso.labelKey)"
                  @click="openAdminArea"
                />

                <template
                  v-if="instance.subinstanceLabel !== 'staging' && instance.hasCreateStagingPrivilege() && !instance.hasStaging()"
                >
                  <v-tooltip
                    :disabled="instance.subInstances.length < 2"
                    location="bottom"
                    :open-delay="150"
                    transition="custom-tooltip"
                  >
                    <template #activator="{ props: activatorProps }">
                      <div v-bind="activatorProps">
                        <BaseIconButton
                          class="top-bar__btn"
                          :class="smAndDown ? 'ml-3' : ''"
                          data-testid="top-bar-staging"
                          :disabled="instance.subInstances.length >= 2 || !instance.isActive"
                          icon="$wrench"
                          :small="smAndDown"
                          :text="t('button.staging')"
                          @click="emit('action-button-staging', instance)"
                        />
                      </div>
                    </template>

                    <span>
                      {{ t('tooltip.topBar.staging.create.inProgress') }}
                    </span>
                  </v-tooltip>
                </template>

                <BaseIconButton
                  v-else-if="instance.subinstanceLabel !== 'staging' && instance.hasPushToStagingPrivilege() && instance.hasActiveStaging()"
                  class="primary-btn top-bar__btn"
                  data-testid="top-bar-push-to-staging"
                  :disabled="!instance.isActive"
                  icon="$copy"
                  :loading="pushLoading || instance.hasActionInProgress()"
                  :text="t('button.pushToStaging')"
                  @click="emit('action-button-push-to-staging', instance)"
                />

                <BaseIconButton
                  v-else-if="instance.subinstanceLabel === 'staging' && instance.hasPushToLivePrivilege()"
                  class="primary-btn top-bar__btn"
                  data-testid="top-bar-push-to-live"
                  :disabled="!instance.isActive"
                  icon="$send"
                  :loading="pushLoading || instance.hasActionInProgress()"
                  :text="t('button.pushToLive')"
                  @click="emit('action-button-push-to-live', instance)"
                />

                <BaseIconButton
                  v-if="!collaborateLayout && showCopy"
                  class="top-bar__btn"
                  data-testid="top-bar-copy"
                  :disabled="!instance.isActive"
                  icon="$copy"
                  :small="lgAndDown"
                  :text="t('button.copy')"
                  @click="emit('action-button-copy', instance)"
                />

                <template v-if="!collaborateLayout && updateAvailable">
                  <BaseIconButton
                    v-if="instance.hasWordPressUpdatePrivilege()"
                    class="top-bar__btn"
                    data-testid="top-bar-update"
                    :disabled="!instance.isActive"
                    icon="$update"
                    :loading="instance.hasUpdateInProgress()"
                    :small="lgAndDown"
                    :text="t('button.update')"
                    @click="emit('action-button-update', instance)"
                  />
                </template>

                <template v-else-if="!collaborateLayout">
                  <v-tooltip
                    v-if="instance.hasWordPressUpdatePrivilege()"
                    location="bottom"
                    :open-delay="150"
                    transition="custom-tooltip"
                  >
                    <template #activator="{ props: activatorProps }">
                      <div v-bind="activatorProps">
                        <BaseIconButton
                          class="top-bar__btn"
                          data-testid="top-bar-update"
                          :disabled="true"
                          icon="$update"
                          :small="lgAndDown"
                          :text="t('button.update')"
                        />
                      </div>
                    </template>

                    <span>{{ t('tooltip.topBar.update') }}</span>
                  </v-tooltip>
                </template>

                <BaseIconButton
                  v-if="instance.hasClearCachePrivilege()"
                  class="top-bar__btn"
                  :class="lgAndDown ? 'ml-3' : ''"
                  data-testid="top-bar-cache"
                  :disabled="!instance.isActive"
                  icon="$restore"
                  :small="lgAndDown"
                  :text="t('button.cache')"
                  @click="emit('action-button-clearcache', instance)"
                />

                <BaseIconButton
                  v-if="!collaborateLayout && instance.hasDeleteInstancePrivilege()"
                  class="top-bar__btn"
                  color="error"
                  data-testid="top-bar-delete"
                  icon="$xcircle"
                  :text="deleteButtonText(instance, t)"
                  @click="emit('action-button-delete', instance)"
                />

                <!-- Layout A: Share, the admin login, Copy, Update and Delete in the "more" menu. -->
                <v-menu
                  v-if="collaborateLayout && moreMenuHasItems"
                  v-model="moreOpen"
                  content-class="instance-top-dropdown"
                  :content-props="{ 'data-testid': 'top-bar-more-menu' }"
                  location="bottom end"
                  :max-width="290"
                  :min-width="220"
                  :offset="16"
                  :transition="false"
                >
                  <template #activator="{ props: activatorProps }">
                    <AppButton
                      v-bind="activatorProps"
                      :aria-label="t('button.more')"
                      class="instance-item__more-button"
                      data-testid="top-bar-more"
                      kind="icon"
                    >
                      <v-icon icon="$morehorizontal" />
                    </AppButton>
                  </template>

                  <v-list class="v-list--small">
                    <v-list-item
                      v-if="instance.hasManageSharedAccessPrivilege()"
                      class="text-info"
                      data-testid="top-bar-more-share"
                      @click="fromMenu('action-button-share')"
                    >
                      <v-icon
                        class="mr-4"
                        icon="$shareIcon"
                        size="20"
                      />

                      <v-list-item-title>{{ t('button.share') }}</v-list-item-title>
                    </v-list-item>

                    <!-- Community with Atarim on: Share is a Pro teaser in the menu, as in the normal top bar. -->
                    <v-list-item
                      v-if="shareLockedInMenu"
                      :aria-label="t('proFeature.projectSharing.lockedLabel', { defaultValue: 'Share, Pro Feature' })"
                      class="text-info"
                      data-testid="top-bar-more-share-locked"
                      @click="lockedShareFromMenu"
                    >
                      <v-icon
                        class="mr-4"
                        icon="$shareIcon"
                        size="20"
                      />

                      <v-list-item-title>{{ t('button.share') }}</v-list-item-title>

                      <template #append>
                        <ProBadge aria-hidden="true" />
                      </template>
                    </v-list-item>

                    <v-list-item
                      v-if="showAdminArea"
                      class="text-info"
                      data-testid="top-bar-more-admin-area"
                      :disabled="!instance.isActive || loginLoading"
                      @click="adminAreaFromMenu"
                    >
                      <v-icon
                        class="mr-4"
                        :icon="adminSso.icon"
                        size="20"
                      />

                      <v-list-item-title>{{ t(adminSso.labelKey) }}</v-list-item-title>
                    </v-list-item>

                    <v-list-item
                      v-if="showCopy"
                      class="text-primary"
                      data-testid="top-bar-more-copy"
                      :disabled="!instance.isActive"
                      @click="fromMenu('action-button-copy')"
                    >
                      <v-icon
                        class="mr-4"
                        icon="$copy"
                        size="20"
                      />

                      <v-list-item-title>{{ t('button.copy') }}</v-list-item-title>
                    </v-list-item>

                    <v-tooltip
                      v-if="instance.hasWordPressUpdatePrivilege()"
                      :disabled="updateAvailable"
                      location="bottom"
                      :open-delay="150"
                      transition="custom-tooltip"
                    >
                      <template #activator="{ props: activatorProps }">
                        <div v-bind="activatorProps">
                          <v-list-item
                            class="text-primary"
                            data-testid="top-bar-more-update"
                            :disabled="!updateAvailable || !instance.isActive || instance.hasUpdateInProgress()"
                            @click="fromMenu('action-button-update')"
                          >
                            <v-icon
                              class="mr-4"
                              icon="$update"
                              size="20"
                            />

                            <v-list-item-title>{{ t('button.update') }}</v-list-item-title>
                          </v-list-item>
                        </div>
                      </template>

                      <span>{{ t('tooltip.topBar.update') }}</span>
                    </v-tooltip>

                    <template v-if="instance.hasDeleteInstancePrivilege()">
                      <v-divider />

                      <v-list-item
                        class="text-error"
                        data-testid="top-bar-more-delete"
                        @click="fromMenu('action-button-delete')"
                      >
                        <v-icon
                          class="mr-4"
                          icon="$xcircle"
                          size="20"
                        />

                        <v-list-item-title>{{ deleteButtonText(instance, t) }}</v-list-item-title>
                      </v-list-item>
                    </template>
                  </v-list>
                </v-menu>
              </div>
            </div>
          </v-row>

          <InstanceTopBarTabs
            v-if="instance.isActive"
            :instance="instance"
          />
        </v-container>
      </div>
    </template>

    <template v-else>
      <TopBarSkeleton />
    </template>
  </div>
</template>

<script lang="ts" setup>
  // Two layouts, as legacy. Layout B (Collaborate off) lists every button. Layout A (`home.app.integrations.atarim_enabled`) adds
  // Collaborate, which opens the project's Atarim link in a new tab, and the shares label, and moves Share, the admin login, Copy,
  // Update and Delete into a "more" menu; Preview, staging, push and Clear cache stay in the row.
  // Each button emits `action-button-*` to the frame, and the frame wires them. The SetYourDomain modal (trigger, dialog, DNS check) is in
  // TopBarTitle; its `instance-published` comes up through here to the frame.
  // Admin Area (`showAdminAreaButton`, `supports_admin_sso`) replaces WP Admin and Log In. Its label
  // is "WP Admin" for a WordPress project and "Admin Area" for a custom app.
  import type { InstanceResource, RawInstance } from '@/entities/project/instance-resource'
  import { useTranslation } from 'i18next-vue'
  import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
  import { useDisplay } from 'vuetify'
  import { adminSsoButton, canShowAdminArea, canShowCopy, hasWordPressUpdate, PUSH_LEAVE_MESSAGE } from '@/views/projects/project/instance-frame-actions'
  import { deleteButtonText } from '@/entities/project/instance-row-actions'
  import { isPanelAlphaOnlineHost } from '@/entities/project/open-project'
  import { isWordpressProject } from '@/entities/project/project-type'
  import SharesLabelBig from '@/entities/project/ui/SharesLabelBig.vue'
  import { useCollaborationLink } from '@/entities/project/use-collaboration-link'
  import { emit as emitAppEvent } from '@/shared/events/app-events'
  import { showUpgrade } from '@/shared/session/home-access'
  import { useSessionStore } from '@/shared/session/session.store'
  import { useCapabilities } from '@/shared/session/use-capabilities'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import BaseIconButton from '@/shared/ui/buttons/BaseIconButton.vue'
  import ProBadge from '@/shared/ui/pro-badge/ProBadge.vue'
  import { canShowPreviewSite } from './dns-propagation'
  import InstanceTopBarTabs from './InstanceTopBarTabs.vue'
  import TopBarSkeleton from './TopBarSkeleton.vue'
  import TopBarSubinstanceBar from './TopBarSubinstanceBar.vue'
  import TopBarTitle from './TopBarTitle.vue'

  const props = withDefaults(defineProps<{
    instance: InstanceResource | null
    fetching: boolean
    /** A push diff is loading, to live or to staging (the button spins, the page warns before it is left). */
    pushLoading?: boolean
    /** Admin Area waits for the users (`checkingWpLogin` / `checkingAppLogin`). */
    loginLoading?: boolean
  }>(), {
    pushLoading: false,
    loginLoading: false,
  })

  const emit = defineEmits<{
    'action-button-share': [instance: InstanceResource]
    'action-button-wplogin': [instance: InstanceResource]
    'action-button-applogin': [instance: InstanceResource]
    'action-button-open-project': [instance: InstanceResource]
    'action-button-preview': [instance: InstanceResource]
    'action-button-staging': [instance: InstanceResource]
    'action-button-retry-staging': [staging: InstanceResource]
    'action-button-cancel-staging': [staging: InstanceResource]
    'action-button-push-to-live': [instance: InstanceResource]
    'action-button-push-to-staging': [instance: InstanceResource]
    'action-button-copy': [instance: InstanceResource]
    'action-button-update': [instance: InstanceResource]
    'action-button-clearcache': [instance: InstanceResource]
    'action-button-delete': [instance: InstanceResource]
    'instance-published': [instance: RawInstance]
  }>()

  const { t } = useTranslation()
  const { lg, lgAndDown, mdAndDown, smAndDown } = useDisplay()
  const session = useSessionStore()

  const offered = useCapabilities()

  const isWordpress = computed(() => isWordpressProject(props.instance?.type))

  const adminSso = computed(() => adminSsoButton(isWordpress.value))

  // `openWPLoginModal` (WordPress) / `openAppLoginModal` (custom): the frame wires both to the SSO dialogs.
  function openAdminArea (): void {
    if (!props.instance) {
      return
    }
    if (isWordpress.value) {
      emit('action-button-wplogin', props.instance)
    } else {
      emit('action-button-applogin', props.instance)
    }
  }

  const showAdminArea = computed(() => props.instance !== null && props.instance !== undefined && canShowAdminArea({
    supportsAdminSso: props.instance.supports_admin_sso,
    isWordpress: isWordpress.value,
    hasCreateSsoLinkPrivilege: props.instance.hasCreateSsoLinkPrivilege(),
    hasManageUsersPrivilege: props.instance.hasManageGeneralUsersPrivilege(),
  }))

  // Copy in every edition where the plan allows it and the user may (old `InstanceTopBar.vue:745-746` of the multi-server app,
  // `:775-789` of app-lite); the Community panel's payload says `copy_instance_allowed: false`.
  const showCopy = computed(() => canShowCopy({
    lgAndDown: lgAndDown.value,
    planSettings: props.instance?.plan_settings,
    hasPrivilege: props.instance?.hasCopyInstancePrivilege() ?? false,
  }))

  /** Set by the DNS check of the SetYourDomain modal (in the title), never reset. */
  const isDnsPropagationInProgress = ref(false)

  const showPreviewSiteButton = computed(() => canShowPreviewSite({
    previewOffered: offered.value.preview,
    hasPrivilege: props.instance?.hasPreviewInstancePrivilege() ?? false,
    providerEnabled: Boolean(session.home?.app?.integrations?.preview_site_provider_enabled),
    dnsPropagationInProgress: isDnsPropagationInProgress.value,
    panelAlphaOnline: isPanelAlphaOnlineHost(props.instance?.url || props.instance?.domain),
  }))

  const updateAvailable = computed(() => hasWordPressUpdate(props.instance?.status))

  const collaboration = useCollaborationLink()
  const collaborateLayout = computed(() => session.home?.app?.integrations?.atarim_enabled === true)
  // Community has no `general.manage_shared_access`: its Share is a Pro teaser (not in layout A, where Share lives in the "more" menu).
  const shareLocked = computed(() => Boolean(props.instance) && !collaborateLayout.value
    && !props.instance!.hasManageSharedAccessPrivilege() && showUpgrade(session.home))

  // Layout A: the same teaser as `shareLocked`, inside the "more" menu.
  const shareLockedInMenu = computed(() => Boolean(props.instance)
    && !props.instance!.hasManageSharedAccessPrivilege() && showUpgrade(session.home))

  /** The "more" menu of layout A, open while the user picks an action; it closes before the action opens its dialog. */
  const moreOpen = ref(false)
  const moreMenuHasItems = computed(() => {
    const instance = props.instance
    return Boolean(instance && (instance.hasManageSharedAccessPrivilege() || shareLockedInMenu.value || showAdminArea.value || showCopy.value
      || instance.hasWordPressUpdatePrivilege() || instance.hasDeleteInstancePrivilege()))
  })

  function lockedShareFromMenu (): void {
    moreOpen.value = false
    emitAppEvent('pro-feature-open', 'project-sharing')
  }

  function adminAreaFromMenu (): void {
    moreOpen.value = false
    openAdminArea()
  }

  type MenuEvent = 'action-button-share' | 'action-button-copy' | 'action-button-update' | 'action-button-delete'

  function fromMenu (event: MenuEvent): void {
    moreOpen.value = false
    if (!props.instance) {
      return
    }
    // One `emit` per literal keeps the typed overloads.
    switch (event) {
      case 'action-button-share': {
        emit('action-button-share', props.instance)
        break
      }
      case 'action-button-copy': {
        emit('action-button-copy', props.instance)
        break
      }
      case 'action-button-update': {
        emit('action-button-update', props.instance)
        break
      }
      default: {
        emit('action-button-delete', props.instance)
      }
    }
  }

  // Leaving while a push to live loads asks first.
  function onBeforeUnload (event: BeforeUnloadEvent): string | undefined {
    if (!props.pushLoading) {
      return undefined
    }
    event.preventDefault()
    event.returnValue = PUSH_LEAVE_MESSAGE
    return PUSH_LEAVE_MESSAGE
  }

  onMounted(() => window.addEventListener('beforeunload', onBeforeUnload))
  onBeforeUnmount(() => window.removeEventListener('beforeunload', onBeforeUnload))
</script>

<style lang="scss" scoped>
// Legacy V2 `.container` has 12px on top and `.row` a -16px top margin; V4 has 16px and none.
.top-bar__container {
  padding-top: 12px;
  padding-bottom: 12px;

  > .v-row:not(.top-bar__tabs) {
    margin-top: -16px;
    // V4 `.v-row` is a flex container with a 24px `gap`; V2 `.row` had none, so the stacked mobile title and actions sat 24px apart.
    gap: 0;
  }
}

.v-btn--vertical {
  padding-right: 12px;
}

.top-bar__locked {
  display: inline-flex;
  position: relative;
}

.top-bar__locked-badge {
  pointer-events: none;
  position: absolute;
  top: -4px;
  left: calc(50% + 10px);
}
</style>
