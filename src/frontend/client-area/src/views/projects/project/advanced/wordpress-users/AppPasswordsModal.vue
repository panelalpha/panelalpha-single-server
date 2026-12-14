<template>
  <AppDialog
    v-model="open"
    overlay
    :persistent="busy"
    scroll-lock="mobile"
    transition="custom-dialog-transition"
    @after-leave="reset"
  >
    <BasicModal
      :key="modalRender"
      :buttons="buttons"
      class="card-width-560"
      :close-visible="!busy"
      :color="step === 'delete' ? 'error' : undefined"
      :confirm-required="step === 'delete'"
      :confirmed="confirmed"
      data-testid="app-passwords-modal"
      :icon="step === 'delete' ? '$alertwarning' : '$lockoutline'"
      :message="message"
      :submitting="busy"
      :title="title"
      @button-click="onButton"
      @modal-close="close"
    >
      <template #custom>
        <template v-if="step === 'list'">
          <p
            v-if="loading"
            class="p-2 mb-4"
            data-testid="app-passwords-loading"
          >
            {{ t('message.loading') }}
          </p>

          <p
            v-else-if="items.length === 0"
            class="p-2 mb-4"
            data-testid="app-passwords-empty"
          >
            {{ t('heading.instance.advanced.users.appPasswords.empty') }}
          </p>

          <div
            v-else
            class="app-passwords-list mb-4"
            data-testid="app-passwords-list"
          >
            <div class="app-passwords-row app-passwords-row--head p-3">
              <span>{{ t('table.header.name') }}</span>

              <span>{{ t('table.header.created') }}</span>

              <span />
            </div>

            <div
              v-for="item in items"
              :key="item.uuid"
              class="app-passwords-row p-2"
              data-testid="app-passwords-row"
            >
              <span class="app-passwords-row__name">{{ item.name }}</span>

              <span>{{ appPasswordCreatedText(item.created) }}</span>

              <AppButton
                v-if="canWrite"
                :aria-label="t('button.appPassword.delete')"
                data-testid="app-passwords-delete"
                kind="row-action"
                :tooltip="t('button.appPassword.delete')"
                @click="askDelete(item)"
              >
                <v-icon icon="$thrash" />
              </AppButton>

              <span v-else />
            </div>
          </div>

          <template v-if="canWrite">
            <LabeledField :label="t('heading.instance.advanced.users.appPasswords.nameLabel')">
              <v-text-field
                v-model="name"
                class="v-input--md"
                data-testid="app-passwords-name"
                density="compact"
                :disabled="busy"
                hide-details="auto"
                :placeholder="t('heading.instance.advanced.users.appPasswords.namePlaceholder')"
                variant="outlined"
                @keydown.enter.prevent="create"
              />
            </LabeledField>
          </template>
        </template>

        <TokenCreatedPanel
          v-else-if="step === 'created' && created"
          v-model:confirmed="confirmedSaved"
          :confirm-label="t('heading.instance.advanced.users.appPasswords.savedConfirm')"
          confirm-testid="app-passwords-confirm"
          :name="created.name"
          :name-label="t('heading.instance.advanced.users.appPasswords.nameLabel')"
          :token="created.password"
          :token-label="t('heading.instance.advanced.users.appPasswords.passwordLabel')"
          token-testid="app-passwords-secret"
        >
          <template #warning>
            <p>{{ t('heading.instance.advanced.users.appPasswords.shownOnce') }}</p>
          </template>
        </TokenCreatedPanel>

        <BasicModalField
          v-else-if="step === 'delete'"
          v-model="confirmed"
          data-testid="app-passwords-delete-confirm"
          :field="confirmField"
          last
        />
      </template>
    </BasicModal>
  </AppDialog>
</template>

<script lang="ts" setup>
  import type { WordpressUserRow } from './wordpress-users-table'
  import type { CreatedWordpressAppPassword, WordpressAppPassword } from './wordpress-users.api'
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import type { ModalCheckboxField } from '@/shared/ui/modal/basic-modal.types'
  // Lists, creates and deletes the application passwords of one WordPress user. The list is open to everyone who reaches the page; Create and
  // Delete need the config privilege. A created password is shown once (`TokenCreatedPanel`) and cannot be read again.
  import type { InstanceResource } from '@/entities/project/instance-resource'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref, watch } from 'vue'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import { escapeHtml } from '@/shared/format/escape-html'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import LabeledField from '@/shared/ui/form/LabeledField.vue'
  import { cancelButton } from '@/shared/ui/modal/action-modal'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'
  import BasicModalField from '@/shared/ui/modal/BasicModalField.vue'
  import { useBodyScrollLock } from '@/shared/ui/modal/body-scroll-lock'
  import TokenCreatedPanel from '@/shared/ui/record-box/TokenCreatedPanel.vue'
  import { appPasswordCreatedText } from './app-passwords'
  import {
    createWordpressAppPassword,
    deleteWordpressAppPassword,
    listWordpressAppPasswords,
  } from './wordpress-users.api'

  const props = defineProps<{
    instance: InstanceResource
    user: WordpressUserRow | null
  }>()

  const open = defineModel<boolean>('open', { required: true })

  const { t } = useTranslation()
  const alerts = useAlertsStore()

  const step = ref<'list' | 'created' | 'delete'>('list')
  const items = ref<WordpressAppPassword[]>([])
  const loading = ref(false)
  const busy = ref(false)
  const name = ref('')
  const created = ref<CreatedWordpressAppPassword | null>(null)
  const confirmedSaved = ref(false)
  const pendingDelete = ref<WordpressAppPassword | null>(null)
  const confirmed = ref(false)
  const modalRender = ref(0)

  useBodyScrollLock(open)

  const canWrite = computed(() => props.instance.hasManageConfigPrivilege())

  const confirmField = computed<ModalCheckboxField>(() => ({
    type: 'checkbox',
    label: t('form.confirmDelete.appPassword'),
    name: 'confirm',
    message: `<b>${t('message.confirmAction')}</b>`,
    required: true,
  }))

  const title = computed(() => {
    if (step.value === 'delete') {
      return t('heading.instance.advanced.users.appPasswords.delete.title')
    }
    return t('heading.instance.advanced.users.appPasswords.title', { user: props.user?.username ?? '' })
  })

  const message = computed(() => {
    if (step.value === 'delete') {
      return t('heading.instance.advanced.users.appPasswords.delete.message', { name: escapeHtml(pendingDelete.value?.name ?? '') })
    }
    return step.value === 'list' ? t('heading.instance.advanced.users.appPasswords.info') : ''
  })

  const buttons = computed<ModalButton[]>(() => {
    if (step.value === 'created') {
      return [{ id: 'continue', label: t('button.continue'), color: 'primary', testId: 'app-passwords-continue', disabled: !confirmedSaved.value }]
    }
    if (step.value === 'delete') {
      return [{ id: 'delete', label: t('button.delete'), color: 'error' }, { ...cancelButton(t), id: 'back' }]
    }
    return [
      ...(canWrite.value ? [{ id: 'create', label: t('button.create'), color: 'primary', testId: 'app-passwords-create', disabled: !name.value.trim() }] : []),
      { id: 'close', label: t('button.close'), color: 'normal', type: 'cancel' as const },
    ]
  })

  /** A user with no id cannot be asked; the dialog needs a row. */
  function userId (): number | string | null {
    return props.user?.id ?? null
  }

  async function load (): Promise<void> {
    const id = userId()
    if (id === null) {
      return
    }
    loading.value = true
    try {
      items.value = await listWordpressAppPasswords(props.instance.id, id)
    } catch (error) {
      items.value = []
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      loading.value = false
    }
  }

  async function create (): Promise<void> {
    const id = userId()
    const appName = name.value.trim()
    if (id === null || !appName || busy.value || !canWrite.value) {
      return
    }
    busy.value = true
    try {
      created.value = await createWordpressAppPassword(props.instance.id, id, appName)
      name.value = ''
      confirmedSaved.value = false
      step.value = 'created'
      modalRender.value++
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      busy.value = false
    }
  }

  function askDelete (item: WordpressAppPassword): void {
    pendingDelete.value = item
    confirmed.value = false
    step.value = 'delete'
    modalRender.value++
  }

  async function remove (): Promise<void> {
    const id = userId()
    const item = pendingDelete.value
    if (id === null || !item || !confirmed.value || busy.value || !canWrite.value) {
      return
    }
    busy.value = true
    try {
      await deleteWordpressAppPassword(props.instance.id, id, item.uuid)
      alerts.addAlert({ success: true, successMessage: t('notification.instance.appPassword.delete.success') })
      step.value = 'list'
      modalRender.value++
      void load()
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      busy.value = false
    }
  }

  function close (): void {
    if (!busy.value) {
      open.value = false
    }
  }

  /** The secret leaves memory with the dialog. */
  function reset (): void {
    step.value = 'list'
    items.value = []
    name.value = ''
    created.value = null
    confirmedSaved.value = false
    pendingDelete.value = null
    confirmed.value = false
  }

  function onButton (id: string): void {
    switch (id) {
      case 'create': {
        void create()
        break
      }
      case 'delete': {
        void remove()
        break
      }
      case 'continue': {
        if (confirmedSaved.value) {
          created.value = null
          step.value = 'list'
          modalRender.value++
          void load()
        }
        break
      }
      case 'back': {
        step.value = 'list'
        pendingDelete.value = null
        modalRender.value++
        break
      }
      case 'close': {
        close()
        break
      }
    // No default: every button of the dialog is handled above.
    }
  }

  watch(open, value => {
    if (value) {
      reset()
      modalRender.value++
      void load()
    }
  })
</script>

<style lang="scss" scoped>
.app-passwords-row {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr) 48px;
  align-items: center;
  column-gap: 8px;
  min-height: 40px;
  border-bottom: 1px solid var(--v-gray-lighten5);
}

.app-passwords-row--head {
  color: var(--v-gray-base);
}

.app-passwords-row__name {
  overflow-wrap: anywhere;
}
</style>

<!-- The checkbox and `<b>` rules of the modal card reach only elements with this file's scope id. -->
<style lang="scss" scoped src="@/shared/ui/modal/BasicModal.scss" />
