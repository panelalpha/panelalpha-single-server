<template>
  <api-docs-view />
</template>

<script lang="ts" setup>
  // The REST reference of My Account's API tab: its OpenAPI document of `<panel>/api` and the way back to the tab, in the texts of
  // the panel's own keys (`account_api` `owner`, the Community panel's) or of the user API's, which name no Engine.
  import { provide } from 'vue'
  import { API_BACKEND, COMMUNITY_API_BACKEND } from '@/views/account/settings/api/api-backend'
  import ApiDocsView from '@/views/account/settings/api/docs/ApiDocsView.vue'
  import { accountApi } from '@/shared/session/home-access'
  import { useSessionStore } from '@/shared/session/session.store'
  import { USER_API_BACKEND } from './user-api-backend'

  provide(API_BACKEND, accountApi(useSessionStore().home) === 'owner' ? COMMUNITY_API_BACKEND : USER_API_BACKEND)
</script>
