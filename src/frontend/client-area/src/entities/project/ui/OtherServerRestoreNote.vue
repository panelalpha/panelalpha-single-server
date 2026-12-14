<template>
  <AppMessage variant="info">
    <span>{{ message }}</span>

    <p class="p-3 mt-2 mb-0">
      {{ t('heading.instance.otherServerRestore.notCarried') }}
      {{ items }}
    </p>
  </AppMessage>
</template>

<script lang="ts" setup>
  // The note of a restore onto another server: the screen's own sentence, then what is not carried.
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import { NOT_CARRIED_KEYS, notCarriedLabelKey } from '@/entities/project/other-server-restore'
  import AppMessage from '@/shared/ui/message/AppMessage.vue'

  defineProps<{
    message: string
  }>()

  const { t } = useTranslation()

  const items = computed(() => NOT_CARRIED_KEYS.map(key => t(notCarriedLabelKey(key))).join(', '))
</script>
