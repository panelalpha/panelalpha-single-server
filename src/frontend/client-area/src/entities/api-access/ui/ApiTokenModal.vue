<template>
  <AppDialog
    v-model="opened"
    overlay
    scroll-lock="mobile"
    transition="custom-dialog-transition"
    @after-leave="reset()"
  >
    <basic-modal
      :buttons="buttons"
      class="card-width-724"
      close-testid="api-token-modal-close"
      :close-visible="!submitting"
      color="primary"
      data-testid="api-token-modal"
      :icon="mode === 'create' ? '$lock' : '$edit'"
      :loading="submitting"
      :title="mode === 'create' ? t(`settings.api.${kind}.createTitle`) : t('settings.api.tokens.editTitle')"
      @button-click="onButton"
      @modal-close="close()"
    >
      <template #custom>
        <div>
          <template v-if="created">
            <token-created-panel
              v-model:confirmed="confirmed"
              :confirm-label="t('settings.api.tokens.savedConfirm')"
              confirm-testid="api-token-confirm"
              :name="created.name"
              :name-label="t('settings.api.tokens.name')"
              :token="created.plain_text_token"
              :token-label="t('settings.api.tokens.yourToken')"
              token-testid="api-token-plain"
            >
              <template #warning>
                <p>{{ t('settings.api.tokens.shownOnce') }}</p>
              </template>
            </token-created-panel>

            <labeled-field :label="t(`settings.api.${kind}.urlLabel`)">
              <copy-field
                class="mb-4"
                :copy-label="t('button.copyUrl')"
                copy-testid="api-token-url-copy"
                :label="t(`settings.api.${kind}.urlLabel`)"
                :value="url"
                value-testid="api-token-url"
              />
            </labeled-field>

            <labeled-field :label="t(`settings.api.${kind}.example`)">
              <div class="well well--gray py-2 px-4 d-flex align-start mb-6">
                <mcp-code
                  block
                  data-testid="api-token-example"
                >
                  {{ example }}
                </mcp-code>

                <copy-text-button
                  color="gray"
                  data-testid="api-token-example-copy"
                  size="16"
                  :text="example"
                />
              </div>
            </labeled-field>
          </template>

          <v-form
            v-else
            class="d-flex flex-column mb-6"
            @submit.prevent
          >
            <template v-if="mode === 'create'">
              <labeled-field :label="t('settings.api.tokens.name')">
                <validated-text-field
                  v-model="name"
                  class="v-input--md"
                  data-testid="api-token-name"
                  density="compact"
                  :error-messages="fieldErrors.name"
                  hide-details="auto"
                  :placeholder="t('settings.api.tokens.namePlaceholder')"
                  validate-on="blur"
                  variant="outlined"
                  @keydown.enter.prevent="submit()"
                />
              </labeled-field>

              <labeled-field
                class="mt-4"
                :label="t('settings.api.tokens.expires')"
              >
                <settings-select
                  v-model="expiry"
                  data-testid="api-token-expiry"
                  :error-messages="fieldErrors.expires_in"
                  :items="expiryItems"
                />
              </labeled-field>
            </template>

            <p
              v-else
              class="p-2 mb-0"
              data-testid="api-token-edit-name"
            >
              {{ t(`settings.api.${kind}.editFor`, { name }) }}
            </p>

            <labeled-field
              class="mt-4"
              :label="t('settings.api.tokens.projects')"
            >
              <p
                v-if="fixedProjects"
                class="p-3 mb-0 text--gray-darken1"
                data-testid="api-token-projects-fixed"
              >
                {{ t(fixedProjects) }}
              </p>

              <template v-else>
                <v-radio-group
                  v-model="projectScope"
                  data-testid="api-token-project-scope"
                  density="compact"
                  :disabled="submitting"
                  hide-details
                >
                  <v-radio
                    data-testid="api-token-projects-all"
                    :label="t('settings.api.tokens.projectsAll')"
                    value="all"
                  />

                  <v-radio
                    data-testid="api-token-projects-some"
                    :label="t('settings.api.tokens.projectsSome')"
                    value="some"
                  />
                </v-radio-group>

                <template v-if="projectScope === 'some'">
                  <v-skeleton-loader
                    v-if="projectsLoading"
                    class="mt-2"
                    data-testid="api-token-projects-loading"
                    type="text"
                  />

                  <p
                    v-else-if="choices.length === 0"
                    class="p-3 mt-2 mb-0 text--gray-darken1"
                    data-testid="api-token-projects-none"
                  >
                    {{ t('settings.api.tokens.projectsNone') }}
                  </p>

                  <ul
                    v-else
                    class="token-projects mt-2"
                    data-testid="api-token-projects"
                  >
                    <li
                      v-for="project in choices"
                      :key="project.username"
                      class="d-flex align-start ga-2"
                    >
                      <Checkbox
                        :aria-label="project.name || project.username"
                        :data-testid="`api-token-project-${project.username}`"
                        :disabled="submitting"
                        :model-value="picked.includes(project.username)"
                        @update:model-value="pick(project.username, Boolean($event))"
                      />

                      <div class="token-projects__text">
                        <div
                          class="p-2"
                          :data-testid="`api-token-project-${project.username}-name`"
                        >
                          {{ project.name || project.username }}
                        </div>

                        <div
                          v-if="project.domain"
                          class="p-3 text--gray-darken1"
                        >
                          {{ project.domain }}
                        </div>
                      </div>
                    </li>
                  </ul>

                  <p
                    v-if="!projectsLoading && choices.length > 0 && picked.length === 0"
                    class="p-3 mt-2 mb-0 text-error"
                    data-testid="api-token-projects-pick"
                  >
                    {{ t('settings.api.tokens.projectsPick') }}
                  </p>
                </template>
              </template>

              <div
                v-for="(message, index) in fieldErrors.projects ?? []"
                :key="index"
                class="text-error p-2 mt-2"
                data-testid="api-token-projects-error"
              >
                {{ message }}
              </div>
            </labeled-field>

            <labeled-field
              class="mt-4"
              :label="t(`settings.api.${kind}.permissionsLabel`)"
            >
              <v-skeleton-loader
                v-if="accessLoading"
                data-testid="api-token-permissions-loading"
                type="text"
              />

              <p
                v-else-if="!canPick"
                class="p-3 mb-0 text--gray-darken1"
                data-testid="api-token-no-catalog"
              >
                {{ t(kind === 'mcp' ? 'settings.api.mcp.noCatalog' : 'settings.api.noCatalog') }}
              </p>

              <template v-else>
                <v-radio-group
                  v-model="grant"
                  data-testid="api-token-access"
                  density="compact"
                  :disabled="submitting"
                  hide-details
                >
                  <v-radio
                    data-testid="api-token-access-all"
                    :label="t(`settings.api.${kind}.everything`)"
                    value="all"
                  />

                  <v-radio
                    v-if="readKeys.length > 0"
                    data-testid="api-token-access-read"
                    :label="t(`settings.api.${kind}.readOnly`, { count: readKeys.length })"
                    value="read"
                  />

                  <v-radio
                    data-testid="api-token-access-some"
                    :label="t(`settings.api.${kind}.chosen`)"
                    value="some"
                  />
                </v-radio-group>

                <p
                  v-if="grant === 'some'"
                  class="p-3 mt-3 mb-0 text--gray-darken1"
                  data-testid="api-token-permissions-info"
                >
                  {{ t(`settings.api.${kind}.pickerInfo`) }}
                </p>

                <risk-checklist
                  v-if="grant === 'some'"
                  v-model="selected"
                  class="mt-2"
                  :disabled="submitting"
                  :items="offered"
                  :kind="kind"
                  testid="api-token-permissions"
                />
              </template>

              <div
                v-for="(message, index) in [...(fieldErrors[api.permissionField] ?? []), ...messages]"
                :key="index"
                class="text-error p-2 mt-2"
                data-testid="api-token-error"
              >
                {{ message }}
              </div>
            </labeled-field>
          </v-form>
        </div>
      </template>
    </basic-modal>
  </AppDialog>
</template>

<script lang="ts" setup>
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import type { ApiAccess } from '@/entities/api-access/api-access.api'
  import type { AccessToken, ApiKind, CreatedAccessToken, TokenDialogApi } from '@/entities/api-access/token-api'
  import type { UserApiProject } from '@/entities/user-api/user-api.api'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref } from 'vue'
  import { DEFAULT_EXPIRY, expiresIn, EXPIRY_CHOICES, type ExpiryChoice, initialSelection, sameSelection, selectionPayload } from '@/entities/api-access/api-access'
  import { offeredItems, pickable, projectsEditable, serverUrl, tokenExample } from '@/entities/api-access/token-api'
  import RiskChecklist from '@/entities/api-access/ui/RiskChecklist.vue'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import { splitSaveError } from '@/shared/api/save-error'
  import CopyTextButton from '@/shared/ui/buttons/CopyTextButton.vue'
  import Checkbox from '@/shared/ui/form/Checkbox.vue'
  import LabeledField from '@/shared/ui/form/LabeledField.vue'
  import SettingsSelect from '@/shared/ui/form/SettingsSelect.vue'
  import ValidatedTextField from '@/shared/ui/form/ValidatedTextField.vue'
  import McpCode from '@/shared/ui/mcp/McpCode.vue'
  import { cancelButton } from '@/shared/ui/modal/action-modal'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'
  import CopyField from '@/shared/ui/record-box/CopyField.vue'
  import TokenCreatedPanel from '@/shared/ui/record-box/TokenCreatedPanel.vue'

  // Create a token of either kind (name, expiry, the projects it reaches, permissions from the Engine's whole catalogue; then the token
  // once, the address and how to use it), or change the projects and permissions of one. "All" sends `null`: the token gets everything
  // the Engine serves, new items too; "All projects" sends no limit, so the token also reaches the projects made later. The one dialog of
  // Settings, API, the paid API page and Connect AI: `api` is where the page's tokens live. "Only the ... I choose" starts with nothing
  // checked (a token that had everything too), so it never gives the same token as "All" without the user picking.
  const props = defineProps<{
    kind: ApiKind
    access: ApiAccess
    api: TokenDialogApi
    /** The page still reads `access`: the permissions wait for it, so a token is not made with everything by a click too early. */
    accessLoading?: boolean
  }>()

  const emit = defineEmits<{
    created: [token: AccessToken]
    updated: [token: AccessToken]
  }>()

  const { t } = useTranslation()
  const alerts = useAlertsStore()

  const opened = ref(false)
  const mode = ref<'create' | 'edit'>('create')
  const editing = ref<AccessToken | null>(null)
  const name = ref('')
  const expiry = ref<ExpiryChoice>(DEFAULT_EXPIRY)
  const grant = ref<'all' | 'read' | 'some'>('all')
  const selected = ref<string[]>([])
  const submitting = ref(false)
  const created = ref<CreatedAccessToken | null>(null)
  const confirmed = ref(false)
  const projectScope = ref<'all' | 'some'>('all')
  const picked = ref<string[]>([])
  const choices = ref<UserApiProject[]>([])
  const projectsLoading = ref(false)
  const fieldErrors = ref<Record<string, string[]>>({})
  const messages = ref<string[]>([])

  const fields = computed(() => ['name', 'expires_in', 'projects', props.api.permissionField])
  // An MCP catalogue that could not be read offers nothing to pick.
  const canPick = computed(() => pickable(props.kind, props.access) && offered.value.length > 0)
  const offered = computed(() => offeredItems(props.kind, props.access))
  const readKeys = computed(() => offered.value.filter(item => item.risk === 'read').map(item => item.key))
  const permissions = computed(() => {
    if (!canPick.value) {
      // Nothing to choose from: a new token gets everything, a changed one keeps its own.
      return mode.value === 'edit' && editing.value ? editing.value.permissions : null
    }
    if (grant.value === 'all') {
      return null
    }
    return grant.value === 'read' ? readKeys.value : selectionPayload(false, selected.value, offered.value)
  })
  const url = computed(() => serverUrl(props.kind, props.access))
  const example = computed(() => created.value ? tokenExample(props.kind, props.access, created.value) : '')
  const expiryItems = computed(() => EXPIRY_CHOICES.map(choice => ({ title: t(`settings.api.tokens.expiry.${choice}`), value: choice })))
  const projects = computed(() => projectScope.value === 'all' ? null : choices.value.map(project => project.username).filter(username => picked.value.includes(username)))
  const valid = computed(() => !props.accessLoading && (permissions.value === null || permissions.value.length > 0)
    && (fixedProjects.value !== null || projects.value === null || projects.value.length > 0))
  // The text in place of the project choice of a token whose projects are set elsewhere; null where they can be changed.
  const fixedProjects = computed(() => {
    if (mode.value === 'create' || editing.value === null || projectsEditable(editing.value)) {
      return null
    }
    return editing.value.oauth ? 'settings.api.tokens.projectsFixedOAuth' : 'settings.api.tokens.projectsFixedEarlier'
  })
  const permissionsChanged = computed(() => editing.value !== null && !sameSelection(permissions.value, editing.value.permissions))
  const projectsChanged = computed(() => editing.value !== null && fixedProjects.value === null && !sameSelection(projects.value, editing.value.projects))
  const changed = computed(() => permissionsChanged.value || projectsChanged.value)

  const buttons = computed<ModalButton[]>(() => {
    if (created.value) {
      return [{ id: 'continue', label: t('button.continue'), color: 'primary', testId: 'api-token-continue', disabled: !confirmed.value, appendIcon: '$arrowright' }]
    }
    return mode.value === 'create'
      ? [
        { id: 'submit', label: t('button.create'), color: 'primary', testId: 'api-token-submit', disabled: !name.value.trim() || !valid.value },
        { ...cancelButton(t), disabled: submitting.value },
      ]
      : [
        { id: 'submit', label: t('button.saveChanges'), color: 'primary', testId: 'api-token-submit', disabled: !changed.value || !valid.value },
        { ...cancelButton(t), disabled: submitting.value },
      ]
  })

  function onButton (id: string): void {
    if (id === 'submit') {
      void submit()
      return
    }
    if (id === 'continue' && !confirmed.value) {
      return
    }
    if (!submitting.value) {
      close()
    }
  }

  function reset (): void {
    created.value = null
    confirmed.value = false
    fieldErrors.value = {}
    messages.value = []
  }

  function openCreate (): void {
    reset()
    mode.value = 'create'
    editing.value = null
    name.value = ''
    expiry.value = DEFAULT_EXPIRY
    grant.value = 'all'
    selected.value = []
    projectScope.value = 'all'
    picked.value = []
    opened.value = true
    void loadProjects()
  }

  async function loadProjects (): Promise<void> {
    projectsLoading.value = true
    try {
      choices.value = await props.api.projects()
    } catch (error) {
      choices.value = []
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      projectsLoading.value = false
    }
  }

  function pick (username: string, on: boolean): void {
    picked.value = on ? [...new Set([...picked.value, username])] : picked.value.filter(item => item !== username)
  }

  /** The choice a token's permissions are: everything, exactly the read items, or a list of its own. */
  function grantOf (granted: readonly string[] | null): 'all' | 'read' | 'some' {
    if (granted === null) {
      return 'all'
    }
    return readKeys.value.length > 0 && sameSelection([...granted], readKeys.value) ? 'read' : 'some'
  }

  function openEdit (token: AccessToken): void {
    reset()
    mode.value = 'edit'
    editing.value = token
    name.value = token.name
    grant.value = grantOf(token.permissions)
    selected.value = token.permissions === null ? [] : initialSelection(token.permissions, offered.value)
    projectScope.value = token.projects === null ? 'all' : 'some'
    picked.value = [...(token.projects ?? [])]
    opened.value = true
    if (projectsEditable(token)) {
      void loadProjects()
    }
  }

  function close (): void {
    opened.value = false
  }

  function showError (error: unknown): void {
    const failure = splitSaveError(error, fields.value)
    if (failure) {
      fieldErrors.value = failure.fields
      messages.value = failure.messages
    } else {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    }
  }

  async function submit (): Promise<void> {
    if (submitting.value || !valid.value || (mode.value === 'create' ? !name.value.trim() : !changed.value)) {
      return
    }
    fieldErrors.value = {}
    messages.value = []
    submitting.value = true
    try {
      if (mode.value === 'create') {
        const token = await props.api.tokens.create({ name: name.value, permissions: permissions.value, expires_in: expiresIn(expiry.value), projects: projects.value })
        const { plain_text_token: _secret, ...row } = token
        created.value = token
        emit('created', row)
      } else if (editing.value) {
        await saveEdit(editing.value)
      }
    } catch (error) {
      showError(error)
    } finally {
      submitting.value = false
    }
  }

  /**
   * The permissions, then the projects, each only when changed. A projects change refused after the permissions were saved keeps the
   * saved permissions in the list (`updated`) and the dialog open on the error.
   */
  async function saveEdit (token: AccessToken): Promise<void> {
    let saved: AccessToken | null = null
    try {
      if (permissionsChanged.value) {
        saved = await props.api.tokens.updatePermissions(token.id, permissions.value, token.engine_id)
      }
      if (projectsChanged.value) {
        saved = await props.api.tokens.updateProjects(token.id, projects.value, token.engine_id)
      }
    } finally {
      if (saved) {
        editing.value = saved
        emit('updated', saved)
      }
    }
    alerts.addAlert({ success: true, successMessage: t('settings.api.tokens.updated') })
    close()
  }

  defineExpose({ openCreate, openEdit })
</script>

<style lang="scss" scoped src="@/shared/ui/modal/BasicModal.scss" />

<style lang="scss" scoped>
.token-projects {
  list-style: none;
  margin: 0;
  padding: 8px 12px;
  max-height: 216px;
  overflow-y: auto;
  border: 1px solid var(--v-gray-lighten3);
  border-radius: 6px;
}

.token-projects__text {
  min-width: 0;
  padding-top: 2px;
}
</style>
