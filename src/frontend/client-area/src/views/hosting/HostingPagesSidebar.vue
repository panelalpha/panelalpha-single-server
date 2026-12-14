<template>
  <pages-sidebar
    class="hosting-sidebar"
    data-testid="hosting-sidebar"
    :groups="groups"
    :tabs-mandatory="hasCurrentTab"
    tabs-testid="hosting-tabs"
    testid-prefix="hosting"
  >
    <template
      v-if="serviceSwitcher"
      #list-before
    >
      <ActiveHostingPlanSelector
        class="mb-6"
        :items="services"
        :model-value="activeService"
        @update:model-value="changeService"
      />
    </template>

    <template
      v-if="serviceSwitcher"
      #tabs-before
    >
      <ActiveHostingPlanSelector
        class="mt-2"
        :items="services"
        :model-value="activeService"
        @update:model-value="changeService"
      />
    </template>
  </pages-sidebar>
</template>

<script lang="ts" setup>
  import type { HostingService } from './hosting.types'
  import type { PagesSidebarGroup, PagesSidebarItem } from '@/shared/ui/sidebar/pages-sidebar'
  // The menu of the My Server frame: Usage, then the DNS and e-mail items. Only the pages the backend offers are listed, and the
  // service switcher shows when `/home` says so (`user.hosting.service_switcher`: a user with several services). The kit pattern
  // `PagesSidebar` renders the list (Manage, then Email), the tabs (the same items in order) and the look.
  import type { SidebarItem } from '@/entities/hosting-account/hosting-sidebar-items'
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import { useRoute } from 'vue-router'
  import { hasTabForPath, sidebarItems } from '@/entities/hosting-account/hosting-sidebar-items'
  import { hostingPages, hostingServiceSwitcher } from '@/shared/session/home-access'
  import { useSessionStore } from '@/shared/session/session.store'
  import PagesSidebar from '@/shared/ui/sidebar/PagesSidebar.vue'
  import ActiveHostingPlanSelector from './ActiveHostingPlanSelector.vue'
  import { useHostingStore } from './hosting.store'

  const props = defineProps<{
    services: HostingService[]
    /** The frame renders the sidebar only with a selected service (Usage without a service has no sidebar). */
    activeService: HostingService
  }>()

  const emit = defineEmits<{
    'update:active-service': [service: HostingService]
  }>()

  const { t } = useTranslation()
  const session = useSessionStore()
  const hosting = useHostingStore()
  const route = useRoute()

  const items = computed<SidebarItem[]>(() => sidebarItems(props.activeService, {
    emailRecordsDot: hosting.showEmailRecordConfiguration && !hosting.isEmailRecordsConfigured,
    pages: hostingPages(session.home),
  }))
  const serviceSwitcher = computed(() => hostingServiceSwitcher(session.home))
  // V4 `mandatory` picks the first tab when none is selected, so it is on only where the route has its own tab.
  const hasCurrentTab = computed(() => hasTabForPath(items.value, route.path))
  // The pattern drops the Email group when it has no items. The Manage items come first in `items`, so the tabs keep their order.
  const groups = computed<PagesSidebarGroup[]>(() => [
    { key: 'manage', title: t('heading.hosting.sidebar.manage.title'), items: items.value.filter(item => item.group !== 'email').map(item => toPagesItem(item)) },
    { key: 'email', title: t('heading.hosting.sidebar.email.title'), items: items.value.filter(item => item.group === 'email').map(item => toPagesItem(item)) },
  ])

  function toPagesItem (item: SidebarItem): PagesSidebarItem {
    return { key: item.key, title: t(item.titleKey), to: item.to, ...(item.showDot ? { dot: 'email' } : {}) }
  }

  function changeService (service: HostingService): void {
    emit('update:active-service', service)
  }
</script>
