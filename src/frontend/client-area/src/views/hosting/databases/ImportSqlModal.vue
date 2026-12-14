<template>
  <AppDialog
    v-model="open"
    overlay
    :persistent="transfer.busy.value"
    scroll-lock="mobile"
    transition="custom-dialog-transition"
    @after-leave="reset"
  >
    <BasicModal
      :key="render"
      :buttons="buttons"
      class="card-width-560"
      color="warning"
      :confirm-required="true"
      :confirmed="confirmed"
      data-testid="import-sql-modal"
      icon="$alertwarning"
      :message="t('heading.hosting.databases.import.info')"
      :submitting="transfer.busy.value"
      :title="t('heading.hosting.databases.import.title')"
      @button-click="onButton"
      @modal-close="close"
    >
      <div class="pb-4">
        <!-- The import writes to the WordPress database only, also when the project has more databases: name it. -->
        <p
          class="mb-4"
          :data-state="target.state"
          data-testid="import-sql-target"
        >
          <template v-if="target.state === 'loading'">
            {{ t('message.loading') }}
          </template>

          <template v-else-if="target.name !== null">
            {{ t('heading.hosting.databases.import.target') }}
            <span
              class="font-weight-bold"
              data-testid="import-sql-target-name"
            >{{ target.name }}</span>
          </template>

          <template v-else>
            {{ t('heading.hosting.databases.import.targetUnknown') }}
          </template>
        </p>

        <input
          ref="fileInput"
          accept=".sql"
          class="d-none"
          data-testid="import-sql-file"
          type="file"
          @change="onFile"
        >

        <AppButton
          data-testid="import-sql-choose"
          :disabled="transfer.busy.value"
          kind="field"
          type="button"
          @click="fileInput?.click()"
        >
          {{ t('button.databaseImportChoose') }}
        </AppButton>

        <p
          class="p-2 mt-4 mb-0"
          data-testid="import-sql-file-name"
        >
          {{ file ? file.name : t('message.instance.databaseTransfer.noFile') }}
        </p>
      </div>

      <BasicModalField
        v-model="confirmed"
        data-testid="import-sql-confirm"
        :field="confirmField"
        last
      />
    </BasicModal>
  </AppDialog>
</template>

<script lang="ts" setup>
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import type { ModalCheckboxField } from '@/shared/ui/modal/basic-modal.types'
  // Imports a SQL file into the database of a WordPress project on PHP hosting. The file goes up to a temporary path in the main domain folder, the
  // import tool reads it, and it is deleted when the import is over (`useDatabaseTransfer`). The import overwrites the database, so a
  // checkbox has to be ticked first. The import can take up to 50 s.
  // The import tool (`wp db import`) writes to the database of wp-config (`DB_NAME`), never to another database of the project, so the dialog
  // names it: read from the installation details when the dialog opens. The name is text, never `message` (BasicModal renders that as HTML).
  import { useTranslation } from 'i18next-vue'
  import { computed, reactive, ref, useTemplateRef, watch } from 'vue'
  import { useDatabaseTransfer } from '@/entities/wordpress/use-database-transfer'
  import { getWordPressDatabaseName } from '@/entities/wordpress/wp-tools.api'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import { cancelButton } from '@/shared/ui/modal/action-modal'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'
  import BasicModalField from '@/shared/ui/modal/BasicModalField.vue'
  import { useBodyScrollLock } from '@/shared/ui/modal/body-scroll-lock'

  const props = defineProps<{
    instanceId: number | string
    /** The home-relative folder of the temporary file (`databaseTransferFolder`). */
    folder: string
  }>()

  const open = defineModel<boolean>({ default: false })

  const { t } = useTranslation()
  const transfer = useDatabaseTransfer()

  const file = ref<File | null>(null)
  const confirmed = ref(false)
  const render = ref(0)
  const fileInput = useTemplateRef<HTMLInputElement>('fileInput')

  useBodyScrollLock(open)

  // The database the import overwrites. A dialog opened again reads it again and takes only its own answer. A failed read is no error of the
  // import: the dialog then names the WordPress database without its name.
  const target = reactive<{ state: 'loading' | 'done', name: string | null }>({ state: 'loading', name: null })
  let targetRequest = 0

  async function loadTarget (): Promise<void> {
    const mine = ++targetRequest
    target.state = 'loading'
    target.name = null
    let name: string | null = null
    try {
      name = await getWordPressDatabaseName(props.instanceId)
    } catch {
      name = null
    }
    if (mine === targetRequest) {
      target.name = name
      target.state = 'done'
    }
  }

  watch(open, value => {
    if (value) {
      void loadTarget()
    }
  }, { immediate: true })

  const confirmField = computed<ModalCheckboxField>(() => ({
    type: 'checkbox',
    label: t('form.confirmDatabaseImport'),
    name: 'confirm',
    message: `<b>${t('message.confirmAction')}</b>`,
    required: true,
  }))

  const buttons = computed<ModalButton[]>(() => [
    { id: 'confirm', label: t('button.databaseImport'), color: 'warning', disabled: file.value === null || transfer.busy.value },
    cancelButton(t),
  ])

  function onFile (event: Event): void {
    const input = event.target as HTMLInputElement
    file.value = input.files?.[0] ?? null
    // The same file can be chosen again.
    input.value = ''
  }

  function reset (): void {
    file.value = null
    confirmed.value = false
    render.value++
  }

  function close (): void {
    if (!transfer.busy.value) {
      open.value = false
    }
  }

  async function submit (): Promise<void> {
    if (!confirmed.value || file.value === null || transfer.busy.value) {
      return
    }
    await transfer.importFile(props.instanceId, props.folder, file.value)
    open.value = false
  }

  function onButton (id: string): void {
    if (id === 'confirm') {
      void submit()
    } else if (id === 'cancel') {
      close()
    }
  }
</script>
