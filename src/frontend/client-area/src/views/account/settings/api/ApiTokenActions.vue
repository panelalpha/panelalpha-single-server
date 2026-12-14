<template>
  <row-actions-menu
    :items="items"
    :label="t('settings.api.tokens.actions', { name: token.name })"
    :menu-testid="`api-token-menu-${tokenKey(token)}`"
    testid="api-token-actions"
    @select="onSelect"
  />
</template>

<script lang="ts" setup>
  import type { RowAction } from '@/shared/ui/data-table/row-actions'
  import type { AccessToken } from '@/entities/api-access/token-api'
  // The actions menu of one token of either kind: change its permissions (active, and only where the Engine lists them), its activity,
  // revoke (active) and delete.
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import { tokenKey } from '@/entities/api-access/token-api'
  import RowActionsMenu from '@/shared/ui/data-table/RowActionsMenu.vue'

  type TokenAction = 'edit' | 'activity' | 'revoke' | 'delete'

  const props = defineProps<{
    token: AccessToken
    active: boolean
    editable: boolean
  }>()

  const emit = defineEmits<{
    edit: []
    activity: []
    revoke: []
    delete: []
  }>()

  const { t } = useTranslation()

  const items = computed<RowAction[]>(() => [
    ...(props.active && props.editable ? [{ id: 'edit', label: t('settings.api.tokens.edit'), icon: '$edit', testid: 'api-token-edit' }] : []),
    { id: 'activity', label: t('settings.api.tokens.activity'), icon: '$list', testid: 'api-token-activity' },
    ...(props.active ? [{ id: 'revoke', label: t('button.connectAi.revoke'), icon: '$restore', testid: 'api-token-revoke' }] : []),
    { id: 'delete', label: t('button.delete'), icon: '$thrash', testid: 'api-token-delete', destructive: true },
  ])

  function onSelect (id: string): void {
    switch (id as TokenAction) {
      case 'edit': {
        emit('edit')
        break
      }
      case 'activity': {
        emit('activity')
        break
      }
      case 'revoke': {
        emit('revoke')
        break
      }
      default: {
        emit('delete')
      }
    }
  }
</script>
