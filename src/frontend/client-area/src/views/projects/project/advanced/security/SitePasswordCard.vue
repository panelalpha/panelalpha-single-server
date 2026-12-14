<template>
  <v-col
    class="pt-4 pb-2"
    cols="12"
  >
    <SettingCard
      data-testid="site-password-card"
      :description="t('heading.instance.advanced.security.sitePassword.subtitle')"
      :title="t('heading.instance.advanced.security.sitePassword.title')"
    >
      <template #action>
        <ButtonSwitch
          :aria-label="t('heading.instance.advanced.security.sitePassword.title')"
          class="mt-0"
          data-testid="site-password-switch"
          :loading="saving"
          :model-value="enabled"
          @click="onToggle"
        />
      </template>
    </SettingCard>

    <AppDialog
      v-model="modalOpen"
      overlay
      :persistent="saving"
      scroll-lock="mobile"
      transition="custom-dialog-transition"
      @after-leave="password = null"
    >
      <BasicModal
        :key="modalRender"
        ref="modalInstance"
        :buttons="buttons"
        class="card-width-560"
        :color="mode === 'unset' ? 'warning' : undefined"
        data-testid="site-password-modal"
        :icon="mode === 'unset' ? '$alertwarning' : '$lockoutline'"
        :message="message"
        :submitting="saving"
        :title="title"
        @button-click="onModalButton"
        @modal-close="modalOpen = false"
      >
        <BasicModalField
          v-if="mode === 'set'"
          v-model="password"
          data-testid="site-password-field"
          :field="passwordField"
          last
        />
      </BasicModal>
    </AppDialog>
  </v-col>
</template>

<script lang="ts" setup>
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import type { ModalPasswordField } from '@/shared/ui/modal/basic-modal.types'
  // The owner turns the basic-auth protection of all domains on or off. The state is `details.password_protection` of the instance
  // (a bool from the Engine); the switch opens a dialog first: a password form to turn it on, a confirm to turn it off.
  import type { InstanceResource } from '@/entities/project/instance-resource'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref, useTemplateRef, watch } from 'vue'
  import { useInstanceStore } from '@/views/projects/project/instance.store'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import ButtonSwitch from '@/shared/ui/buttons/ButtonSwitch.vue'
  import { cancelButton } from '@/shared/ui/modal/action-modal'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'
  import BasicModalField from '@/shared/ui/modal/BasicModalField.vue'
  import { useBodyScrollLock } from '@/shared/ui/modal/body-scroll-lock'
  import SettingCard from '@/shared/ui/setting-card/SettingCard.vue'
  import { setSitePassword, unsetSitePassword } from './security.api'

  const props = defineProps<{
    instance: InstanceResource
  }>()

  const { t } = useTranslation()
  const alerts = useAlertsStore()
  const instanceStore = useInstanceStore()

  // The state the switch shows. It follows the instance and moves at once after the server accepted a change.
  const enabled = ref(props.instance.details?.password_protection === true)
  watch(() => props.instance.details?.password_protection, value => {
    enabled.value = value === true
  })

  const saving = ref(false)
  const modalOpen = ref(false)
  const modalRender = ref(0)
  const mode = ref<'set' | 'unset'>('set')
  const password = ref<string | null>(null)
  const modalInstance = useTemplateRef<{ validate: () => Promise<{ valid: boolean }> }>('modalInstance')

  useBodyScrollLock(modalOpen)

  const passwordField = computed<ModalPasswordField>(() => ({
    type: 'password',
    label: t('form.label.password'),
    name: 'password',
    required: true,
  }))

  const title = computed(() => t(`heading.instance.advanced.security.sitePassword.modal.${mode.value}.title`))
  const message = computed(() => t(`heading.instance.advanced.security.sitePassword.modal.${mode.value}.info`))
  const buttons = computed<ModalButton[]>(() => [
    mode.value === 'set'
      ? { id: 'confirm', label: t('button.sitePassword.turnOn'), color: 'primary' }
      : { id: 'confirm', label: t('button.sitePassword.turnOff'), color: 'warning' },
    cancelButton(t),
  ])

  function onToggle (): void {
    if (saving.value) {
      return
    }
    mode.value = enabled.value ? 'unset' : 'set'
    password.value = null
    modalRender.value++
    modalOpen.value = true
  }

  async function submit (): Promise<void> {
    const turnOn = mode.value === 'set'
    if (turnOn && (await modalInstance.value?.validate())?.valid !== true) {
      return
    }
    saving.value = true
    try {
      await (turnOn ? setSitePassword(props.instance.id, password.value ?? '') : unsetSitePassword(props.instance.id))
      enabled.value = turnOn
      instanceStore.patchPasswordProtection(turnOn)
      alerts.addAlert({
        success: true,
        successMessage: t(`notification.instance.sitePassword.${turnOn ? 'set' : 'unset'}.success`),
      })
      modalOpen.value = false
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      saving.value = false
    }
  }

  function onModalButton (id: string): void {
    if (id === 'confirm') {
      void submit()
    } else if (id === 'cancel') {
      modalOpen.value = false
    }
  }
</script>
