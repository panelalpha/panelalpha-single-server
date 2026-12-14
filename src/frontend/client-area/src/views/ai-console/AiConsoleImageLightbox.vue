<template>
  <ai-console-modal
    v-model="opened"
    icon="$image"
    test-id="ai-console-lightbox"
    :title="t('heading.aiConsole.lightbox.title')"
    width="960"
  >
    <div class="ai-lightbox">
      <img
        v-if="url"
        :alt="t('heading.aiConsole.lightbox.title')"
        class="ai-lightbox__image"
        :src="url"
      >
    </div>
  </ai-console-modal>
</template>

<script lang="ts" setup>
  // An image of the thread (an attachment or a tool screenshot) at full size.
  import { useTranslation } from 'i18next-vue'
  import { ref } from 'vue'
  import AiConsoleModal from './AiConsoleModal.vue'

  const { t } = useTranslation()

  const opened = ref(false)
  const url = ref<string | null>(null)

  function open (image: string): void {
    url.value = image
    opened.value = true
  }

  defineExpose({ open })
</script>

<style lang="scss" scoped>
.ai-lightbox {
  display: flex;
  justify-content: center;
  margin-bottom: 16px;
}

.ai-lightbox__image {
  max-width: 100%;
  max-height: 75vh;
  border-radius: 8px;
  object-fit: contain;
}
</style>
