<template>
  <pages-sidebar
    :groups="groups"
    list-testid="connect-ai-sidebar"
    tabs-testid="connect-ai-tabs"
    testid-prefix="connect-ai"
    @select="onSelect"
  />
</template>

<script lang="ts" setup>
  import type { Translate } from '@/shared/i18n/translate'
  // "Your tool" and "Manage" are shown as a list from 1200 px, and as one flat tab strip below
  // it. The items have no route: `active` marks the current view and a click emits `select`. The kit pattern `PagesSidebar` renders the
  // list, the tabs and the look.
  import type { PagesSidebarGroup } from '@/shared/ui/sidebar/pages-sidebar'
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import { isToolKey, manageNavItems, startTool, type ViewKey } from '@/entities/mcp/connect-ai-tools'
  import PagesSidebar from '@/shared/ui/sidebar/PagesSidebar.vue'

  const props = defineProps<{ activeView: ViewKey, oneClick: boolean }>()
  const emit = defineEmits<{ select: [key: ViewKey] }>()

  const { t } = useTranslation()

  const translate: Translate = key => t(key)
  const groups = computed<PagesSidebarGroup[]>(() => [
    {
      key: 'tools',
      title: t('heading.connectAi.tool.yourTool'),
      // One entry for the tile page; it is active for every tool view.
      items: [{ key: 'claude', title: t('heading.connectAi.tiles.entry', { defaultValue: 'Connect Your AI Tool' }), active: isToolKey(props.activeView) }],
    },
    {
      key: 'manage',
      title: t('heading.connectAi.section.manage'),
      items: manageNavItems(translate).map(item => ({ key: item.key, title: item.label, active: item.key === props.activeView })),
    },
  ])

  // The pattern emits the key of an item it got from `groups`: `claude` is the tile entry, the others are a `ViewKey`.
  function onSelect (key: string): void {
    if (key === 'claude') {
      // Already on a tool view: nothing to do, the tile page is open.
      if (!isToolKey(props.activeView)) emit('select', startTool(props.oneClick))
      return
    }
    emit('select', key as ViewKey)
  }
</script>
