<template>
  <v-col
    class="pt-4 pb-2"
    cols="12"
  >
    <SettingCard
      data-testid="cloudflare-token-card"
      :description="t('heading.instance.advanced.security.cloudflareToken.subtitle')"
      :loading="loading"
      :title="t('heading.instance.advanced.security.cloudflareToken.title')"
    >
      <template #action>
        <StatusLabel
          v-if="tokenSet !== null"
          data-testid="cloudflare-token-status"
          :status="tokenSet ? 'success' : 'gray'"
        >
          {{ t(`heading.instance.advanced.security.cloudflareToken.status.${tokenSet ? 'set' : 'notSet'}`) }}
        </StatusLabel>

        <AppButton
          class="mt-0 pt-0"
          data-testid="cloudflare-token-set"
          kind="secondary"
          size="small"
          @click="openModal('set')"
        >
          <span class="heading--text font-weight-bold">{{ t('button.cloudflareToken.set') }}</span>
        </AppButton>

        <AppButton
          v-if="tokenSet"
          class="mt-0 pt-0"
          data-testid="cloudflare-token-remove"
          kind="secondary"
          size="small"
          @click="openModal('remove')"
        >
          <span class="heading--text font-weight-bold">{{ t('button.cloudflareToken.remove') }}</span>
        </AppButton>
      </template>
    </SettingCard>

    <AppDialog
      v-model="modalOpen"
      overlay
      :persistent="saving"
      scroll-lock="mobile"
      transition="custom-dialog-transition"
      @after-leave="token = null"
    >
      <BasicModal
        :key="modalRender"
        ref="modalInstance"
        :buttons="buttons"
        class="card-width-560"
        :color="mode === 'set' ? undefined : (mode === 'force' ? 'error' : 'warning')"
        data-testid="cloudflare-token-modal"
        :icon="mode === 'set' ? '$lockoutline' : '$alertwarning'"
        :message="t(`heading.instance.advanced.security.cloudflareToken.modal.${mode}.info`)"
        :submitting="saving"
        :title="t(`heading.instance.advanced.security.cloudflareToken.modal.${mode}.title`)"
        @button-click="onModalButton"
        @modal-close="modalOpen = false"
      >
        <BasicModalField
          v-if="mode === 'set'"
          v-model="token"
          data-testid="cloudflare-token-field"
          :field="tokenField"
          last
        />
      </BasicModal>
    </AppDialog>
  </v-col>
</template>

<script lang="ts" setup>
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import type { ModalPasswordField } from '@/shared/ui/modal/basic-modal.types'
  // The owner saves or removes the Cloudflare API token of a container project. The state (`set` or not) comes from the settings list; the
  // token itself is never read back. The Engine checks a token with Cloudflare before it stores it (a refusal is a 422 on `value`), and it
  // refuses to remove one while the project has Cloudflare public addresses: a second confirm then removes them too (`?force=true`).
  import type { InstanceResource } from '@/entities/project/instance-resource'
  import { useTranslation } from 'i18next-vue'
  import { computed, onMounted, ref, useTemplateRef } from 'vue'
  import {
    CLOUDFLARE_TOKEN_KEY,
    deleteProjectSetting,
    isProjectSettingSet,
    listProjectSettings,
    setProjectSetting,
  } from '@/entities/project/project-settings.api'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import { cancelButton } from '@/shared/ui/modal/action-modal'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'
  import BasicModalField from '@/shared/ui/modal/BasicModalField.vue'
  import { useBodyScrollLock } from '@/shared/ui/modal/body-scroll-lock'
  import SettingCard from '@/shared/ui/setting-card/SettingCard.vue'
  import StatusLabel from '@/shared/ui/status-label/StatusLabel.vue'
  import { isLiveTunnelsRefusal, tokenFieldErrors } from './cloudflare-token'

  const props = defineProps<{
    instance: InstanceResource
  }>()

  const { t } = useTranslation()
  const alerts = useAlertsStore()

  // `null` while the list could not be read: the status is hidden and Remove is not offered, Set token still is.
  const tokenSet = ref<boolean | null>(null)
  const loading = ref(true)
  const saving = ref(false)
  const modalOpen = ref(false)
  const modalRender = ref(0)
  const mode = ref<'set' | 'remove' | 'force'>('set')
  const token = ref<string | null>(null)
  const fieldErrors = ref<string[]>([])
  const modalInstance = useTemplateRef<{ validate: () => Promise<{ valid: boolean }> }>('modalInstance')

  useBodyScrollLock(modalOpen)

  const tokenField = computed<ModalPasswordField>(() => ({
    type: 'password',
    label: t('heading.instance.advanced.security.cloudflareToken.field'),
    name: 'value',
    required: true,
    errorMessages: fieldErrors.value,
  }))

  const buttons = computed<ModalButton[]>(() => [
    mode.value === 'set'
      ? { id: 'confirm', label: t('button.cloudflareToken.save'), color: 'primary' }
      : { id: 'confirm', label: t(`button.cloudflareToken.${mode.value === 'force' ? 'removeAll' : 'remove'}`), color: mode.value === 'force' ? 'error' : 'warning' },
    cancelButton(t),
  ])

  async function loadState (): Promise<void> {
    try {
      tokenSet.value = isProjectSettingSet(await listProjectSettings(props.instance.id), CLOUDFLARE_TOKEN_KEY)
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      loading.value = false
    }
  }

  function openModal (next: 'set' | 'remove'): void {
    if (saving.value) {
      return
    }
    mode.value = next
    token.value = null
    fieldErrors.value = []
    modalRender.value++
    modalOpen.value = true
  }

  async function saveToken (): Promise<void> {
    if ((await modalInstance.value?.validate())?.valid !== true) {
      return
    }
    fieldErrors.value = []
    saving.value = true
    try {
      await setProjectSetting(props.instance.id, CLOUDFLARE_TOKEN_KEY, token.value ?? '')
      tokenSet.value = true
      alerts.addAlert({ success: true, successMessage: t('notification.instance.cloudflareToken.set.success') })
      modalOpen.value = false
    } catch (error) {
      // The Engine's verdict on the token goes under the field; any other failure is an alert.
      const messages = tokenFieldErrors(error)
      if (messages.length > 0) {
        fieldErrors.value = messages
      } else {
        alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
      }
    } finally {
      saving.value = false
    }
  }

  async function removeToken (force: boolean): Promise<void> {
    saving.value = true
    try {
      await deleteProjectSetting(props.instance.id, CLOUDFLARE_TOKEN_KEY, { force })
      tokenSet.value = false
      alerts.addAlert({ success: true, successMessage: t('notification.instance.cloudflareToken.remove.success') })
      modalOpen.value = false
    } catch (error) {
      if (!force && isLiveTunnelsRefusal(error)) {
        // Cloudflare public addresses still use the token: ask once more before they are removed too.
        mode.value = 'force'
        modalRender.value++
      } else {
        alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
      }
    } finally {
      saving.value = false
    }
  }

  function onModalButton (id: string): void {
    if (id === 'confirm' && !saving.value) {
      void (mode.value === 'set' ? saveToken() : removeToken(mode.value === 'force'))
    } else if (id === 'cancel') {
      modalOpen.value = false
    }
  }

  onMounted(() => {
    void loadState()
  })
</script>
