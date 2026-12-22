<template>
  <div class="advanced-hosting-page">
    <!-- The title, the search (once there are rows), Import and Add. The labels of the two buttons are empty on mobile. -->
    <PageTitle
      :title="t('heading.instance.advanced.envFile.title')"
      title-testid="env-title"
      variant="advanced"
    >
      <template #filters>
        <data-iterator-filter-controls
          v-if="isKeyValue && items.length > 0"
          class="ml-4 my-hostings-search"
          data-testid="env-search"
          :full-width-lg="false"
          :full-width-md="true"
          :full-width-search="false"
          :search-term="searchTerm"
          :show-search-term="true"
          @update:search-term="handleSearchTermChange"
        />

        <AppButton
          v-if="isKeyValue && items.length > 0"
          class="p-2 mr-2 page-title__add-button"
          data-testid="env-import"
          kind="field"
          :size="smAndDown ? undefined : 'large'"
          @click="showImportModal"
        >
          <v-icon
            :class="mobile ? 'mr-0' : ''"
            icon="$download"
          />
          {{ ` ${mobile ? '' : t('heading.instance.advanced.envFile.import')} ` }}
        </AppButton>

        <PageAddButton
          v-if="isKeyValue && items.length > 0"
          data-testid="env-add"
          :label="t('heading.instance.advanced.envFile.addVariable')"
          @click="showAddModal"
        />
      </template>
    </PageTitle>

    <!-- The title row has no bottom margin (see the style below), so the table keeps the 16px legacy column padding above it. -->
    <v-container :class="isWordpress ? 'mt-3 px-0 pt-4 pb-0' : 'mt-3 px-0 pt-4 pb-3'">
      <v-row>
        <v-col
          v-if="isWordpress"
          class="pb-2"
          cols="12"
        >
          <v-card elevation="4">
            <v-card-text class="text-center pa-6">
              <p class="mb-0">
                {{ t('heading.instance.advanced.envFile.wordpressNotice') }}
              </p>
            </v-card-text>
          </v-card>
        </v-col>

        <template v-else>
          <!-- The file and the mode: the path (fixed for a container project, whose variables the Engine keeps), the key/value
               table or the raw text, and the raw text's Save, which opens the confirm dialog with the changes. -->
          <v-col
            class="pb-2"
            cols="12"
          >
            <v-card
              class="env-toolbar"
              data-testid="env-toolbar"
              elevation="4"
            >
              <v-card-text class="pb-6">
                <LabeledField :label="t(`${T}.pathLabel`)">
                  <div class="d-flex align-start flex-wrap env-toolbar__row">
                    <v-text-field
                      v-model="pathInput"
                      :aria-label="t(`${T}.pathLabel`)"
                      class="v-input--sm env-toolbar__path"
                      data-testid="env-path"
                      density="compact"
                      :disabled="busy"
                      hide-details="auto"
                      :hint="pathLocked ? t(`${T}.pathFixed`, { defaultValue: 'A container project keeps its variables with the project. Only this file can be edited.' }) : undefined"
                      :persistent-hint="pathLocked"
                      :readonly="pathLocked"
                      variant="outlined"
                      @blur="applyPath"
                      @keydown.enter.prevent="applyPath"
                    />

                    <div class="d-flex align-center flex-wrap env-toolbar__actions">
                      <v-btn-toggle
                        class="env-toolbar__mode"
                        data-testid="env-mode"
                        density="compact"
                        mandatory
                        :model-value="mode"
                        @update:model-value="setMode"
                      >
                        <AppButton
                          data-testid="env-mode-kv"
                          :disabled="busy"
                          size="small"
                          value="kv"
                        >
                          {{ t(`${T}.mode.kv`) }}
                        </AppButton>

                        <AppButton
                          data-testid="env-mode-raw"
                          :disabled="busy"
                          size="small"
                          value="raw"
                        >
                          {{ t(`${T}.mode.raw`) }}
                        </AppButton>
                      </v-btn-toggle>

                      <AppButton
                        v-if="!isKeyValue"
                        class="env-toolbar__save"
                        data-testid="env-raw-save"
                        :disabled="busy || !rawDirty"
                        kind="primary"
                        @click="showConfirmModal"
                      >
                        {{ t(`${T}.confirm.save`) }}
                      </AppButton>
                    </div>
                  </div>
                </LabeledField>
              </v-card-text>
            </v-card>
          </v-col>

          <v-col
            v-if="!fileExists && !itemsLoading"
            class="pb-2"
            cols="12"
          >
            <AppMessage
              data-testid="env-missing"
              variant="info"
            >
              {{ t(`${T}.missing`) }}
            </AppMessage>
          </v-col>

          <v-col
            v-if="!isKeyValue"
            cols="12"
          >
            <v-card elevation="4">
              <v-card-text>
                <p
                  v-if="masked"
                  class="p-3 text-gray-darken-1 mb-3"
                  data-testid="env-raw-masked-notice"
                >
                  {{ t(`${T}.rawMaskedNotice`, { defaultValue: 'Values are hidden as ••••••••. Leave a hidden value as it is to keep it, or type a new value to change it. To see a value, use the eye in the Key / Value view.' }) }}
                </p>

                <p
                  v-if="meta.is_dind"
                  class="p-3 text-gray-darken-1 mb-3"
                  data-testid="env-raw-notice"
                >
                  {{ t(`${T}.rawContainerNotice`, { defaultValue: 'Comments and blank lines are not kept. The project stores each variable on its own.' }) }}
                </p>

                <v-textarea
                  v-model="rawText"
                  class="env-raw"
                  data-testid="env-raw"
                  :disabled="busy"
                  hide-details
                  rows="20"
                  spellcheck="false"
                  variant="outlined"
                />
              </v-card-text>
            </v-card>
          </v-col>

          <v-col
            v-else
            cols="12"
          >
            <env-vars-table
              :items="items"
              :items-loading="itemsLoading"
              :items-per-page="itemsPerPage"
              :page="page"
              :search-term="searchTerm"
              :sort-by="sortBy"
              :sort-desc="sortDesc"
              @clear-filters="searchTerm = ''"
              @delete-item="showDeleteModal"
              @edit-item="showEditModal"
              @show-item="showValue"
              @update:items-per-page="changePerPage"
              @update:page="changePage"
              @update:sort-by="changeSortBy"
              @update:sort-desc="changeSortDesc"
            >
              <template #no-data>
                <!-- The empty state carries Import (outlined) and Add in its action slot, `large` on desktop and `small` below
                   `smAndDown`; their labels are empty on mobile. Their modals are the Import and Add modals of the header. -->
                <EmptyState
                  data-testid="env-empty"
                  :desc="t('heading.instance.advanced.envFile.empty.description')"
                  :title="t('heading.instance.advanced.envFile.empty.title')"
                >
                  <template #image>
                    <hosting-databases-illustration />
                  </template>

                  <template #action>
                    <AppButton
                      class="p-2"
                      data-testid="env-empty-import"
                      kind="field"
                      :size="smAndDown ? 'small' : 'large'"
                      @click="showImportModal"
                    >
                      <v-icon
                        :class="mobile ? 'mr-0' : ''"
                        icon="$download"
                      />
                      {{ ` ${mobile ? '' : t('heading.instance.advanced.envFile.import')} ` }}
                    </AppButton>

                    <page-add-button
                      data-testid="env-empty-add"
                      :label="t('heading.instance.advanced.envFile.addVariable')"
                      @click="showAddModal"
                    />
                  </template>
                </EmptyState>
              </template>
            </env-vars-table>
          </v-col>
        </template>
      </v-row>
    </v-container>

    <AppDialog
      v-model="modalOpen"
      overlay
      :persistent="submitting"
      scroll-lock="mobile"
      transition="custom-dialog-transition"
      @after-leave="clearFormValues"
    >
      <basic-modal
        v-if="modal"
        :key="modalRender"
        ref="modalRef"
        :affix-link="modal.affixLink"
        :buttons="modal.buttons"
        class="card-width-560"
        :color="modal.color"
        :confirm-required="modal.kind === 'delete'"
        :confirmed="confirmed"
        data-testid="env-modal"
        :icon="modal.icon"
        :message="modal.message"
        :submitting="submitting"
        :title="modal.title"
        @button-click="onModalButton"
        @modal-close="modalClose"
      >
        <basic-modal-field
          v-for="(field, index) in modal.fields"
          :key="field.name"
          :data-testid="`env-modal-field-${field.name}`"
          :field="field"
          :last="index === modal.fields.length - 1"
          :model-value="formValues[field.name]"
          @update:model-value="setFieldValue(field.name, $event)"
        />
      </basic-modal>
    </AppDialog>

    <!-- One value, shown only here. -->
    <AppDialog
      :model-value="revealed !== null"
      overlay
      scroll-lock="mobile"
      transition="custom-dialog-transition"
      @update:model-value="revealed = null"
    >
      <env-value-modal
        v-if="revealed"
        :name="revealed.key"
        :value="revealed.value"
        @modal-close="revealed = null"
      />
    </AppDialog>

    <!-- The password or authenticator code a reveal or a save asks for (its 423); above the edit dialog that waits for it. -->
    <AppDialog
      :model-value="confirmMethod !== null"
      overlay
      persistent
      scroll-lock="mobile"
      transition="custom-dialog-transition"
    >
      <env-confirm-modal
        v-if="confirmMethod"
        :hosting-id="(props.instance.hostingId as number)"
        :instance-id="props.instance.id"
        :method="confirmMethod"
        @confirmed="settleConfirmation(true)"
        @modal-close="settleConfirmation(false)"
      />
    </AppDialog>
  </div>
</template>

<script lang="ts" setup>
  import type { EnvConfirmMethod, EnvFileMeta, EnvFileSaveResult } from './env-file.api'
  import type { EnvVariable } from './env-vars'
  import type { EnvFormValues, EnvModal } from './env-vars-modals'
  import type { InstanceResource } from '@/entities/project/instance-resource'
  // Copy keys: `heading.instance.advanced.envFile.*`.
  import { useTranslation } from 'i18next-vue'
  import { computed, getCurrentScope, onMounted, onScopeDispose, ref, useTemplateRef } from 'vue'
  import { useRoute } from 'vue-router'
  import { useDisplay } from 'vuetify'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import PageAddButton from '@/shared/ui/buttons/PageAddButton.vue'
  import DataIteratorFilterControls from '@/shared/ui/data-iterator/DataIteratorFilterControls.vue'
  import { useDataIteratorPageState } from '@/shared/ui/data-iterator/use-data-iterator-page-state'
  import EmptyState from '@/shared/ui/empty-state/EmptyState.vue'
  import LabeledField from '@/shared/ui/form/LabeledField.vue'
  import HostingDatabasesIllustration from '@/shared/ui/illustrations/HostingDatabasesIllustration.vue'
  import AppMessage from '@/shared/ui/message/AppMessage.vue'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'
  import BasicModalField from '@/shared/ui/modal/BasicModalField.vue'
  import { useBodyScrollLock } from '@/shared/ui/modal/body-scroll-lock'
  import { initialFormValues } from '@/shared/ui/modal/initial-form-values'
  import PageTitle from '@/shared/ui/title-row/PageTitle.vue'
  import { envConfirmMethod, getEnvFile, getEnvFileMeta, putEnvFile, revealEnvVariable } from './env-file.api'
  import { addVariable, diffVariables, firstDuplicateKey, importVariables, listVariables, removeVariable, updateVariable } from './env-vars'
  import { addModal, confirmModal, deleteModal, editModal, ENV_VALUE_MASK, importModal } from './env-vars-modals'
  import EnvConfirmModal from './EnvConfirmModal.vue'
  import EnvValueModal from './EnvValueModal.vue'
  import EnvVarsTable from './EnvVarsTable.vue'

  const props = defineProps<{
    instance: InstanceResource
  }>()

  const { t } = useTranslation()
  // The prefix of every copy key of this page.
  const T = 'heading.instance.advanced.envFile'
  const alerts = useAlertsStore()
  const { mobile, smAndDown } = useDisplay()

  const itemsLoading = ref(true)
  const items = ref<EnvVariable[]>([])
  // The file text of the last read: the baseline every modal rule and the save check compare against.
  const snapshot = ref('')
  const meta = ref<EnvFileMeta>({
    is_git_repo: false,
    is_dind: false,
    supports_restart: false,
    default_env_dir: null,
    default_env_path: null,
    app_type: null,
  })
  const isWordpress = computed(() => meta.value.app_type === 'wordpress')

  // The file the page edits: the meta's default path first, then any path typed into the field (a classic project only: a container
  // project's variables are the Engine's, and the server takes no other path for it).
  const path = ref('')
  const pathInput = ref('')
  const pathLocked = computed(() => meta.value.is_dind)
  // Whether the file is there (a classic project's `.env` may not be yet; the first save creates it).
  const fileExists = ref(true)
  // `kv` is the variables table, `raw` the file's text; a raw edit is saved as a whole through the confirm dialog.
  const mode = ref<'kv' | 'raw'>('kv')
  const isKeyValue = computed(() => mode.value === 'kv')
  const rawText = ref('')
  const rawDirty = computed(() => rawText.value !== snapshot.value)
  // The server sent every value as the mask (a browser session): a value comes from the reveal, and a save keeps the masked ones.
  const masked = ref(false)
  // The one value the dialog shows; null when it is closed.
  const revealed = ref<{ key: string, value: string } | null>(null)
  // The confirmation the server asked for (a 423), and how the request waiting for it goes on.
  const confirmMethod = ref<EnvConfirmMethod | null>(null)
  let confirmationSettled: ((confirmed: boolean) => void) | null = null
  /** The user closed the confirmation instead of giving it. */
  class ConfirmationCancelled extends Error {}

  // The modal is rebuilt on every open (`modalRender`); `submitting` also keeps the dialog persistent.
  const modal = ref<EnvModal | null>(null)
  const modalOpen = ref(false)
  const modalRender = ref(0)
  const submitting = ref(false)
  // The values of the modal fields.
  const formValues = ref<EnvFormValues>({})
  // The row an open Edit modal was opened for: its `line` is where the save writes.
  const editItem = ref<EnvVariable | null>(null)
  // The row an open Delete modal was opened for: its `line` is the one the save removes.
  const deleteItem = ref<EnvVariable | null>(null)
  // The required `confirm` checkbox of Delete gates its button.
  const confirmed = computed(() => formValues.value.confirm === true)
  // A read or a save in flight: the path, the mode and the raw text wait for it.
  const busy = computed(() => itemsLoading.value || submitting.value)
  // The modal's exposed `validate()` (`BasicModal.vue` defineExpose).
  const modalInstance = useTemplateRef<{ validate: () => Promise<{ valid: boolean }> }>('modalRef')
  // Legacy dispatches `lockBodyScroll` on open: the body lock is here, the mobile lock is the `scroll-lock` of `AppDialog`.
  useBodyScrollLock(modalOpen)

  // The File Manager of the same project or instance, from the current route.
  const route = useRoute()
  const fileManagerPath = computed(() => `/${route.path.split('/', 2)[1]}/${route.params.id}/advanced/file-manager`)

  // Legacy `isServerProvided: false`: search, sort and paging run on the loaded rows, so the load callback is never called.
  const {
    page,
    itemsPerPage,
    sortBy,
    sortDesc,
    searchTerm,
    changePage,
    changePerPage,
    changeSortBy,
    changeSortDesc,
    handleSearchTermChange,
  } = useDataIteratorPageState({
    load: () => {
      // Client-side list: nothing to reload on a page, sort or search change.
    },
    serverProvided: false,
    itemsPerPage: 8,
    possibleItemsPerPage: [[8, 16, 24]],
    sortDesc: false,
  })

  // Once the page is left, an answer still in flight is dropped (no state write, no alert).
  let disposed = false
  if (getCurrentScope()) {
    onScopeDispose(() => {
      disposed = true
    })
  }

  /** The meta first; WordPress stops there (the file is never read). */
  async function loadMetaAndFile (): Promise<void> {
    itemsLoading.value = true
    try {
      const nextMeta = await getEnvFileMeta(props.instance.hostingId as number, props.instance.id)
      if (disposed) {
        return
      }
      meta.value = nextMeta
      path.value = nextMeta.default_env_path ?? ''
      pathInput.value = path.value
      if (nextMeta.app_type === 'wordpress') {
        return
      }
      await reloadData()
    } catch (error) {
      if (disposed) {
        return
      }
      alerts.addAlert({ success: false, errorMessage: t('heading.instance.advanced.envFile.loadError') + ' ' + getErrorMessage(error) })
    } finally {
      if (!disposed) {
        itemsLoading.value = false
      }
    }
  }

  /**
   * A fresh read of the page's path; no path means no rows. `syncRaw` (after a save) puts the saved text into the raw editor too; a
   * reload after a refused save keeps the raw draft.
   */
  async function reloadData ({ syncRaw = false }: { syncRaw?: boolean } = {}): Promise<void> {
    itemsLoading.value = true
    try {
      if (!path.value) {
        snapshot.value = ''
        items.value = []
        fileExists.value = true
        rawText.value = ''
        return
      }
      const file = await getEnvFile(props.instance.hostingId as number, props.instance.id, path.value)
      const { contents, exists } = file
      if (disposed) {
        return
      }
      snapshot.value = contents || ''
      masked.value = file.masked === true
      fileExists.value = exists !== false
      items.value = listVariables(snapshot.value)
      if (syncRaw) {
        rawText.value = snapshot.value
      }
    } catch (error) {
      if (disposed) {
        return
      }
      alerts.addAlert({ success: false, errorMessage: t('heading.instance.advanced.envFile.loadError') + ' ' + getErrorMessage(error) })
    } finally {
      if (!disposed) {
        itemsLoading.value = false
      }
    }
  }

  /** The file text of a path, `''` when the server sends none. */
  async function fetchContents (path: string): Promise<string> {
    const { contents } = await getEnvFile(props.instance.hostingId as number, props.instance.id, path)
    return contents || ''
  }

  // The modal starts from its own initial values; the rebuilt `modalRender` key resets the fields.
  function openModal (next: EnvModal): void {
    modalRender.value++
    formValues.value = { ...initialFormValues(next.fields), ...next.initialValues }
    modal.value = next
    modalOpen.value = true
  }

  // Cancel, the close button and the overlay close the modal, unless a request is running.
  function modalClose (): void {
    if (!submitting.value) {
      modalOpen.value = false
    }
  }

  function clearFormValues (): void {
    formValues.value = {}
  }

  function setFieldValue (name: string, value: unknown): void {
    formValues.value = { ...formValues.value, [name]: value }
  }

  // The key rules read the snapshot, and the server decides between the restart checkbox and the
  // File Manager link.
  function showAddModal (): void {
    openModal(addModal(t, snapshot.value, {
      supportsRestart: meta.value.supports_restart,
      fileManagerPath: fileManagerPath.value,
    }))
  }

  /** What the save says about the restart; null when the container was not asked to restart. */
  function restartMessageOf (result: EnvFileSaveResult): string | null {
    if (result.task_id) {
      return t(`${T}.restarting`, { defaultValue: 'Environment variables saved. The app container is restarting.' })
    }
    return result.restarted ? t(`${T}.restarted`) : null
  }

  /**
   * A fresh read first, so a file changed elsewhere is not overwritten (`staleError`: the modal closes and the
   * rows reload). Then the PUT of the whole file in raw mode. The modal closes once the request is answered; errors only alert.
   */
  async function mutate (fn: (text: string) => string, restart: boolean, successMessage?: (restart: string | null) => string): Promise<void> {
    submitting.value = true
    const target = path.value
    try {
      const fresh = await fetchContents(target)
      if (fresh !== snapshot.value) {
        alerts.addAlert({ success: false, errorMessage: t(`${T}.staleError`) })
        modalOpen.value = false
        void reloadData()
        return
      }
      const contents = fn(snapshot.value)
      const result = await withConfirmation(() => putEnvFile(props.instance.hostingId as number, props.instance.id, {
        path: target,
        mode: 'raw',
        contents,
        restart: restart && meta.value.supports_restart,
      }))
      modalOpen.value = false
      void reloadData({ syncRaw: true })
      const restartMessage = restartMessageOf(result)
      const message = successMessage ? successMessage(restartMessage) : restartMessage ?? t(`${T}.saved`)
      alerts.addAlert({ success: true, successMessage: message })
    } catch (error) {
      // A confirmation the user cancelled leaves the dialog open with what they typed.
      if (!(error instanceof ConfirmationCancelled)) {
        alerts.addAlert({ success: false, errorMessage: t(`${T}.saveError`) + ' ' + getErrorMessage(error) })
      }
    } finally {
      submitting.value = false
    }
  }

  /** Opens the confirmation dialog and resolves with whether it was given. */
  function askConfirmation (method: EnvConfirmMethod): Promise<boolean> {
    settleConfirmation(false)
    confirmMethod.value = method
    return new Promise(resolve => {
      confirmationSettled = resolve
    })
  }

  function settleConfirmation (confirmed: boolean): void {
    const settle = confirmationSettled
    confirmationSettled = null
    confirmMethod.value = null
    settle?.(confirmed)
  }

  /** A request that answers 423 runs again once the user has confirmed; a cancelled confirmation throws `ConfirmationCancelled`. */
  async function withConfirmation<R> (call: () => Promise<R>): Promise<R> {
    try {
      return await call()
    } catch (error) {
      const method = envConfirmMethod(error)
      if (method === null) {
        throw error
      }
      if (!(await askConfirmation(method))) {
        throw new ConfirmationCancelled()
      }
      return await call()
    }
  }

  /** The real value of a row, read through the reveal (the row's own line among those with its key); null when it failed. */
  async function revealValue (item: EnvVariable): Promise<string | null> {
    const occurrence = items.value.filter(other => other.key === item.key && other.line < item.line).length
    try {
      const result = await withConfirmation(() => revealEnvVariable(props.instance.hostingId as number, props.instance.id, {
        path: path.value,
        key: item.key,
        occurrence,
      }))
      return result.value
    } catch (error) {
      if (!(error instanceof ConfirmationCancelled)) {
        alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
      }
      return null
    }
  }

  /** The eye of a row: the value in its own dialog. Without a mask from the server the row already holds it. */
  async function showValue (item: EnvVariable): Promise<void> {
    const value = masked.value ? await revealValue(item) : item.value
    if (value !== null) {
      revealed.value = { key: item.key, value }
    }
  }

  // Before each save: an invalid form sends nothing, a valid one hands its values to `save`.
  async function submitValidated (save: (values: EnvFormValues) => Promise<void>): Promise<void> {
    if (submitting.value) {
      return
    }
    submitting.value = true
    const valid = (await modalInstance.value?.validate())?.valid === true
    if (!valid) {
      submitting.value = false
      return
    }
    await save(formValues.value)
  }

  // The Add save: `mutate` adds the line with the typed key and value.
  async function submitAdd (): Promise<void> {
    await submitValidated(async ({ key, value, restart }) => {
      await mutate(text => addVariable(text, String(key ?? ''), String(value ?? '')), restart === true)
    })
  }

  // The Import save: the counts come from the snapshot (the alert), the write from the fresh text inside `mutate`.
  async function submitImport (): Promise<void> {
    await submitValidated(async ({ contents, overwrite, restart }) => {
      const pasted = String(contents ?? '')
      const options = { overwrite: overwrite === true }
      const counts = importVariables(snapshot.value, pasted, options)
      await mutate(
        text => importVariables(text, pasted, options).text,
        restart === true,
        restartMessage => t(`${T}.imported`, { added: counts.added, updated: counts.updated, skipped: counts.skipped })
          + (restartMessage === null ? '' : ' ' + restartMessage),
      )
    })
  }

  // The Import modal: the textarea, the overwrite checkbox, restart only with `supports_restart`.
  function showImportModal (): void {
    openModal(importModal(t, snapshot.value, { supportsRestart: meta.value.supports_restart }))
  }

  // The Edit save: `mutate` rewrites the row's own line (`item.line`) with the typed key and value.
  async function submitEdit (item: EnvVariable): Promise<void> {
    await submitValidated(async ({ key, value, restart }) => {
      await mutate(text => updateVariable(text, item.line, String(key ?? ''), String(value ?? '')), restart === true)
    })
  }

  // The key is validated against the snapshot without the row's own line; the value starts as the current one.
  // A masked value is revealed first, so the field holds the real one and an unchanged save writes it back as it was.
  async function showEditModal (item: EnvVariable): Promise<void> {
    let value: string | null = item.value
    if (masked.value && item.value === ENV_VALUE_MASK) {
      value = await revealValue(item)
      if (value === null) {
        return
      }
    }
    editItem.value = item
    openModal(editModal(t, { ...item, value }, snapshot.value, { supportsRestart: meta.value.supports_restart }))
  }

  // The Delete save: `mutate` removes the row's own line (`item.line`).
  async function submitDelete (item: EnvVariable): Promise<void> {
    await submitValidated(async ({ restart }) => {
      await mutate(text => removeVariable(text, item.line), restart === true)
    })
  }

  // The Delete modal: the message carries the escaped key, the confirm checkbox gates Delete.
  function showDeleteModal (item: EnvVariable): void {
    deleteItem.value = item
    openModal(deleteModal(t, item, { supportsRestart: meta.value.supports_restart }))
  }

  function onModalButton (id: string): void {
    switch (id) {
      case 'save': {
        if (modal.value?.kind === 'add') {
          void submitAdd()
        }

        if (modal.value?.kind === 'edit' && editItem.value) {
          void submitEdit(editItem.value)
        }

        break
      }
      case 'import': {
        if (modal.value?.kind === 'import') {
          void submitImport()
        }

        break
      }
      case 'delete': {
        if (modal.value?.kind === 'delete' && deleteItem.value && confirmed.value) {
          void submitDelete(deleteItem.value)
        }

        break
      }
      case 'save-raw': {
        if (modal.value?.kind === 'confirm') {
          void submitRaw()
        }

        break
      }
      case 'cancel': {
        modalClose()

        break
      }
    // No default
    }
  }

  /** A typed path is read once it is left or confirmed with Enter; an empty or unchanged one puts the current path back. */
  function applyPath (): void {
    const next = pathInput.value.trim()
    if (pathLocked.value || next === '' || next === path.value) {
      pathInput.value = path.value
      return
    }
    path.value = next
    pathInput.value = next
    void reloadData({ syncRaw: true })
  }

  /** The raw editor starts from the file as last read; leaving it drops an unsaved draft (the table shows the file). */
  function setMode (next: unknown): void {
    if (next !== 'kv' && next !== 'raw') {
      return
    }
    if (next === 'raw') {
      rawText.value = snapshot.value
    }
    mode.value = next
  }

  // The raw Save: the confirm dialog lists the variables the text adds, changes and removes against the file as last read.
  function showConfirmModal (): void {
    openModal(confirmModal(t, diffVariables(snapshot.value, rawText.value), firstDuplicateKey(rawText.value), {
      supportsRestart: meta.value.supports_restart,
    }))
  }

  // The confirm dialog's Save: the whole raw text replaces the file (`mutate` still refuses a file changed since it was read).
  async function submitRaw (): Promise<void> {
    if (firstDuplicateKey(rawText.value) !== null) {
      return
    }
    const text = rawText.value
    await submitValidated(async ({ restart }) => {
      await mutate(() => text, restart === true)
    })
  }

  onMounted(() => {
    void loadMetaAndFile()
  })
</script>

<style lang="scss" scoped>
.env-toolbar {
  // The one height of the controls in the row. The field has this height through `v-input--sm` (the legacy size scale, `_inputs.scss`);
  // `density="compact"` does not size it. The switch and the raw Save follow the field.
  --env-toolbar-control-height: 40px;
}

.env-toolbar__row {
  gap: 12px;
}

.env-toolbar__path {
  flex: 1 1 260px;
  min-width: 220px;
}

.env-toolbar__actions {
  gap: 12px;
  min-height: var(--env-toolbar-control-height);
}

.env-toolbar__mode,
.env-toolbar__mode :deep(.v-btn),
.env-toolbar__save {
  height: var(--env-toolbar-control-height);
}

.env-toolbar__path :deep(.v-messages__message) {
  white-space: normal;
  overflow: visible;
  text-overflow: clip;
}

// The legacy input styles pull the message area 12px below the input (`margin-bottom: -12px`, the space a form leaves under a field).
// This card has no such space, so the card clipped the hint. Giving the area its own height makes the card grow with it.
.env-toolbar__path :deep(.v-input__details) {
  margin-bottom: 0 !important;
}

.env-raw :deep(textarea) {
  font-family: 'Roboto Mono', monospace;
  font-size: 13px;
}
</style>

<style lang="scss">
// The confirm dialog's list is the modal's HTML message, rendered outside this page (the dialog is teleported), so not scoped.
.env-diff {
  list-style: none;
  margin: 0;
  padding: 0;
}

.env-diff__row {
  display: flex;
  justify-content: space-between;
  gap: 16px;
  padding: 4px 0;
  border-bottom: 1px solid var(--v-gray-lighten4);

  &:last-child {
    border-bottom: none;
  }

  &--added {
    color: rgb(var(--v-theme-success));
  }

  &--removed {
    color: rgb(var(--v-theme-error));
  }

  &--changed {
    color: rgb(var(--v-theme-primary));
  }
}

.env-diff__key {
  font-family: 'Roboto Mono', monospace;
  word-break: break-all;
}

.env-diff__error {
  color: rgb(var(--v-theme-error));
}
</style>
