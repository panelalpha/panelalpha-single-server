<template>
  <AuthFrame>
    <AuthCard
      :title="t('heading.connectAi.authorize.title')"
      title-tag="h5"
    >
      <div
        v-if="state.kind === 'ready'"
        data-testid="mcp-oauth-consent"
      >
        <p
          class="mb-4"
          data-testid="mcp-oauth-client"
        >
          {{ t('heading.connectAi.authorize.request', { name: state.request.client_name }) }}
        </p>

        <p
          class="mb-6"
          data-testid="mcp-oauth-redirect"
        >
          {{ t('heading.connectAi.authorize.redirect', { host: state.request.redirect_host }) }}
        </p>

        <app-message
          v-if="state.request.mcp_enabled === false"
          class="mb-6"
          data-testid="mcp-oauth-mcp-off"
          variant="warning"
        >
          {{ t('heading.connectAi.authorize.mcpOff') }}
        </app-message>

        <template v-else>
          <section
            class="mb-6"
            data-testid="mcp-oauth-projects"
          >
            <h6 class="mb-2">
              {{ t('heading.connectAi.authorize.projects') }}
            </h6>

            <p
              v-if="state.request.projects.length === 0"
              data-testid="mcp-oauth-projects-none"
            >
              {{ t('heading.connectAi.authorize.projectsNone') }}
            </p>

            <template v-else>
              <v-radio-group
                v-model="projectScope"
                data-testid="mcp-oauth-project-scope"
                density="compact"
                hide-details
              >
                <v-radio
                  data-testid="mcp-oauth-projects-all"
                  :label="t('heading.connectAi.authorize.projectsAll')"
                  value="all"
                />

                <v-radio
                  data-testid="mcp-oauth-projects-some"
                  :label="t('heading.connectAi.authorize.projectsSome')"
                  value="some"
                />
              </v-radio-group>

              <div
                v-if="projectScope === 'some'"
                class="d-flex flex-column ga-2 mt-2 ms-8"
              >
                <Checkbox
                  v-for="project in state.request.projects"
                  :key="project.username"
                  :data-testid="`mcp-oauth-project-${project.username}`"
                  :label="projectLabel(project)"
                  :model-value="pickedProjects.includes(project.username)"
                  @update:model-value="toggle(pickedProjects, project.username, $event)"
                />
              </div>
            </template>
          </section>

          <section
            v-if="state.request.permissions"
            class="mb-6"
            data-testid="mcp-oauth-permissions"
          >
            <h6 class="mb-2">
              {{ t('heading.connectAi.authorize.access') }}
            </h6>

            <v-radio-group
              v-model="access"
              data-testid="mcp-oauth-access"
              density="compact"
              hide-details
            >
              <v-radio
                v-for="level in state.request.permissions.access"
                :key="level"
                :data-testid="`mcp-oauth-access-${level}`"
                :label="t(`heading.connectAi.authorize.accessLevel.${level}`)"
                :value="level"
              />
            </v-radio-group>

            <h6 class="mt-4 mb-2">
              {{ t('heading.connectAi.authorize.areas') }}
            </h6>

            <div class="d-flex flex-column ga-2">
              <Checkbox
                v-for="area in offeredAreas(state.request)"
                :key="area.key"
                :data-testid="`mcp-oauth-area-${area.key}`"
                :disabled="area.tools[access] === 0"
                :label="t('heading.connectAi.authorize.areaTools', { area: t(`heading.connectAi.authorize.area.${area.key}`), count: area.tools[access] })"
                :model-value="pickedAreas.includes(area.key)"
                @update:model-value="toggle(pickedAreas, area.key, $event)"
              />
            </div>

            <template v-if="state.request.commands && state.request.commands.length > 0">
              <div class="d-flex align-center mt-4 mb-2">
                <AppSwitch
                  class="my-0 py-0 mr-4"
                  data-testid="mcp-oauth-pick-commands"
                  kind="toggle"
                  :model-value="pickCommands"
                  @update:model-value="setPickCommands(Boolean($event))"
                />

                <p class="mb-0">
                  {{ t('heading.connectAi.authorize.pickCommands') }}
                </p>
              </div>

              <risk-grouped-picker
                v-if="pickCommands"
                v-model="pickedCommands"
                class="mb-2"
                :info="t('heading.connectAi.authorize.pickerInfo')"
                :items="commandChoices"
                kind="mcp"
                testid="mcp-oauth-commands"
              />
            </template>

            <p
              class="mt-3"
              data-testid="mcp-oauth-tool-count"
            >
              {{ tools === 0 ? t('heading.connectAi.authorize.nothingLeft') : t('heading.connectAi.authorize.toolCount', { count: tools ?? 0 }) }}
            </p>
          </section>

          <p
            v-else
            class="mb-6"
            data-testid="mcp-oauth-no-tool-choice"
          >
            {{ t('heading.connectAi.authorize.noToolChoice') }}
          </p>

          <p
            class="mb-6"
            data-testid="mcp-oauth-warning"
          >
            {{ t('heading.connectAi.authorize.warning') }}
          </p>

          <p
            v-if="state.failed"
            class="mb-4 text-error"
            data-testid="mcp-oauth-failed"
          >
            {{ t('heading.connectAi.authorize.saveFailed') }}
          </p>

          <AppButton
            block
            class="mb-4"
            data-testid="mcp-oauth-approve"
            :disabled="!approvable"
            kind="primary"
            size="large"
            @click="answer('approve')"
          >
            <span class="font-weight-600">{{ t('button.connectAi.approve') }}</span>
          </AppButton>
        </template>

        <AppButton
          block
          data-testid="mcp-oauth-deny"
          kind="secondary"
          size="large"
          @click="answer('deny')"
        >
          <span class="font-weight-600">{{ t('button.connectAi.deny') }}</span>
        </AppButton>
      </div>

      <div
        v-else-if="state.kind === 'invalid'"
        class="text-center"
      >
        <p
          class="p-2 mb-6"
          data-testid="mcp-oauth-invalid"
        >
          {{ t('heading.connectAi.authorize.invalid') }}
        </p>

        <AppButton
          block
          data-testid="mcp-oauth-back"
          kind="primary"
          size="large"
          to="/connect-ai"
        >
          <span class="font-weight-600">{{ t('heading.connectAi.title') }}</span>
        </AppButton>
      </div>

      <div
        v-else
        class="text-center"
      >
        <Loader
          color="primary"
          :size="48"
        />
      </div>
    </AuthCard>
  </AuthFrame>
</template>

<script lang="ts" setup>
  import type { McpOAuthAccess, McpOAuthAuthorization, McpOAuthChoice, McpOAuthProject } from '@/entities/mcp/mcp.api'
  import { useTranslation } from 'i18next-vue'
  import { computed, onMounted, ref } from 'vue'
  import { useRoute } from 'vue-router'
  import {
    answerConsent,
    canApprove,
    commandsLeft,
    type ConsentDeps,
    type ConsentState,
    initialChoice,
    offeredAreas,
    openConsent,
    submitForm,
    toolCount,
  } from '@/views/connect-ai/mcp-oauth-consent'
  import { commandItems, selectionPayload } from '@/entities/api-access/api-access'
  import RiskGroupedPicker from '@/entities/api-access/ui/RiskGroupedPicker.vue'
  import { getOAuthAuthorization, saveOAuthChoice } from '@/entities/mcp/mcp.api'
  import AuthCard from '@/shared/ui/auth-frame/AuthCard.vue'
  import AuthFrame from '@/shared/ui/auth-frame/AuthFrame.vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import AppSwitch from '@/shared/ui/buttons/AppSwitch.vue'
  import Checkbox from '@/shared/ui/form/Checkbox.vue'
  import Loader from '@/shared/ui/loader/Loader.vue'
  import AppMessage from '@/shared/ui/message/AppMessage.vue'

  // Community: the consent page of an MCP client's OAuth request (Laravel Passport). Passport's `/oauth/authorize` keeps the
  // request in the session and sends the browser here; a guest is sent here with `?resume=` to sign in first, then
  // goes back to the same authorize URL. The user picks the projects and, on Engine 2.3.1, what the tool may do there;
  // approving keeps that choice, then submits Passport's own form, which redirects to the client. With MCP turned off in Settings the
  // page says so and offers only Deny.
  const { t } = useTranslation()
  const route = useRoute()

  const state = ref<ConsentState>({ kind: 'loading' })
  const projectScope = ref<'all' | 'some'>('all')
  const pickedProjects = ref<string[]>([])
  const access = ref<McpOAuthAccess>('full')
  const pickedAreas = ref<string[]>([])
  // Single tools within what the access level and the areas leave: the request's `commands`, every tool the Engine serves.
  const pickCommands = ref(false)
  const pickedCommands = ref<string[]>([])

  function start (request: McpOAuthAuthorization) {
    const choice = initialChoice(request)
    projectScope.value = choice.projects === null ? 'all' : 'some'
    pickedProjects.value = choice.projects ?? request.projects.map(project => project.username)
    access.value = choice.access
    pickedAreas.value = choice.areas ?? []
    pickCommands.value = choice.commands !== undefined && choice.commands !== null
    pickedCommands.value = choice.commands ?? []
  }

  const deps: ConsentDeps = {
    load: getOAuthAuthorization,
    save: saveOAuthChoice,
    navigate: url => window.location.assign(url),
    submit: form => submitForm(form),
    setState: value => {
      // The first answer starts the form; a failed save comes back with the user's own choice untouched.
      if (value.kind === 'ready' && state.value.kind === 'loading') {
        start(value.request)
      }
      state.value = value
    },
  }

  const commandChoices = computed(() => state.value.kind === 'ready' ? commandItems(commandsLeft(state.value.request, access.value, pickedAreas.value)) : [])

  function setPickCommands (on: boolean) {
    pickCommands.value = on
    if (on) {
      pickedCommands.value = commandChoices.value.map(item => item.key)
    }
  }

  const choice = computed<McpOAuthChoice>(() => {
    const request = state.value.kind === 'ready' ? state.value.request : null
    const picked: McpOAuthChoice = {
      projects: request === null || request.projects.length === 0 || projectScope.value === 'all' ? null : pickedProjects.value,
      access: access.value,
      areas: request?.permissions ? pickedAreas.value : null,
    }
    if (request?.permissions && request.commands && request.commands.length > 0 && pickCommands.value) {
      picked.commands = selectionPayload(false, pickedCommands.value, commandChoices.value)
    }
    return picked
  })

  const tools = computed(() => state.value.kind === 'ready' ? toolCount(state.value.request, choice.value) : null)
  const approvable = computed(() => state.value.kind === 'ready' && canApprove(state.value.request, choice.value))

  function projectLabel (project: McpOAuthProject): string {
    const name = project.name ?? project.username
    return project.domain ? `${name} (${project.domain})` : name
  }

  function toggle (list: string[], value: string, on: boolean) {
    const index = list.indexOf(value)
    if (on && index === -1) {
      list.push(value)
    } else if (!on && index !== -1) {
      list.splice(index, 1)
    }
  }

  function answer (value: 'approve' | 'deny') {
    if (state.value.kind === 'ready' && (value === 'deny' || approvable.value)) {
      void answerConsent(state.value.request, value, choice.value, deps)
    }
  }

  onMounted(() => {
    void openConsent(route.query, deps)
  })
</script>
