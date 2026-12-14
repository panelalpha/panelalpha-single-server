<template>
  <page-frame
    :body-testid="serverUsageOnly ? 'hosting-server-usage-only' : undefined"
    highlight-rows
    :sidebar-empty="!showSidebar"
    testid-prefix="hosting"
    :title="t('heading.navbar.tab.myServer')"
  >
    <!-- The sidebar slot stays while the frame body shows, also when the sidebar is empty (no DNS or e-mail page), so the
         routed page is not remounted when the sidebar arrives. -->
    <template
      v-if="showFrameBody"
      #sidebar
    >
      <HostingPagesSidebar
        v-if="showSidebar && hosting.selectedService"
        :active-service="hosting.selectedService"
        :services="hosting.services"
        @update:active-service="changeService"
      />
    </template>

    <template
      v-if="adminServerUrl && route.path === USAGE_PATH"
      #filters
    >
      <AppButton
        class="p-2 font-weight-bold ml-auto"
        data-testid="usage-admin-button"
        :href="adminServerUrl"
        kind="primary"
        rel="noopener noreferrer"
        size="large"
        target="_blank"
      >
        <v-icon
          icon="$externallink"
          size="22"
        />
        {{ ` ${t('button.fullServerManagement')}` }}
      </AppButton>
    </template>

    <template
      v-if="!showFrameBody && hosting.suspendedService"
      #empty
    >
      <NoAvailableHostingView :suspended-service="hosting.suspendedService" />
    </template>

    <!-- One router-view, so Usage shown while GET /services runs is not remounted when the service arrives. Without a
         service (or before the list is in) only Usage renders, which needs no service. -->
    <router-view
      v-if="servicePageRedirect === null && ((hosting.selectedService && !hosting.loadingServices) || ((serverUsageOnly || usageWhileLoading) && route.path === USAGE_PATH))"
      :service="hosting.selectedService ?? undefined"
    />
  </page-frame>
</template>

<script lang="ts" setup>
  import type { HostingService } from './hosting.types'
  import { useTranslation } from 'i18next-vue'
  import { computed, onMounted, watch } from 'vue'
  import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router'
  import { MY_SERVER_PATH, sidebarItems } from '@/entities/hosting-account/hosting-sidebar-items'
  import { adminAreaOffered, hasHostingAccess, hostingPageOffered, hostingPages, hostingServiceSwitcher } from '@/shared/session/home-access'
  import { useSessionStore } from '@/shared/session/session.store'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import PageFrame from '@/shared/ui/page-frame/PageFrame.vue'
  import { hiddenHostingPageRedirect, resolveRequestedService } from './hosting-service'
  import { readSelectedPlanId, useHostingStore } from './hosting.store'
  import HostingPagesSidebar from './HostingPagesSidebar.vue'
  import NoAvailableHostingView from './NoAvailableHostingView.vue'

  const { t } = useTranslation()
  const route = useRoute()
  const router = useRouter()
  const session = useSessionStore()
  const hosting = useHostingStore()

  // What the sidebar and the page redirect read from `/home`: the offered pages (`user.hosting.pages`).
  const sidebarContext = computed(() => ({ pages: hostingPages(session.home) }))

  const USAGE_PATH = MY_SERVER_PATH
  // Usage shows the server, not a service, where the panel offers it: on Community only (`hostingPages`), so on a paid panel none of
  // the Usage cases below applies.
  const usageOffered = computed(() => hostingPageOffered(session.home, 'usage'))
  const serverUsageOnly = computed(() => usageOffered.value && !hosting.loadingServices && !hosting.servicesFailed && !hosting.selectedService && !hosting.suspendedService)
  // Usage needs no service, so it renders (with its own skeletons) while GET /services runs.
  const usageWhileLoading = computed(() => usageOffered.value && hosting.loadingServices && route.path === USAGE_PATH)
  // The frame body with the sidebar: a selected service, or Usage without one (also while GET /services runs).
  const showFrameBody = computed(() => Boolean(hosting.selectedService) || serverUsageOnly.value || usageWhileLoading.value)
  // The sidebar shows only when it lists more than one page (Usage with DNS or e-mail) or carries the service switcher
  // (`user.hosting.service_switcher`), and never while GET /services runs.
  const showSidebar = computed(() => {
    const service = hosting.selectedService
    if (!service || hosting.loadingServices) {
      return false
    }
    return sidebarItems(service, { ...sidebarContext.value, emailRecordsDot: false }).length > 1
      || hostingServiceSwitcher(session.home)
  })
  // The admin button sits in the frame head, on Usage only.
  const adminServerUrl = computed(() => {
    const appUrl = session.home?.admin?.app_url
    return adminAreaOffered(session.home) && appUrl ? `${appUrl}/server` : null
  })
  // Every other page needs a service: without one, the frame lands on Usage.
  watch([serverUsageOnly, () => route.path], ([usageOnly, path]) => {
    if (usageOnly && path !== USAGE_PATH) {
      void router.replace(USAGE_PATH)
    }
  })

  // The switcher changed the service: a page the new service does not offer goes to the first page its menu lists, the rule of a
  // direct visit (`servicePageRedirect`).
  function changeService (service: HostingService): void {
    hosting.changeService(service)
    const target = hiddenHostingPageRedirect(route.path, service, sidebarContext.value)
    if (target !== null) {
      void router.push(target)
    }
  }

  // A page the menu does not offer must not mount on a direct visit: it lists Usage and the server pages the service offers (DNS,
  // e-mail), so any other one goes to its first page. The route gate (`hostingPageEntry`) has already checked that the panel offers
  // the page, and `/hosting/containers` opens by its address wherever it is offered.
  const servicePageRedirect = computed<string | null>(() => {
    const service = hosting.selectedService
    if (!service) {
      return null
    }

    return hiddenHostingPageRedirect(route.path, service, sidebarContext.value)
  })

  watch(servicePageRedirect, target => {
    if (target !== null) {
      void router.replace(target)
    }
  }, { immediate: true })

  /** Reads `?id=` and removes it from the query. */
  function takeQueryServiceId (): string | null {
    const id = route.query.id
    if (!id) {
      return null
    }
    const { id: _removed, ...query } = route.query
    void router.replace({ query })
    return String(id)
  }

  onMounted(() => {
    if (!hasHostingAccess(session.home)) {
      void router.push({ name: 'instances' })
      return
    }

    const state = history.state as { instance?: { service_id?: string | number } } | null
    const fromParams = state?.instance?.service_id ?? null
    const { id, consumeQuery } = resolveRequestedService({
      fromParams,
      fromSession: readSelectedPlanId(),
      fromQuery: typeof route.query.id === 'string' ? route.query.id : null,
    })
    if (consumeQuery) {
      takeQueryServiceId()
    }
    void hosting.loadServices(id)
  })

  onBeforeRouteLeave(() => {
    hosting.clearSelection()
  })
</script>
