<template>
  <AppDialog
    data-testid="access-details-popup"
    :model-value="popup.open"
    overlay
    scroll-lock="mobile"
    transition="custom-dialog-transition"
    @after-leave="popup.clear()"
    @close="close()"
  >
    <basic-modal
      :buttons="buttons"
      class="access-details-popup card-width-560"
      close-testid="access-details-popup-close"
      icon="$keyIcon"
      :title="t('heading.instance.accessDetails.title')"
      title-testid="access-details-popup-title"
      @button-click="onButton"
      @modal-close="close()"
    >
      <template #custom>
        <div
          v-if="popup.target"
          class="pb-4"
        >
          <AppAccessDetails
            :key="popup.showing"
            autoload
            :instance-id="popup.target.instanceId"
            :pointer="popup.target.pointer"
          />

          <Checkbox
            v-model="dontShowAgain"
            class="mt-4"
            data-testid="access-details-popup-dont-show"
            :label="t('heading.instance.accessDetails.dontShowAgain')"
          />
        </div>
      </template>
    </basic-modal>
  </AppDialog>
</template>

<script lang="ts" setup>
  // The one "Access details" popup of the Client Area, mounted in the shell. `useAccessDetailsPopupStore` opens it when
  // the user opens a project whose app has a generated login (the entry points hand over what their click would have
  // done). The values are read as it opens (each read is in the project's activity log). "Open Project" saves a ticked
  // "Do not show again", closes the popup and goes on with the click; "Close", the X, Esc and a click outside close it
  // and save a ticked box too.
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref, watch } from 'vue'
  import { useAccessDetailsPopupStore } from '@/entities/project/access-details-popup.store'
  import AppAccessDetails from '@/entities/project/ui/app-credentials/AppAccessDetails.vue'
  import Checkbox from '@/shared/ui/form/Checkbox.vue'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'

  const { t } = useTranslation()
  const popup = useAccessDetailsPopupStore()

  const dontShowAgain = ref(false)

  const buttons = computed<ModalButton[]>(() => {
    const closeButton: ModalButton = { id: 'close', label: t('button.close'), type: 'cancel', color: 'normal', customClass: 'cancel-btn', testId: 'access-details-popup-cancel' }
    return [{ id: 'open', color: 'primary', label: t('button.openProject'), testId: 'access-details-popup-open' }, closeButton]
  })

  // Every showing starts with the box clear.
  watch(() => popup.showing, () => {
    dontShowAgain.value = false
  })

  function close (): void {
    if (!popup.open) {
      return
    }
    popup.close(dontShowAgain.value)
  }

  function onButton (id: string): void {
    if (id === 'open') {
      popup.proceed(dontShowAgain.value)
    } else if (id === 'close') {
      close()
    }
  }
</script>
