<template>
  <AppDialog
    v-model="opened"
    overlay
    scroll-lock="mobile"
    transition="custom-dialog-transition"
  >
    <basic-modal
      :buttons="buttons"
      class="card-width-560"
      close-testid="api-token-confirm-close"
      :close-visible="!submitting"
      color="error"
      :data-testid="`api-token-${action}-modal`"
      icon="$alertwarning"
      :loading="submitting"
      :title="t(`settings.api.tokens.${action}Title`)"
      @button-click="onButton"
      @modal-close="close()"
    >
      <template #custom>
        <div class="d-flex flex-column align-start mb-6">
          <p class="p-2 mb-4">
            {{ t(`settings.api.tokens.${action}Text`, { name: token?.name ?? '' }) }}
          </p>

          <p class="p-2 mb-6">
            <b>{{ t('message.confirmAction') }}</b>
          </p>

          <checkbox
            v-model="confirm"
            color="primary"
            :data-testid="`api-token-${action}-confirm`"
            :label="t(`settings.api.tokens.${action}Confirm`)"
          />
        </div>
      </template>
    </basic-modal>
  </AppDialog>
</template>

<script lang="ts" setup>
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import type { AccessToken, ApiKind } from '@/entities/api-access/token-api'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref } from 'vue'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import Checkbox from '@/shared/ui/form/Checkbox.vue'
  import { cancelButton } from '@/shared/ui/modal/action-modal'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'
  import { useApiBackend } from './api-backend'

  // Revoke (the token stops working, the row stays) or delete (the row goes too) a token of either kind, after a confirmation.
  const props = defineProps<{ kind: ApiKind }>()

  const emit = defineEmits<{
    revoked: [token: AccessToken]
    deleted: [token: AccessToken]
  }>()

  const backend = useApiBackend()
  const { t } = useTranslation()
  const alerts = useAlertsStore()

  const opened = ref(false)
  const action = ref<'revoke' | 'delete'>('delete')
  const token = ref<AccessToken | null>(null)
  const confirm = ref(false)
  const submitting = ref(false)

  const buttons = computed<ModalButton[]>(() => [
    {
      id: 'confirm',
      label: action.value === 'revoke' ? t('button.connectAi.revoke') : t('button.delete'),
      color: action.value === 'revoke' ? 'warning' : 'error',
      testId: 'api-token-confirm-submit',
      disabled: !confirm.value || submitting.value,
    },
    { ...cancelButton(t), disabled: submitting.value },
  ])

  function onButton (id: string): void {
    if (id === 'confirm') {
      void submit()
      return
    }
    if (!submitting.value) {
      close()
    }
  }

  function open (which: 'revoke' | 'delete', target: AccessToken): void {
    action.value = which
    token.value = target
    confirm.value = false
    opened.value = true
  }

  function close (): void {
    opened.value = false
  }

  async function submit (): Promise<void> {
    if (!confirm.value || submitting.value || !token.value) {
      return
    }
    submitting.value = true
    try {
      const target = token.value
      if (action.value === 'revoke') {
        await backend.tokens[props.kind].revoke(target.id, target.engine_id)
        emit('revoked', target)
      } else {
        await backend.tokens[props.kind].remove(target.id, target.engine_id)
        emit('deleted', target)
      }
      close()
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      submitting.value = false
    }
  }

  defineExpose({ open })
</script>

<style lang="scss" scoped src="@/shared/ui/modal/BasicModal.scss" />
