<template>
  <v-col
    class="pb-2"
    cols="12"
  >
    <SettingCard
      data-testid="search-replace-card"
      :description="t('heading.instance.advanced.developer.searchReplace.subtitle')"
      :title="t('heading.instance.advanced.developer.searchReplace.title')"
    >
      <template #footer>
        <v-form
          class="d-flex flex-column"
          @submit.prevent
        >
          <LabeledField :label="t('heading.instance.advanced.developer.searchReplace.search')">
            <v-text-field
              v-model="search"
              class="v-input--md"
              data-testid="search-replace-search"
              density="compact"
              :disabled="running"
              hide-details="auto"
              variant="outlined"
            />
          </LabeledField>

          <LabeledField
            class="mt-4"
            :label="t('heading.instance.advanced.developer.searchReplace.replacement')"
          >
            <v-text-field
              v-model="replacement"
              class="v-input--md"
              data-testid="search-replace-replacement"
              density="compact"
              :disabled="running"
              hide-details="auto"
              variant="outlined"
            />
          </LabeledField>

          <div
            class="d-flex align-center flex-wrap ga-4 mt-4"
            data-testid="search-replace-dry-run-row"
          >
            <AppSwitch
              :aria-label="t('heading.instance.advanced.developer.searchReplace.dryRun')"
              class="my-0 py-0"
              data-testid="search-replace-dry-run"
              :disabled="running"
              kind="toggle"
              :model-value="dryRun"
              @update:model-value="dryRun = Boolean($event)"
            />

            <p class="p-2 mb-0">
              {{ t('heading.instance.advanced.developer.searchReplace.dryRun') }}
            </p>

            <AppButton
              class="ml-auto"
              data-testid="search-replace-run"
              :disabled="!hasSearch"
              kind="primary"
              :loading="running"
              @click="onRun"
            >
              {{ t('button.searchReplace.run') }}
            </AppButton>
          </div>

          <AppMessage
            v-if="result"
            class="mt-4"
            data-testid="search-replace-result"
            role="status"
            :variant="result.dryRun ? 'info' : 'success'"
          >
            <span>{{ resultText }}</span>
          </AppMessage>

        </v-form>
      </template>
    </SettingCard>

    <AppDialog
      v-model="modalOpen"
      overlay
      :persistent="running"
      scroll-lock="mobile"
      transition="custom-dialog-transition"
      @after-leave="confirmed = false"
    >
      <BasicModal
        :key="modalRender"
        :buttons="buttons"
        class="card-width-560"
        color="warning"
        :confirm-required="true"
        :confirmed="confirmed"
        data-testid="search-replace-modal"
        icon="$alertwarning"
        :message="t('heading.instance.advanced.developer.searchReplace.modal.info')"
        :submitting="running"
        :title="t('heading.instance.advanced.developer.searchReplace.modal.title')"
        @button-click="onModalButton"
        @modal-close="closeModal"
      >
        <BasicModalField
          v-model="confirmed"
          data-testid="search-replace-confirm"
          :field="confirmField"
          last
        />
      </BasicModal>
    </AppDialog>
  </v-col>
</template>

<script lang="ts" setup>
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import type { ModalCheckboxField } from '@/shared/ui/modal/basic-modal.types'
  // Replaces a string in the WordPress database. The dry run is on by default and only counts; a real run asks to confirm first, because
  // it cannot be undone. The run can take up to 50 s, so a 503, a 504 or no answer reads as "it may still be running"
  // (`getLongCallErrorMessage`).
  import type { InstanceResource } from '@/entities/project/instance-resource'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref, watch } from 'vue'
  import { runSearchReplace, type SearchReplaceResult } from '@/entities/wordpress/wp-tools.api'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getLongCallErrorMessage } from '@/shared/api/error-message'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import AppSwitch from '@/shared/ui/buttons/AppSwitch.vue'
  import LabeledField from '@/shared/ui/form/LabeledField.vue'
  import AppMessage from '@/shared/ui/message/AppMessage.vue'
  import { cancelButton } from '@/shared/ui/modal/action-modal'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'
  import BasicModalField from '@/shared/ui/modal/BasicModalField.vue'
  import { useBodyScrollLock } from '@/shared/ui/modal/body-scroll-lock'
  import SettingCard from '@/shared/ui/setting-card/SettingCard.vue'

  const props = defineProps<{
    instance: InstanceResource
  }>()

  const { t } = useTranslation()
  const alerts = useAlertsStore()

  const search = ref('')
  const replacement = ref('')
  const dryRun = ref(true)
  const running = ref(false)
  const result = ref<(SearchReplaceResult & { dryRun: boolean }) | null>(null)
  const modalOpen = ref(false)
  const modalRender = ref(0)
  const confirmed = ref(false)

  useBodyScrollLock(modalOpen)

  // The API refuses a search of spaces only ("The search field is required."), so Run waits for a visible character;
  // the text is still sent as typed, edge spaces included.
  const hasSearch = computed(() => search.value.trim() !== '')

  // An old result no longer describes the fields.
  watch([search, replacement, dryRun], () => {
    result.value = null
  })

  const confirmField = computed<ModalCheckboxField>(() => ({
    type: 'checkbox',
    label: t('form.confirmSearchReplace'),
    name: 'confirm',
    message: `<b>${t('message.confirmAction')}</b>`,
    required: true,
  }))

  const buttons = computed<ModalButton[]>(() => [
    { id: 'confirm', label: t('button.searchReplace.run'), color: 'warning' },
    cancelButton(t),
  ])

  const resultText = computed(() => {
    if (!result.value) {
      return ''
    }
    const { count, dryRun: wasDryRun, message } = result.value
    if (count === null) {
      return message || t('message.instance.searchReplace.done')
    }
    return t(`message.instance.searchReplace.${wasDryRun ? 'dryRun' : 'done'}`, { count })
  })

  async function run (asDryRun: boolean): Promise<boolean> {
    running.value = true
    try {
      const answer = await runSearchReplace(props.instance.id, { search: search.value, replacement: replacement.value, dryRun: asDryRun })
      result.value = { ...answer, dryRun: asDryRun }
      return true
    } catch (error) {
      result.value = null
      alerts.addAlert({ success: false, errorMessage: getLongCallErrorMessage(error, key => t(key)) })
      return false
    } finally {
      running.value = false
    }
  }

  function onRun (): void {
    if (running.value || !hasSearch.value) {
      return
    }
    if (dryRun.value) {
      void run(true)
      return
    }
    confirmed.value = false
    modalRender.value++
    modalOpen.value = true
  }

  function closeModal (): void {
    if (!running.value) {
      modalOpen.value = false
    }
  }

  async function confirmRun (): Promise<void> {
    if (!confirmed.value || running.value) {
      return
    }
    await run(false)
    modalOpen.value = false
  }

  function onModalButton (id: string): void {
    if (id === 'confirm') {
      void confirmRun()
    } else if (id === 'cancel') {
      closeModal()
    }
  }
</script>
