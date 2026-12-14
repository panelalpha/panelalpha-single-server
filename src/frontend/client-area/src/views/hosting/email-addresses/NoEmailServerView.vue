<template>
  <!-- An e-mail page opened without an e-mail server to manage (the plan, or the selected service, has none): the reason, not
       another page. No API call: there is nothing to read. -->
  <EmptyState
    data-testid="no-email-server"
    :desc="t('message.emptyTable.noEmailServer.description', { defaultValue: 'Your plan has no email server, so there are no email addresses or forwarders to manage. Contact your provider to add email hosting.' })"
    :title="t('message.emptyTable.noEmailServer.title', { defaultValue: 'No email server' })"
  />
</template>

<script lang="ts" setup>
  import { useTranslation } from 'i18next-vue'
  import EmptyState from '@/shared/ui/empty-state/EmptyState.vue'

  const { t } = useTranslation()
</script>
