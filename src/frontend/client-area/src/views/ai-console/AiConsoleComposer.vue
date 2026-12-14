<template>
  <div
    ref="root"
    class="ai-composer"
    :class="{ 'ai-composer--dragging': dragging }"
    data-testid="ai-console-composer"
  >
    <div class="ai-composer__box">
      <div
        v-if="files.length > 0"
        class="ai-composer__files"
      >
        <div
          v-for="(file, index) in files"
          :key="previews[index]"
          class="ai-composer__file"
          data-testid="ai-console-composer-image"
        >
          <img
            :alt="file.name"
            :src="previews[index]"
          >

          <button
            :aria-label="t('heading.aiConsole.composer.removeImage', { name: file.name })"
            class="ai-composer__remove"
            type="button"
            @click="removeFile(index)"
          >
            <v-icon
              icon="$close"
              size="12"
            />
          </button>
        </div>
      </div>

      <v-textarea
        v-model="text"
        :aria-label="t('heading.aiConsole.composer.label')"
        auto-grow
        class="ai-composer__input"
        data-testid="ai-console-composer-input"
        density="compact"
        hide-details
        max-rows="8"
        :placeholder="t('heading.aiConsole.composer.placeholder')"
        rows="1"
        variant="plain"
        @keydown="onKeydown"
        @paste="onPaste"
      />

      <div class="ai-composer__bar">
        <AppButton
          :aria-label="t('heading.aiConsole.composer.attach')"
          class="ai-composer__attach"
          data-testid="ai-console-attach"
          :disabled="files.length >= MAX_IMAGES"
          kind="row-action"
          :tooltip="t('heading.aiConsole.composer.attach')"
          @click="fileInput?.click()"
        >
          <v-icon
            icon="$paperclip"
            size="18"
          />
        </AppButton>

        <input
          ref="fileInput"
          :accept="IMAGE_ACCEPT"
          :aria-label="t('heading.aiConsole.composer.attach')"
          class="d-none"
          data-testid="ai-console-file-input"
          multiple
          type="file"
          @change="onFilesPicked"
        >

        <span
          class="ai-composer__hint"
          :class="{ 'ai-composer__hint--error': Boolean(fileError) }"
          data-testid="ai-console-composer-hint"
          role="status"
        >{{ fileError ?? hint ?? '' }}</span>

        <AppButton
          v-if="busy"
          :aria-label="t('button.aiConsole.stop')"
          class="ai-composer__send ai-composer__send--stop"
          data-testid="ai-console-stop"
          icon
          kind="surface"
          :loading="stopping"
          :tooltip="t('button.aiConsole.stop')"
          @click="emit('stop')"
        >
          <v-icon
            icon="$stopSquare"
            size="16"
          />
        </AppButton>

        <AppButton
          v-else
          :aria-label="t('button.aiConsole.send')"
          class="ai-composer__send"
          data-testid="ai-console-send"
          :disabled="!canSend"
          icon
          :kind="canSend || sending ? 'primary' : 'surface'"
          :loading="sending"
          @click="submitNow"
        >
          <v-icon
            icon="$arrowup"
            size="18"
          />
        </AppButton>
      </div>
    </div>

    <p class="ai-composer__keys">
      {{ t('heading.aiConsole.composer.keyHint') }}
    </p>

    <Teleport
      v-if="dropTarget"
      :to="dropTarget"
    >
      <v-fade-transition>
        <div
          v-if="dragging"
          class="ai-composer__drop"
          data-testid="ai-console-drop-overlay"
        >
          <div class="ai-composer__drop-inner">
            <v-icon
              icon="$image"
              size="28"
            />
            {{ t('heading.aiConsole.composer.dropHere') }}
          </div>
        </div>
      </v-fade-transition>
    </Teleport>
  </div>
</template>

<script lang="ts" setup>
  // The composer of the AI Console: Enter sends, Shift+Enter adds a line; images come from the paperclip, a paste or a drop (at most 4,
  // PNG/JPG/GIF/WebP up to 5 MB each). The drop target is the whole conversation column (`dropTarget`, the overlay is teleported
  // there); the composer stays the one owner of the drop. While the conversation works, Send becomes Stop. `/compact` alone summarizes
  // the conversation.
  import { useTranslation } from 'i18next-vue'
  import { computed, onBeforeUnmount, ref, useTemplateRef, watch } from 'vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import { acceptImages, IMAGE_ACCEPT, type ImageRejection, isCompactCommand, MAX_IMAGES } from './ai-console-timeline'

  const props = withDefaults(defineProps<{
    /** Sends the text and the images; resolves `false` when it failed (the text comes back). */
    submit: (text: string, files: File[]) => Promise<boolean>
    busy?: boolean
    sending?: boolean
    stopping?: boolean
    /** Why sending is not possible now (waiting approvals, no model); `null`: it is. */
    blockedReason?: string | null
    /** A conversation is open, so `/compact` has something to summarize. */
    canCompact?: boolean
    /** The element images may be dropped on (the conversation column); `null`: the composer itself. */
    dropTarget?: HTMLElement | null
  }>(), {
    busy: false,
    sending: false,
    stopping: false,
    blockedReason: null,
    canCompact: false,
    dropTarget: null,
  })

  const emit = defineEmits<{
    stop: []
    compact: []
  }>()

  const { t } = useTranslation()

  const text = ref('')
  const files = ref<File[]>([])
  const previews = ref<string[]>([])
  const fileError = ref<string | null>(null)
  const dragging = ref(false)
  let dragDepth = 0
  let errorTimer: ReturnType<typeof setTimeout> | null = null

  const fileInput = useTemplateRef<HTMLInputElement>('fileInput')

  const hint = computed(() => {
    if (props.busy) {
      return t('heading.aiConsole.composer.hint.busy')
    }
    return props.blockedReason
  })

  const canSend = computed(() => !props.busy && !props.sending && props.blockedReason === null && (text.value.trim() !== '' || files.value.length > 0))

  function previewOf (file: File): string {
    try {
      return URL.createObjectURL(file)
    } catch {
      return `file-${file.name}-${file.size}-${Math.random()}`
    }
  }

  function freePreviews (urls: string[]): void {
    for (const url of urls) {
      try {
        URL.revokeObjectURL(url)
      } catch {
        // Nothing to free without object URLs.
      }
    }
  }

  function showError (reason: ImageRejection | null): void {
    if (errorTimer) {
      clearTimeout(errorTimer)
      errorTimer = null
    }
    fileError.value = reason ? t(`heading.aiConsole.composer.error.${reason}`) : null
    if (reason) {
      errorTimer = setTimeout(() => {
        fileError.value = null
      }, 5000)
    }
  }

  function addFiles (incoming: File[]): void {
    if (incoming.length === 0) {
      return
    }
    const { accepted, rejected } = acceptImages(files.value, incoming)
    files.value = [...files.value, ...accepted]
    previews.value = [...previews.value, ...accepted.map(file => previewOf(file))]
    showError(rejected)
  }

  function removeFile (index: number): void {
    freePreviews(previews.value.slice(index, index + 1))
    files.value = files.value.filter((_, position) => position !== index)
    previews.value = previews.value.filter((_, position) => position !== index)
  }

  function onFilesPicked (event: Event): void {
    const input = event.target as HTMLInputElement
    addFiles([...(input.files ?? [])])
    input.value = ''
  }

  function onPaste (event: ClipboardEvent): void {
    const pasted = [...(event.clipboardData?.files ?? [])].filter(file => file.type.startsWith('image/'))
    if (pasted.length > 0) {
      event.preventDefault()
      addFiles(pasted)
    }
  }

  function onDragEnter (event: DragEvent): void {
    if ([...(event.dataTransfer?.types ?? [])].includes('Files')) {
      dragDepth += 1
      dragging.value = true
    }
  }

  function onDragLeave (): void {
    dragDepth = Math.max(0, dragDepth - 1)
    if (dragDepth === 0) {
      dragging.value = false
    }
  }

  function onDrop (event: DragEvent): void {
    event.preventDefault()
    dragDepth = 0
    dragging.value = false
    addFiles([...(event.dataTransfer?.files ?? [])])
  }

  function onDragEnterEvent (event: DragEvent): void {
    event.preventDefault()
    onDragEnter(event)
  }

  function onDragOver (event: DragEvent): void {
    event.preventDefault()
  }

  const dropListeners = [
    ['dragenter', onDragEnterEvent],
    ['dragleave', onDragLeave],
    ['dragover', onDragOver],
    ['drop', onDrop],
  ] as const

  const composerRoot = useTemplateRef<HTMLElement>('root')

  // The drop handlers live on the target the view names (the column), else on the composer.
  watch(() => props.dropTarget ?? composerRoot.value, (target, previous) => {
    for (const [name, listener] of dropListeners) {
      previous?.removeEventListener(name, listener as EventListener)
      target?.addEventListener(name, listener as EventListener)
    }
  }, { immediate: true, flush: 'post' })

  async function submitNow (): Promise<void> {
    if (isCompactCommand(text.value) && files.value.length === 0) {
      if (props.canCompact && !props.busy) {
        text.value = ''
        emit('compact')
      } else {
        fileError.value = props.busy ? t('heading.aiConsole.composer.hint.busy') : t('heading.aiConsole.composer.hint.compactNeedsConversation')
      }
      return
    }
    if (!canSend.value) {
      return
    }
    const sentText = text.value
    const sentFiles = files.value
    const sentPreviews = previews.value
    text.value = ''
    files.value = []
    previews.value = []
    showError(null)
    const ok = await props.submit(sentText, sentFiles)
    if (ok) {
      freePreviews(sentPreviews)
    } else if (text.value === '' && files.value.length === 0) {
      text.value = sentText
      files.value = sentFiles
      previews.value = sentPreviews
    } else {
      freePreviews(sentPreviews)
    }
  }

  function onKeydown (event: KeyboardEvent): void {
    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
      event.preventDefault()
      void submitNow()
    }
  }

  /** Puts a text in the composer (a suggestion of the empty conversation) and sends it. */
  function sendText (value: string): void {
    text.value = value
    void submitNow()
  }

  onBeforeUnmount(() => {
    const target = props.dropTarget ?? composerRoot.value
    for (const [name, listener] of dropListeners) {
      target?.removeEventListener(name, listener as EventListener)
    }
    freePreviews(previews.value)
    if (errorTimer) {
      clearTimeout(errorTimer)
    }
  })

  defineExpose({ sendText })
</script>

<style lang="scss" scoped>
// The shell paints every icon dark (`div:not(.status-indicator) .v-icon`); here an icon takes the colour of its text.
.ai-composer :deep(.v-icon) {
  color: inherit;
}

// At the bottom of the conversation column, as wide as the thread (`--ai-console-column`, set by the page): a rounded card with a soft
// shadow.
.ai-composer {
  position: relative;
  flex-shrink: 0;
  width: 100%;
  max-width: var(--ai-console-column, 960px);
  margin: 0 auto;
  padding: 4px 0 12px;

  // The thread fades out under the composer instead of being cut at its edge.
  &::before {
    content: '';
    position: absolute;
    right: 0;
    bottom: 100%;
    left: 0;
    height: 24px;
    background: linear-gradient(to bottom, transparent, var(--v-body-base));
    pointer-events: none;
  }
}

.ai-composer__box {
  padding: 10px 10px 8px 16px;
  border: 1px solid var(--v-gray-lighten4);
  border-radius: 20px;
  background: var(--v-sheet-surface);
  box-shadow: var(--v-ai-console-composer-shadow);
  transition: border-color 0.15s ease;

  // Typing is the normal state of a chat box: a quiet darker edge, not the primary colour of a form field.
  &:focus-within {
    border-color: var(--v-gray-lighten2);
  }
}

.ai-composer--dragging .ai-composer__box {
  border-style: dashed;
  border-color: var(--v-primary-base);
}

.ai-composer__files {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  padding: 4px 0 8px;
}

.ai-composer__file {
  position: relative;
  width: 64px;
  height: 64px;
  border: 1px solid var(--v-gray-lighten4);
  border-radius: 12px;
  overflow: hidden;

  img {
    width: 100%;
    height: 100%;
    object-fit: cover;
  }
}

.ai-composer__remove {
  position: absolute;
  top: 4px;
  right: 4px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 20px;
  height: 20px;
  border-radius: 50%;
  background: var(--v-text-darken2);
  color: var(--v-body-base);
  opacity: 0.85;
  cursor: pointer;

  &:hover {
    opacity: 1;
  }

  &:focus-visible {
    outline: 2px solid var(--v-primary-base);
    opacity: 1;
  }
}

.ai-composer__input {
  :deep(.v-field__input) {
    padding: 4px 0;
  }

  :deep(textarea) {
    color: var(--v-text-darken1);
    font-size: 16px;
    line-height: 1.5;
    mask-image: none;
  }

  :deep(textarea::placeholder) {
    color: var(--v-gray-darken1);
    opacity: 1;
  }
}

.ai-composer__bar {
  display: flex;
  align-items: center;
  gap: 8px;
  margin-top: 2px;
}

.ai-composer__attach {
  margin-inline-start: -8px;
  color: var(--v-gray-darken1);
}

.ai-composer__hint {
  flex: 1 1 auto;
  min-width: 0;
  overflow: hidden;
  color: var(--v-gray-darken1);
  font-size: 13px;
  text-overflow: ellipsis;
  white-space: nowrap;

  &--error {
    color: var(--v-error-base);
  }
}

.ai-composer__send.v-btn {
  flex-shrink: 0;
  width: 36px;
  height: 36px;
  border-radius: 50%;
}

.ai-composer__send--stop {
  border: 1px solid var(--v-gray-lighten4);
  color: var(--v-text-darken1);
}

.ai-composer__keys {
  margin: 8px 0 0;
  color: var(--v-gray-darken1);
  font-size: 12px;
  line-height: 16px;
  text-align: center;
}

// Teleported onto the conversation column (it is `position: relative`).
.ai-composer__drop {
  position: absolute;
  inset: 0;
  z-index: 5;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 16px;
  background: var(--v-ai-console-overlay-bg);
  pointer-events: none;
}

.ai-composer__drop-inner {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 10px;
  width: 100%;
  height: 100%;
  border: 2px dashed var(--v-primary-base);
  border-radius: 20px;
  color: var(--v-primary-base);
  font-size: 16px;
  font-weight: 700;
}

@media (max-width: 575px) {
  .ai-composer {
    padding: 4px 0 10px;
  }

  .ai-composer__keys {
    display: none;
  }
}
</style>
