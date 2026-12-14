<template>
  <div
    class="ai-user-message"
    data-testid="ai-console-user-message"
  >
    <div class="ai-user-message__bubble">
      <div
        v-if="images.length > 0"
        class="ai-user-message__images"
      >
        <button
          v-for="(image, index) in images"
          :key="image"
          :aria-label="t('heading.aiConsole.thread.openImage')"
          class="ai-user-message__thumb"
          type="button"
          @click="emit('open-image', image)"
        >
          <img
            :alt="t('heading.aiConsole.thread.attachment', { index: index + 1 })"
            loading="lazy"
            :src="image"
          >
        </button>
      </div>

      <p
        v-if="content"
        class="ai-user-message__text"
      >
        {{ content }}
      </p>
    </div>
  </div>
</template>

<script lang="ts" setup>
  // A message of the user: a muted bubble on the right, the text as typed (line breaks kept) and the attached images.
  import { useTranslation } from 'i18next-vue'

  defineProps<{
    content: string
    images: string[]
  }>()

  const emit = defineEmits<{ 'open-image': [url: string] }>()

  const { t } = useTranslation()
</script>

<style lang="scss" scoped>
.ai-user-message {
  display: flex;
  justify-content: flex-end;
  margin: 24px 0;
}

.ai-user-message__bubble {
  max-width: min(80%, 620px);
  padding: 10px 16px;
  border-radius: 18px;
  background: var(--v-ai-console-bubble-bg);
}

.ai-user-message__text {
  margin: 0;
  color: var(--v-text-darken1);
  font-size: 16px;
  line-height: 1.6;
  white-space: pre-wrap;
  overflow-wrap: anywhere;
}

.ai-user-message__images {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: 6px;
  margin: 4px -8px 8px 0;
}

.ai-user-message__images:last-child {
  margin-bottom: 4px;
}

.ai-user-message__thumb {
  display: block;
  padding: 0;
  border-radius: 12px;
  overflow: hidden;
  cursor: zoom-in;
  transition: opacity 0.15s ease;

  img {
    display: block;
    width: 112px;
    height: 84px;
    object-fit: cover;
  }

  &:hover {
    opacity: 0.9;
  }

  &:focus-visible {
    outline: 2px solid var(--v-primary-base);
    outline-offset: 2px;
  }
}

@media (max-width: 575px) {
  .ai-user-message__bubble {
    max-width: 88%;
  }

  .ai-user-message__text {
    font-size: 15px;
  }
}
</style>
