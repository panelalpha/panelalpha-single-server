<template>
  <OnboardingDialog
    data-testid="onboarding-deploy-zip-modal"
    :model-value="isOpen"
  >
    <OnboardingCard
      v-if="isOpen"
      :close-disabled="loading"
      @close="emit('remove-modal')"
    >
      <v-card-text class="px-8 pt-8">
        <div class="mb-8 d-flex align-start">
          <div class="d-flex flex-column pr-4">
            <span class="modal-eyebrow p-1 mb-2">
              {{ t('heading.onboarding.zipDeploy.eyebrow') }}
            </span>

            <h4 class="mb-2">
              {{ t('heading.onboarding.zipDeploy.title') }}
            </h4>

            <p class="p-2 font-weight-light mb-0 text-gray-darken-1">
              {{ t('heading.onboarding.zipDeploy.subtitle') }}
            </p>
          </div>
        </div>

        <drop-zone
          accept=""
          :add-more-label="isAtSelectionLimit ? undefined : t('heading.onboarding.zipDeploy.dropZone.addMore')"
          data-testid="onboarding-deploy-zip-drop-zone"
          :disabled="isDropZoneDisabled"
          folder-button-testid="onboarding-deploy-zip-folder"
          folder-input-testid="onboarding-deploy-zip-folder-input"
          :folder-label="t('heading.onboarding.zipDeploy.file.selectFolder')"
          :hint="t('heading.onboarding.zipDeploy.dropZone.hint', { size: uploadLimitLabel })"
          input-testid="onboarding-deploy-zip-input"
          :items="dropZoneItems"
          multiple
          :reading="isReadingDrop"
          :remove-disabled="loading"
          :remove-label="t('button.remove')"
          :title="t('heading.onboarding.zipDeploy.dropZone.title')"
          @files="onFiles"
          @remove="removeSelection"
        />

        <div
          v-if="!isAtSelectionLimit"
          class="what-can-upload mt-4"
        >
          <span class="font-weight-bold d-block mb-4">
            {{ t('heading.onboarding.zipDeploy.whatCanIUpload.title') }}
          </span>

          <div
            v-for="hint in uploadHints"
            :key="hint.key"
            class="what-can-upload__row d-flex align-start mb-4"
          >
            <v-icon
              class="mr-3 mt-1"
              color="primary"
              :icon="hint.icon"
              size="24"
            />

            <div>
              <p class="font-weight-bold mb-1">
                {{ t(`heading.onboarding.zipDeploy.whatCanIUpload.${hint.key}.title`) }}
              </p>

              <p class="caption text-gray-darken-1 mb-0">
                {{ t(`heading.onboarding.zipDeploy.whatCanIUpload.${hint.key}.description`, { size: uploadLimitLabel }) }}
              </p>
            </div>
          </div>
        </div>

        <v-scale-transition>
          <AppMessage
            v-if="errorMessage"
            class="mt-5"
            data-testid="onboarding-deploy-zip-error"
            icon="$alertcircle"
            variant="error"
          >
            <b>
              <i18next :translation="t('message.alert.failed')">
                <template #message>
                  <span class="font-weight-medium">{{ errorMessage }}</span>
                </template>
              </i18next>
            </b>
          </AppMessage>
        </v-scale-transition>
      </v-card-text>

      <OnboardingStepFooter
        :back-disabled="loading"
        :back-label="t('button.cancel')"
        :loading="loading"
        :max-steps="4"
        :next-disabled="isContinueDisabled"
        :next-label="t('button.continue')"
        :step="2"
        @back="emit('remove-modal')"
        @next="submit"
      />
    </OnboardingCard>
  </OnboardingDialog>
</template>

<script lang="ts" setup>
  // The selection rules (one archive on its own, or up to five folders and files the deploy packs into one zip; no database dump) and
  // the error keys are in `shared/files/drop-files.ts`, shared with the project list drop zone.
  // The zone (drag and drop, picker, selection list, add-more, look) is the kit `DropZone`; this modal keeps the
  // selections and the error box.
  import type { DropSelection, DropSelectionsResult } from '@/shared/files/drop-files'
  import type { DropZoneItem } from '@/shared/ui/drop-zone/drop-zone'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref, watch } from 'vue'
  import OnboardingDialog from '@/views/onboarding/ui/OnboardingDialog.vue'
  import OnboardingStepFooter from '@/views/onboarding/ui/OnboardingStepFooter.vue'
  import {
    checkSelections,
    DROP_ERROR_KEYS,
    flattenSelections,
    isSingleArchive,
    MAX_FILE_SELECTIONS,
    selectionsFromDataTransfer,
    selectionsFromFileList,
  } from '@/shared/files/drop-files'
  import { uploadMaxBytes, uploadMaxLabel } from '@/shared/files/upload-limit'
  import { useSessionStore } from '@/shared/session/session.store'
  import DropZone from '@/shared/ui/drop-zone/DropZone.vue'
  import AppMessage from '@/shared/ui/message/AppMessage.vue'
  import OnboardingCard from '@/shared/ui/modal/OnboardingCard.vue'

  const props = withDefaults(defineProps<{
    isOpen: boolean
    /** The flow's `submitting`: the controls and the continue button wait for it. */
    loading?: boolean
  }>(), {
    loading: false,
  })

  const emit = defineEmits<{
    'remove-modal': []
    'next': [payload: { uploadItems: File[] }]
  }>()

  interface ZipSelection extends DropSelection {
    id: string
  }

  const { t } = useTranslation()
  const session = useSessionStore()

  // The panel's upload limit (home.app.upload_max_bytes): the zone names it and takes no archive the panel would refuse
  // after the upload.
  const uploadLimitBytes = computed(() => uploadMaxBytes(session.home))
  const uploadLimitLabel = computed(() => uploadMaxLabel(session.home))

  /** What the modal explains: a folder (or files) packed for the deploy, or one archive, with their icons (database dumps are not taken). */
  const uploadHints = [
    { icon: '$folder', key: 'folder' },
    { icon: '$archive', key: 'backup' },
  ] as const

  const selections = ref<ZipSelection[]>([])
  const selectionIdCounter = ref(0)
  const errorMessage = ref<string | null>(null)
  const isReadingDrop = ref(false)

  const hasSelections = computed(() => selections.value.length > 0)
  // An archive is deployed on its own, so it takes the place of every other pick.
  const isAtSelectionLimit = computed(() => selections.value.length >= MAX_FILE_SELECTIONS || isSingleArchive(selections.value))
  const isContinueDisabled = computed(() => props.loading || !hasSelections.value || errorMessage.value !== null)
  const isDropZoneDisabled = computed(() => props.loading || isAtSelectionLimit.value || isReadingDrop.value)
  const dropZoneItems = computed<DropZoneItem[]>(() => selections.value.map(selection => selection.kind === 'directory'
    ? {
      id: selection.id,
      label: translate('heading.onboarding.zipDeploy.selection.folderSummary', { name: selection.label, count: selection.files.length }),
      icon: '$folder',
    }
    : { id: selection.id, label: selection.label, icon: '$filetext' }))

  function translate (key: string, options?: Record<string, unknown>): string {
    return String(t(key, options as never))
  }

  function nextSelectionId (): string {
    selectionIdCounter.value += 1
    return `selection-${selectionIdCounter.value}`
  }

  function appendSelections (added: DropSelection[]): void {
    selections.value = [
      ...selections.value,
      ...added.map(selection => ({ ...selection, id: nextSelectionId() })),
    ]
  }

  function resetData (): void {
    selections.value = []
    errorMessage.value = null
    isReadingDrop.value = false
  }

  /**
   * Picks refused beside chosen files are listed with them: the message asks to remove some, so the user has to see all of them.
   * With nothing chosen yet they are left out, and the empty zone takes another pick.
   */
  function takeSelections ({ selections: accepted, refused = [], errorKey, errorParams }: DropSelectionsResult): void {
    errorMessage.value = errorKey ? translate(errorKey, errorParams) : null
    appendSelections(errorKey && hasSelections.value ? refused : accepted)
  }

  /** A drop (the zone checked the lock): the transfer entries are read to take a folder. */
  async function onDropTransfer (transfer: DataTransfer): Promise<void> {
    errorMessage.value = null
    isReadingDrop.value = true
    try {
      takeSelections(await selectionsFromDataTransfer(transfer, {
        existing: selections.value,
        maxBytes: uploadLimitBytes.value,
      }))
    } finally {
      isReadingDrop.value = false
    }
  }

  /** The picker's files (a folder pick's carry their folder path): the same rules as a drop. */
  function addFileSelections (files: File[]): void {
    if (files.length === 0) {
      return
    }
    takeSelections(selectionsFromFileList(files, selections.value, uploadLimitBytes.value))
  }

  /** The zone's files: a drop carries its transfer (read now, its entries are gone after the event), a pick only the copied files. */
  function onFiles (files: File[], transfer: DataTransfer | null): void {
    if (transfer) {
      void onDropTransfer(transfer)
      return
    }
    addFileSelections(files)
  }

  function removeSelection (id: string): void {
    selections.value = selections.value.filter(item => item.id !== id)
    const refusal = hasSelections.value ? checkSelections(selections.value, uploadLimitBytes.value) : null
    errorMessage.value = refusal ? translate(refusal.errorKey, refusal.errorParams) : null
  }

  function submit (): void {
    if (isContinueDisabled.value) {
      return
    }
    errorMessage.value = null
    const uploadItems = flattenSelections(selections.value)
    if (uploadItems.length === 0) {
      errorMessage.value = translate(DROP_ERROR_KEYS.empty)
      return
    }
    // A form closed while the step was open hands nothing on (the flow's step guard repeats the check).
    if (!props.isOpen) {
      return
    }
    emit('next', { uploadItems })
  }

  // Every open and close starts from an empty modal.
  watch(() => props.isOpen, () => {
    resetData()
  })
</script>

<style lang="scss" scoped>
  .modal-eyebrow {
    text-transform: uppercase;
    letter-spacing: 0.04em;
  }

  .what-can-upload {
    &__row:last-child {
      margin-bottom: 0 !important;
    }
  }
</style>
