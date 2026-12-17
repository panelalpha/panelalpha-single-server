<template>
  <div
    v-if="items.length > 0"
    class="failed-plugin-installs"
    :data-testid="`${kind}-failed-installs`"
  >
    <AppMessage
      v-for="item in items"
      :key="item.name"
      class="failed-plugin-installs__item"
      :data-testid="`${kind}-failed-install`"
      role="alert"
      :title="item.title"
      variant="error"
    >
      <p class="mb-0">
        {{ t('message.status.install.failed') }}
      </p>

      <p
        v-if="item.message"
        class="mb-0 mt-1 failed-plugin-installs__reason"
        :data-testid="`${kind}-failed-install-reason`"
      >
        {{ item.message }}
      </p>

      <template #action>
        <AppButton
          :data-testid="`${kind}-failed-install-dismiss`"
          kind="secondary"
          size="small"
          @click="emit('dismiss', item.name)"
        >
          {{ t('button.dismiss') }}
        </AppButton>
      </template>
    </AppMessage>
  </div>
</template>

<script lang="ts" setup>
  // A plugin or theme install that failed and left nothing WordPress lists (`usePluginsPage().failedInstalls`,
  // `useThemesPage().failedInstalls`): which item, that its install failed and the panel's reason. It is no installed item, so it
  // shows above the list instead of as a card or a row.
  import type { FailedPluginInstall } from './use-plugins-page'
  import { useTranslation } from 'i18next-vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import AppMessage from '@/shared/ui/message/AppMessage.vue'

  withDefaults(defineProps<{
    items: FailedPluginInstall[]
    /** The page it is on: the prefix of its test ids. */
    kind?: 'plugin' | 'theme'
  }>(), {
    kind: 'plugin',
  })

  const emit = defineEmits<{
    dismiss: [name: string]
  }>()

  const { t } = useTranslation()
</script>

<style lang="scss" scoped>
.failed-plugin-installs {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.failed-plugin-installs__reason {
  white-space: pre-line;
  overflow-wrap: anywhere;
}
</style>
