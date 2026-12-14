<template>
  <div
    class="ai-files"
    data-testid="ai-console-files"
  >
    <PageTitle
      :title="t('heading.aiConsole.files.title')"
      variant="project"
    />

    <v-container class="pt-0">
      <div
        v-if="loading && files.length === 0"
        class="ai-files__grid"
        data-testid="ai-console-files-loading"
        role="status"
      >
        <span
          v-for="index in 3"
          :key="index"
          class="ai-files__placeholder"
        />
      </div>

      <p
        v-else-if="files.length === 0"
        class="ai-files__empty p-3 gray-text"
        data-testid="ai-console-files-empty"
      >
        {{ t('heading.aiConsole.files.empty') }}
      </p>

      <ul
        v-else
        class="ai-files__grid"
      >
        <li
          v-for="file in files"
          :key="file.name"
          class="ai-files__card"
          :data-testid="`ai-console-file-${file.name}`"
        >
          <button
            :aria-label="t('heading.aiConsole.thread.openImage')"
            class="ai-files__thumb"
            type="button"
            @click="emit('open-image', file.url)"
          >
            <img
              :alt="fileSource(file, translate)"
              loading="lazy"
              :src="file.url"
            >
          </button>

          <div class="ai-files__meta">
            <span
              class="ai-files__source"
              data-testid="ai-console-file-source"
            >{{ fileSource(file, translate) }}</span>

            <span class="ai-files__when p-4 gray-text">{{ file.created_at ? formatDate(file.created_at, { time: true }) : '–' }}</span>
          </div>

          <AppButton
            :aria-label="t('heading.aiConsole.files.download', { name: file.name })"
            class="ai-files__download"
            data-testid="ai-console-file-download"
            :download="file.name"
            :href="file.url"
            kind="field"
            size="small"
          >
            <v-icon
              class="mr-1"
              icon="$download"
              size="16"
            />

            <span class="text--heading p-4 font-weight-bold text-no-wrap">{{ t('button.aiConsole.download') }}</span>
          </AppButton>
        </li>
      </ul>
    </v-container>
  </div>
</template>

<script lang="ts" setup>
  // The Files tab of a conversation: the images the user attached ("Uploaded by you") and the ones its tools answered with (a site
  // preview's screenshot), newest first, each with when it came and a download; a click on one shows it large.
  import type { ConversationFile } from './ai-console.api'
  import { useTranslation } from 'i18next-vue'
  import { useDateFormat } from '@/shared/time/use-date-format'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import PageTitle from '@/shared/ui/title-row/PageTitle.vue'
  import { fileSource } from './ai-console-timeline'

  withDefaults(defineProps<{
    files: ConversationFile[]
    loading?: boolean
  }>(), {
    loading: false,
  })

  const emit = defineEmits<{
    'open-image': [url: string]
  }>()

  const { t } = useTranslation()
  const formatDate = useDateFormat()

  function translate (key: string, options?: Record<string, unknown>): string {
    return t(key, options)
  }
</script>

<style lang="scss" scoped>
// The shell paints every icon dark (`div:not(.status-indicator) .v-icon`); here an icon takes the colour of its text.
.ai-files :deep(.v-icon) {
  color: inherit;
}

.ai-files__grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(220px, 1fr));
  gap: 16px;
  margin: 0;
  padding: 0;
  list-style: none;
}

.ai-files__placeholder {
  height: 220px;
  border-radius: 12px;
  background: var(--v-skeleton-base);
}

.ai-files__empty {
  margin: 0;
  padding: 24px;
  border: 1px solid var(--v-gray-lighten4);
  border-radius: 12px;
}

.ai-files__card {
  display: flex;
  flex-direction: column;
  gap: 10px;
  padding: 10px 10px 12px;
  border: 1px solid var(--v-gray-lighten4);
  border-radius: 12px;
  background: var(--v-sheet-surface);
}

.ai-files__thumb {
  display: block;
  overflow: hidden;
  aspect-ratio: 16 / 10;
  border-radius: 8px;
  background: var(--v-gray-lighten5);
  cursor: zoom-in;

  &:focus-visible {
    outline: 2px solid var(--v-primary-base);
  }

  img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: cover;
    object-position: top;
  }
}

.ai-files__meta {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.ai-files__source {
  overflow: hidden;
  color: var(--v-text-darken1);
  font-size: 14px;
  font-weight: 600;
  line-height: 20px;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.ai-files__download {
  align-self: flex-start;
}
</style>
