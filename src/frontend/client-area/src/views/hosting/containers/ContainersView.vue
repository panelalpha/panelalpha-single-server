<template>
  <div :class="isProject ? 'advanced-hosting-page' : undefined">
    <!-- `project` uses the global `.page-title--advanced` frame. -->
    <PageTitle
      :title="t('heading.hosting.containers.title')"
      title-testid="containers-title"
      :variant="isProject ? 'advanced' : 'section'"
    >
      <!-- No Refresh button: the list reloads by itself every `POLL_INTERVAL_MS`. -->
      <template #filters>
        <!-- `project`: the shared Public URLs button is only a fallback (a container with unknown ports, or a rule that matches no container);
             the URLs of a container are in its row. Then the Actions menu. -->
        <AppButton
          v-if="showSharedUrlsButton"
          :aria-label="copy.publicUrls"
          class="mr-2"
          data-testid="containers-public-urls"
          kind="secondary"
          @click="projectGroup && openPublicUrls(projectGroup)"
        >
          <v-icon
            :class="mobile ? 'mr-0' : 'mr-1'"
            icon="$globe"
            size="small"
          />
          {{ mobile ? '' : copy.publicUrls }}
        </AppButton>

        <!-- `project`: the Actions menu; disabled without containers and while an action runs. -->
        <quick-actions-button
          v-if="isProject"
          :actions="menuActions"
          :disabled="!hasProjectContainers || isActing()"
          :icon="false"
          :label="t('button.actions')"
          :loading="isActing()"
          mobile-icon="settings"
          test-id="containers-actions"
          @select="onProjectActionSelect"
        />
      </template>
    </PageTitle>

    <v-container :class="isProject ? 'mt-3 px-0 pt-4' : 'mt-3 px-0'">
      <!-- `hosting` keeps the full-page spinner; `project` shows the table skeleton instead (below). -->
      <div
        v-if="!isProject && loading && groups.length === 0"
        class="text-center py-12"
      >
        <v-progress-circular indeterminate />
      </div>

      <!-- `project` renders the one group of the project (`tableGroups`); the card and table below are shared by both variants. -->
      <div
        v-for="group in tableGroups"
        :key="group.account.id"
        :class="isProject ? undefined : 'mb-6'"
        :data-testid="isProject ? undefined : 'containers-group'"
      >
        <!-- Per-group header with project actions (`hosting` only; the `project` actions are in the title). -->
        <v-row
          v-if="!isProject"
          class="align-center mb-2 px-1"
        >
          <v-col class="d-flex align-center py-1">
            <span
              class="text-subtitle-1 font-weight-medium containers-group-title"
              data-testid="containers-group-title"
            >
              {{ group.account.domain || group.account.username }}
            </span>
          </v-col>

          <v-col class="d-flex justify-end py-1">
            <v-tooltip
              location="bottom"
              :offset="4"
              open-delay="150"
              transition="custom-tooltip"
              :z-index="99"
            >
              <template #activator="{ props: activatorProps }">
                <AppButton
                  v-bind="activatorProps"
                  :aria-label="t('heading.hosting.containers.action.up')"
                  class="mr-1 containers-group-btn"
                  :disabled="!!actionLoading[group.account.id] || group.containers.length === 0"
                  elevation="0"
                  :loading="actionLoading[group.account.id] === 'up'"
                  size="small"
                  @click="doProjectAction(group, 'up')"
                >
                  <v-icon
                    :class="mobile ? 'mr-0' : 'mr-1'"
                    icon="$play"
                    size="small"
                  />
                  {{ mobile ? '' : t('heading.hosting.containers.action.up') }}
                </AppButton>
              </template>

              <span>{{ t('heading.hosting.containers.action.up') }}</span>
            </v-tooltip>

            <v-tooltip
              location="bottom"
              :offset="4"
              open-delay="150"
              transition="custom-tooltip"
              :z-index="99"
            >
              <template #activator="{ props: activatorProps }">
                <AppButton
                  v-bind="activatorProps"
                  :aria-label="t('heading.hosting.containers.action.restart')"
                  class="mr-1 containers-group-btn"
                  :disabled="!!actionLoading[group.account.id] || group.containers.length === 0"
                  elevation="0"
                  :loading="actionLoading[group.account.id] === 'restart'"
                  size="small"
                  @click="confirmProjectAction(group, 'restart')"
                >
                  <v-icon
                    :class="mobile ? 'mr-0' : 'mr-1'"
                    icon="$restore"
                    size="small"
                  />
                  {{ mobile ? '' : t('heading.hosting.containers.action.restart') }}
                </AppButton>
              </template>

              <span>{{ t('heading.hosting.containers.action.restart') }}</span>
            </v-tooltip>

            <v-tooltip
              location="bottom"
              :offset="4"
              open-delay="150"
              transition="custom-tooltip"
              :z-index="99"
            >
              <template #activator="{ props: activatorProps }">
                <AppButton
                  v-bind="activatorProps"
                  :aria-label="t('heading.hosting.containers.action.stop')"
                  class="mr-1 containers-group-btn"
                  :disabled="!!actionLoading[group.account.id] || group.containers.length === 0"
                  elevation="0"
                  :loading="actionLoading[group.account.id] === 'stop'"
                  size="small"
                  @click="confirmProjectAction(group, 'stop')"
                >
                  <v-icon
                    :class="mobile ? 'mr-0' : 'mr-1'"
                    icon="$pauseLine"
                    size="small"
                  />
                  {{ mobile ? '' : t('heading.hosting.containers.action.stop') }}
                </AppButton>
              </template>

              <span>{{ t('heading.hosting.containers.action.stop') }}</span>
            </v-tooltip>

            <!-- No Down button. -->
            <v-tooltip
              location="bottom"
              :offset="4"
              open-delay="150"
              transition="custom-tooltip"
              :z-index="99"
            >
              <template #activator="{ props: activatorProps }">
                <AppButton
                  v-bind="activatorProps"
                  :aria-label="t('heading.hosting.containers.action.pull')"
                  :disabled="!!actionLoading[group.account.id] || group.containers.length === 0"
                  kind="secondary"
                  :loading="actionLoading[group.account.id] === 'pull'"
                  size="small"
                  @click="confirmProjectAction(group, 'pull')"
                >
                  <v-icon
                    :class="mobile ? 'mr-0' : 'mr-1'"
                    icon="$downloadLine"
                    size="small"
                  />
                  {{ mobile ? '' : t('heading.hosting.containers.action.pull') }}
                </AppButton>
              </template>

              <span>{{ t('heading.hosting.containers.action.pull') }}</span>
            </v-tooltip>

            <!-- The project's public URLs (its proxy rules), with the proxy routing privilege. -->
            <v-tooltip
              v-if="canManageUrls"
              location="bottom"
              :offset="4"
              open-delay="150"
              transition="custom-tooltip"
              :z-index="99"
            >
              <template #activator="{ props: activatorProps }">
                <AppButton
                  v-bind="activatorProps"
                  :aria-label="copy.publicUrls"
                  class="ml-1"
                  data-testid="containers-public-urls"
                  kind="secondary"
                  size="small"
                  @click="openPublicUrls(group)"
                >
                  <v-icon
                    :class="mobile ? 'mr-0' : 'mr-1'"
                    icon="$globe"
                    size="small"
                  />
                  {{ mobile ? '' : copy.publicUrls }}
                </AppButton>
              </template>

              <span>{{ copy.publicUrls }}</span>
            </v-tooltip>
          </v-col>
        </v-row>

        <!-- Container table: the one `DataTable` of the app; the `project` card has a test id. -->
        <DataTable
          :actions-sort="false"
          :data-testid="isProject ? 'containers-card' : undefined"
          :headers="tableHeaders"
          hide-footer
          :item-slots="['image', 'status', 'status_text', 'public_urls', 'cpu', 'memory']"
          :items="group.containers"
          :items-per-page="-1"
          :sort-by="sortOf(group).by"
          :sort-desc="sortOf(group).desc"
          table-testid="containers-table"
          @update:sort-by="setSort(group, { by: $event })"
          @update:sort-desc="setSort(group, { desc: $event })"
        >
          <!-- A long image name is cut with an ellipsis; the full name is in the tooltip. -->
          <template #item.image="{ item }">
            <span
              class="containers-image"
              :title="asContainer(item).image"
            >{{ asContainer(item).image }}</span>
          </template>

          <template #item.status="{ item }">
            <StatusLabel
              :status="stateColor(asContainer(item).status)"
              :value="asContainer(item).status"
            />
          </template>

          <!-- Uptime from the `docker ps` status (`Up 59 seconds` → `59 seconds`); the full status is in the tooltip. -->
          <template #item.status_text="{ item }">
            <span
              class="containers-uptime"
              :title="asContainer(item).status_text"
            >{{ containerUptime(asContainer(item).status_text) }}</span>
          </template>

          <!-- Public URLs of the container (a project page with the proxy routing privilege). The reason of an empty cell is in its text. -->
          <template #item.public_urls="{ item }">
            <ContainerUrlsCell
              :cell="urlsCellOf(group, asContainer(item))"
              @open="openPublicUrls(group, asContainer(item))"
            />
          </template>

          <!-- Latest CPU and memory of the container (a project page). A failed or empty metrics call shows the hyphen, without an alert. -->
          <template #item.cpu="{ item }">
            <span data-testid="containers-cpu">{{ formatCpu(metricOf(metrics, asContainer(item))) }}</span>
          </template>

          <template #item.memory="{ item }">
            <span data-testid="containers-memory">{{ formatMemory(metricOf(metrics, asContainer(item))) }}</span>
          </template>

          <!-- One Start/Stop button by the state, Restart and Logs; the loader is in the button of the running action. -->
          <template #actions="container">
            <AppButton
              :aria-label="toggleLabel(asContainer(container).status)"
              :disabled="rowBusy(group, asContainer(container)) && !rowActing(group, asContainer(container), toggleAction(asContainer(container).status))"
              kind="row-action"
              :loading="rowActing(group, asContainer(container), toggleAction(asContainer(container).status))"
              :tooltip="toggleLabel(asContainer(container).status)"
              :tooltip-offset="4"
              @click="requestServiceAction(group, asContainer(container).service, toggleAction(asContainer(container).status))"
            >
              <v-icon :icon="canStop(asContainer(container).status) ? '$pauseLine' : '$play'" />
            </AppButton>

            <AppButton
              :aria-label="t('heading.hosting.containers.service.restart')"
              :disabled="(rowBusy(group, asContainer(container)) && !rowActing(group, asContainer(container), 'restart')) || !canStop(asContainer(container).status)"
              kind="row-action"
              :loading="rowActing(group, asContainer(container), 'restart')"
              :tooltip="t('heading.hosting.containers.service.restart')"
              :tooltip-offset="4"
              @click="requestServiceAction(group, asContainer(container).service, 'restart')"
            >
              <v-icon icon="$restore" />
            </AppButton>

            <AppButton
              v-if="withPublicUrls"
              :aria-label="copy.publicUrls"
              data-testid="containers-row-public-urls"
              :disabled="!hasPublishedPorts(asContainer(container))"
              kind="row-action"
              :tooltip="copy.publicUrls"
              :tooltip-offset="4"
              @click="openPublicUrls(group, asContainer(container))"
            >
              <v-icon icon="$globe" />
            </AppButton>

            <AppButton
              :aria-label="t('heading.hosting.containers.logs.title')"
              :disabled="rowBusy(group, asContainer(container))"
              kind="row-action"
              :tooltip="t('heading.hosting.containers.logs.title')"
              :tooltip-offset="4"
              @click="openLogs(group, asContainer(container).service)"
            >
              <v-icon icon="$filetext" />
            </AppButton>
          </template>

          <template #mobile="{ item, headers: columns }">
            <MobileTableField
              :label="titleOf('service')"
              :value="asContainer(item).service"
              @sort="clickSort(group, columns[0]!)"
            />

            <MobileTableField
              :label="titleOf('image')"
              @sort="clickSort(group, columns[1]!)"
            >
              <span
                class="containers-image"
                :title="asContainer(item).image"
              >{{ asContainer(item).image }}</span>
            </MobileTableField>

            <MobileTableField :label="titleOf('status')">
              <StatusLabel
                :status="stateColor(asContainer(item).status)"
                :value="asContainer(item).status"
              />
            </MobileTableField>

            <MobileTableField
              :label="titleOf('status_text')"
              :value="containerUptime(asContainer(item).status_text)"
            />

            <MobileTableField
              v-if="withPublicUrls"
              :label="titleOf('public_urls')"
            >
              <ContainerUrlsCell
                :cell="urlsCellOf(group, asContainer(item))"
                @open="openPublicUrls(group, asContainer(item))"
              />
            </MobileTableField>

            <template v-if="withMetrics">
              <MobileTableField
                :label="titleOf('cpu')"
                :value="formatCpu(metricOf(metrics, asContainer(item)))"
              />

              <MobileTableField
                :label="titleOf('memory')"
                :value="formatMemory(metricOf(metrics, asContainer(item)))"
              />
            </template>
          </template>

          <template #no-data>
            <ContainersEmpty />
          </template>
        </DataTable>
      </div>

      <!-- `hosting` after a load without any project with containers: the same empty table as `project` (before, an empty page under the title). -->
      <DataTable
        v-if="!isProject && loaded && groups.length === 0"
        data-testid="containers-card"
        :headers="tableHeaders"
        hide-footer
        :items="[]"
        :items-per-page="-1"
        table-testid="containers-table"
      >
        <template #no-data>
          <ContainersEmpty />
        </template>
      </DataTable>

      <!-- `project` without its group (`groups` has no match, or the first load is pending): the empty table with the no-data text, or the skeleton. -->
      <DataTable
        v-if="isProject && !projectGroup"
        data-testid="containers-card"
        :headers="tableHeaders"
        hide-footer
        :items="[]"
        :items-loading="showSkeleton"
        :items-per-page="-1"
        table-testid="containers-table"
      >
        <template #no-data>
          <ContainersEmpty />
        </template>
      </DataTable>
    </v-container>

    <!-- Danger dialog of an action that stops or recreates containers: Restart, Stop All and Pull &
         Redeploy of the project, Stop and Restart of one container. No checkbox; the action runs after the click, with the loader in its
         own button. -->
    <AppDialog
      v-model="actionConfirm.open"
      overlay
      scroll-lock="mobile"
      transition="custom-dialog-transition"
    >
      <basic-modal
        :buttons="confirmButtons"
        class="card-width-560"
        color="error"
        data-testid="containers-confirm"
        icon="$alertwarning"
        :message="confirmText.message"
        :title="confirmText.title"
        @button-click="onConfirmButton"
        @modal-close="actionConfirm.open = false"
      />
    </AppDialog>

    <AppDialog
      v-model="logsModal.open"
      overlay
      scroll-lock="mobile"
      transition="custom-dialog-transition"
    >
      <!-- Only the X in the corner; Refresh (with its loader) and Close are the footer buttons of the kit modal. -->
      <basic-modal
        :buttons="logsButtons"
        class="card-width-860"
        :loading="logsModal.loading"
        :title="logsTitle"
        @button-click="onLogsButton"
        @modal-close="logsModal.open = false"
      >
        <template #custom>
          <div class="logs-dialog-body">
            <!-- Loading: the lines of a log as a skeleton, not a spinner in the middle. -->
            <log-lines-skeleton
              v-if="logsModal.loading"
              data-testid="containers-logs-skeleton"
            />

            <pre
              v-else
              class="logs-pre"
            >{{ logsModal.content || t('heading.hosting.containers.logs.empty') }}</pre>
          </div>
        </template>
      </basic-modal>
    </AppDialog>

    <!-- Public URLs of one project: its proxy rules, each removable after the danger dialog, and the form that adds one. A rule forwards a
         domain (HTTP) or a listen port of the server (TCP, UDP) to a container port of the project's app; the container port is typed, or
         picked from the published ports when the container list reports them. -->
    <AppDialog
      v-model="urlsDialog.open"
      overlay
      :persistent="urlsBusy"
      scroll-lock="mobile"
      transition="custom-dialog-transition"
    >
      <basic-modal
        :buttons="urlsButtons"
        class="card-width-640"
        data-testid="containers-urls-dialog"
        icon="$globe"
        :loading="urlsDialog.saving"
        :message="urlsDialog.container ? copy.containerIntro : copy.projectIntro"
        :title="urlsTitle"
        @button-click="onUrlsButton"
        @modal-close="urlsDialog.open = false"
      >
        <template #custom>
          <div class="urls-dialog-body">
            <AddressList v-if="urlsRules.length > 0">
              <AddressListRow
                v-for="rule in urlsRules"
                :key="rule.id"
                :address="ruleAddress(rule, serverIp)"
                :copy-label="copy.copyAddress"
                copy-test-id="containers-urls-copy"
                :copy-text="ruleAddress(rule, serverIp)"
                data-testid="containers-urls-rule"
                :href="rule.transport === 'http' ? ruleAddress(rule, serverIp) : undefined"
              >
                <template #meta>
                  {{ copy.ruleSubtitle(rule) }}
                </template>

                <template #actions>
                  <AppButton
                    :aria-label="`${copy.editUrlAria}: ${ruleAddress(rule, serverIp)}`"
                    class="urls-rule-edit"
                    data-testid="containers-urls-edit"
                    :disabled="urlsBusy"
                    kind="row-action"
                    :tooltip="copy.editUrlAria"
                    @click="startEditUrl(rule)"
                  >
                    <v-icon icon="$edit" />
                  </AppButton>

                  <AppButton
                    :aria-label="`${t('button.remove')}: ${ruleAddress(rule, serverIp)}`"
                    class="urls-rule-remove"
                    data-testid="containers-urls-remove"
                    kind="row-action"
                    :loading="urlsDialog.deletingId === rule.id"
                    :tooltip="t('button.remove')"
                    @click="confirmRemoveUrl(rule)"
                  >
                    <v-icon icon="$thrash" />
                  </AppButton>
                </template>
              </AddressListRow>
            </AddressList>

            <p
              v-else
              class="text-gray mb-4 text-start"
              data-testid="containers-urls-empty"
            >
              {{ urlsDialog.container ? copy.noContainerPublicUrls : copy.noPublicUrls }}
            </p>

            <AddressListHeading data-testid="containers-urls-form-title">
              {{ editing ? copy.editPublicUrl : copy.addPublicUrl }}

              <template
                v-if="editing"
                #actions
              >
                <AppButton
                  data-testid="containers-urls-cancel-edit"
                  kind="secondary"
                  size="small"
                  @click="stopEditUrl"
                >
                  {{ copy.cancelEdit }}
                </AppButton>
              </template>
            </AddressListHeading>

            <div
              v-if="editing"
              class="text-caption text-gray mb-3"
              data-testid="containers-urls-edit-hint"
            >
              {{ copy.editReadOnlyHint }}
            </div>

            <!-- Quick picks: the published ports of the project's containers, once the container list reports them. -->
            <div
              v-if="!urlsDialog.container && urlsQuickPorts.length > 0 && !editing"
              class="mb-3"
              data-testid="containers-urls-quick-ports"
            >
              <span
                id="containers-urls-quick-ports-label"
                class="base--text d-block mb-2"
              >{{ copy.publishedPortsLabel }}</span>

              <div
                aria-labelledby="containers-urls-quick-ports-label"
                class="d-flex flex-wrap align-center urls-quick-ports"
                role="group"
              >
                <AppButton
                  v-for="port in urlsQuickPorts"
                  :key="port"
                  kind="secondary"
                  size="small"
                  @click="pickContainerPort(port)"
                >
                  {{ port }}
                </AppButton>
              </div>
            </div>

            <div class="urls-fields">
              <div class="urls-field">
                <label
                  class="base--text mb-2"
                  for="containers-urls-container-port-input"
                >{{ copy.containerPortLabel }}</label>

                <!-- From a container row: the container port is one of the ports that container publishes. -->
                <v-select
                  v-if="urlsDialog.container"
                  id="containers-urls-container-port-input"
                  v-model="urlsForm.containerPort"
                  data-testid="containers-urls-container-port"
                  density="compact"
                  :error-messages="urlsShowErrors ? urlsErrors.containerPort ?? [] : []"
                  :items="urlsContainerPortItems"
                  variant="outlined"
                  @update:model-value="onContainerPortInput"
                />

                <v-text-field
                  v-else
                  id="containers-urls-container-port-input"
                  v-model="urlsForm.containerPort"
                  data-testid="containers-urls-container-port"
                  density="compact"
                  :error-messages="urlsShowErrors ? urlsErrors.containerPort ?? [] : []"
                  type="number"
                  variant="outlined"
                  @update:model-value="onContainerPortInput"
                />
              </div>

              <div class="urls-field">
                <label
                  class="base--text mb-2"
                  for="containers-urls-transport-input"
                >{{ copy.transportLabel }}</label>

                <v-select
                  id="containers-urls-transport-input"
                  v-model="urlsForm.transport"
                  data-testid="containers-urls-transport"
                  density="compact"
                  :disabled="editing"
                  hide-details
                  item-title="title"
                  item-value="value"
                  :items="transports"
                  variant="outlined"
                />
              </div>

              <!-- Edit mode only: the protocol the project's app speaks, and the on/off state of the rule. -->
              <template v-if="editing">
                <div
                  v-if="urlsForm.transport === 'http'"
                  class="urls-field"
                >
                  <label
                    class="base--text mb-2"
                    for="containers-urls-upstream-protocol-input"
                  >{{ copy.upstreamProtocolLabel }}</label>

                  <v-select
                    id="containers-urls-upstream-protocol-input"
                    v-model="urlsForm.upstreamProtocol"
                    data-testid="containers-urls-upstream-protocol"
                    density="compact"
                    hide-details
                    item-title="title"
                    item-value="value"
                    :items="upstreamProtocols"
                    variant="outlined"
                  />
                </div>

                <!-- A stream rule has no protocol field, so Enabled takes its own row and Listen port starts the next one in column 1. -->
                <div
                  class="urls-field justify-end"
                  :class="{ 'urls-field--wide': urlsForm.transport !== 'http' }"
                >
                  <AppSwitch
                    class="my-0 py-0"
                    data-testid="containers-urls-enabled"
                    kind="toggle"
                    :label="copy.enabledLabel"
                    :model-value="urlsForm.enabled"
                    @update:model-value="urlsForm.enabled = Boolean($event)"
                  />
                </div>
              </template>

              <div
                v-if="!editing && urlsForm.transport === 'http' && !urlsDialog.domainsLoading && urlsDialog.domainOptions.length === 0"
                class="text-caption text-error mb-2 urls-field--wide"
              >
                {{ copy.noDomain }}
              </div>

              <div
                v-if="urlsForm.transport === 'http'"
                class="urls-field urls-field--wide"
              >
                <label
                  class="base--text mb-2"
                  for="containers-urls-domain-input"
                >{{ copy.domainLabel }}</label>

                <v-select
                  id="containers-urls-domain-input"
                  v-model="urlsForm.domain"
                  data-testid="containers-urls-domain"
                  density="compact"
                  :disabled="editing || urlsDialog.domainOptions.length === 0"
                  hide-details
                  item-title="label"
                  item-value="value"
                  :items="urlsDialog.domainOptions"
                  :loading="urlsDialog.domainsLoading"
                  variant="outlined"
                />

                <div
                  class="caption urls-preview mt-1"
                  data-testid="containers-urls-preview"
                >
                  {{ copy.arrow }} {{ urlPreview }}
                </div>
              </div>

              <div class="urls-field">
                <label
                  class="base--text mb-2"
                  for="containers-urls-listen-port-input"
                >{{ copy.listenPortLabel }}</label>

                <v-text-field
                  id="containers-urls-listen-port-input"
                  v-model="urlsForm.listenPort"
                  data-testid="containers-urls-listen-port"
                  density="compact"
                  :disabled="editing"
                  :error-messages="urlsShowErrors ? urlsErrors.listenPort ?? [] : []"
                  type="number"
                  variant="outlined"
                  @update:model-value="urlsDialog.listenPortTouched = true"
                />

                <!-- TCP and UDP have no domain: the address preview sits under the listen port. -->
                <div
                  v-if="urlsForm.transport !== 'http'"
                  class="caption urls-preview mt-1"
                  data-testid="containers-urls-preview"
                >
                  {{ copy.arrow }} {{ urlPreview }}
                </div>
              </div>
            </div>
          </div>
        </template>
      </basic-modal>
    </AppDialog>
  </div>
</template>

<script lang="ts" setup>
  import type { HostingService } from '@/views/hosting/hosting.types'
  import type { ConfirmedAction, PublicUrlForm } from './containers'
  import type { Container, ContainerGroup, ProxyRule } from './containers.api'
  import type { LegacySortHeader } from '@/shared/ui/data-iterator/sort-model'
  import type { DataTableHeader } from '@/shared/ui/data-table/data-table'
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import { useTranslation } from 'i18next-vue'
  import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
  import { useDisplay } from 'vuetify'
  import { hasPrivilege, HOSTING_PRIVILEGES } from '@/entities/hosting-account/hosting-privileges'
  import { type ContainerMetric, listContainerMetrics } from '@/entities/project/project-metrics.api'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import { isPageHidden } from '@/shared/browser/page-visibility'
  import { escapeHtml } from '@/shared/format/escape-html'
  import AddressList from '@/shared/ui/address-list/AddressList.vue'
  import AddressListHeading from '@/shared/ui/address-list/AddressListHeading.vue'
  import AddressListRow from '@/shared/ui/address-list/AddressListRow.vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import AppSwitch from '@/shared/ui/buttons/AppSwitch.vue'
  import QuickActionsButton from '@/shared/ui/buttons/QuickActionsButton.vue'
  import DataTable from '@/shared/ui/data-table/DataTable.vue'
  import MobileTableField from '@/shared/ui/data-table/MobileTableField.vue'
  import { cancelButton } from '@/shared/ui/modal/action-modal'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'
  import LogLinesSkeleton from '@/shared/ui/skeletons/LogLinesSkeleton.vue'
  import StatusLabel from '@/shared/ui/status-label/StatusLabel.vue'
  import PageTitle from '@/shared/ui/title-row/PageTitle.vue'
  import { canStop, confirmCopy, confirmedProjectAction, confirmedServiceAction, containerHeaders, containerPublishedPorts, containerRules, CONTAINERS_COPY, containerUptime, formatCpu, formatMemory, isGroupActing, metricOf, parsePort, previewPublicUrl, projectActions, projectRules, PUBLIC_URL_TRANSPORTS, publicUrlErrors, publicUrlFormFromRule, publicUrlPayload, publicUrlsCell, publicUrlUpdatePayload, publishedPorts, ruleAddress, serviceKey, stateColor, unmatchedRules } from './containers'
  import { scopeGroups } from './containers-scope'
  import { containerLogs, createProxyRule, deleteProxyRule, listContainerGroups, listDomains, listProxyRules, projectAction, serviceAction, updateProxyRule } from './containers.api'
  import ContainersEmpty from './ContainersEmpty.vue'
  import ContainerUrlsCell from './ContainerUrlsCell.vue'

  const props = withDefaults(defineProps<{
    service: HostingService
    variant?: 'hosting' | 'project'
    /** `project` only: the server IP from the instance. */
    serverIp?: string | null
    /** `project` only: the project's id. With it the table shows the latest CPU and memory of each container. */
    instanceId?: number
  }>(), {
    variant: 'hosting',
    serverIp: undefined,
    instanceId: undefined,
  })

  const isProject = computed(() => props.variant === 'project')
  // The metrics routes belong to one project, so the CPU and Memory columns exist on the project page only.
  const withMetrics = computed(() => isProject.value && props.instanceId !== undefined)

  const { t } = useTranslation()
  const { mobile } = useDisplay()
  const alerts = useAlertsStore()

  const loading = ref(false)
  const groups = ref<ContainerGroup[]>([])
  // A list has come back at least once: the `hosting` empty table waits for it, so it does not flash before the first GET.
  const loaded = ref(false)
  // `project` shows the one group of the project; `hosting` shows every account.
  const projectGroup = computed<ContainerGroup | null>(() => groups.value[0] ?? null)
  // The Actions menu above the `project` table is disabled while the project has no container.
  const hasProjectContainers = computed(() => (projectGroup.value?.containers.length ?? 0) > 0)
  // `project` skeleton on the first load only, so a reload or a poll with groups on screen keeps the rows.
  const showSkeleton = computed(() => isProject.value && loading.value && groups.value.length === 0)
  const tableGroups = computed<ContainerGroup[]>(() => {
    if (!isProject.value) {
      return groups.value
    }
    return projectGroup.value ? [projectGroup.value] : []
  })
  // The proxy rules of the service (with the proxy routing privilege only); the Public URLs dialog shows those of its project.
  const proxyRules = ref<ProxyRule[]>([])
  // The latest sample of each container of the project, matched by container name. Empty when the call fails.
  const metrics = ref<ContainerMetric[]>([])
  // Keyed by account id (project actions) and by `serviceKey` (container actions). Filled by the action handlers.
  const actionLoading = ref<Record<number, string | undefined>>({})
  // The running action of a container (`start`, `stop`, `restart`): its button shows the loader, the other buttons of the row are disabled.
  const serviceLoading = ref<Record<string, string | undefined>>({})
  // The danger dialog: `target` is the action that runs on Confirm, on the containers of `group`. Both stay set after the dialog
  // closes, so its text does not change during the closing transition.
  const actionConfirm = ref<{ open: boolean, group: ContainerGroup | null, target: ConfirmedAction | null }>({ open: false, group: null, target: null })
  // The Logs dialog. The account and the service are kept so that its refresh asks for the same container.
  const logsModal = ref<{ open: boolean, loading: boolean, accountId: number | null, service: string, content: string }>({
    open: false,
    loading: false,
    accountId: null,
    service: '',
    content: '',
  })
  // The Public URLs dialog of one project (`group`). The rules it lists follow `proxyRules`, so a reload updates them.
  const urlsDialog = ref<{
    open: boolean
    saving: boolean
    deletingId: number | null
    /** The rule the form edits; `null` means the form adds a rule. */
    editingId: number | null
    group: ContainerGroup | null
    /** Opened from a container row: the dialog shows the rules of this container only. `null` for the project dialog. */
    container: Container | null
    domainOptions: { label: string, value: string }[]
    domainsLoading: boolean
    /** The domain the Add form starts with (the primary one, else the first); the form goes back to it after an edit. */
    defaultDomain: string | null
    /** The listen port was typed: it no longer follows the container port. */
    listenPortTouched: boolean
    /** An Add was tried: the field errors show from then on. */
    submitted: boolean
  }>({
    open: false,
    saving: false,
    deletingId: null,
    editingId: null,
    group: null,
    container: null,
    domainOptions: [],
    domainsLoading: false,
    defaultDomain: null,
    listenPortTouched: false,
    submitted: false,
  })
  const urlsForm = ref<PublicUrlForm>({ containerPort: '', transport: 'http', listenPort: '', domain: null, enabled: true })
  const transports = PUBLIC_URL_TRANSPORTS.map(item => ({ ...item }))
  const upstreamProtocols = [{ title: 'HTTP', value: 'http' }, { title: 'HTTPS', value: 'https' }]
  const editing = computed(() => urlsDialog.value.editingId !== null)
  // The container of a row dialog as the last list has it (a poll may have changed its ports), else the one the dialog opened with.
  const urlsContainer = computed<Container | null>(() => {
    const opened = urlsDialog.value.container
    if (!opened) {
      return null
    }
    return groups.value.flatMap(group => group.containers).find(item => item.name === opened.name) ?? opened
  })
  const urlsRules = computed(() => {
    const username = urlsDialog.value.group?.account.username
    return urlsContainer.value ? containerRules(proxyRules.value, username, urlsContainer.value) : projectRules(proxyRules.value, username)
  })
  const urlsContainerPortItems = computed(() => (urlsContainer.value ? containerPublishedPorts(urlsContainer.value) ?? [] : []).map(port => ({ title: String(port), value: String(port) })))
  const urlsQuickPorts = computed(() => publishedPorts(urlsDialog.value.group?.containers ?? []))
  const urlsErrors = computed(() => publicUrlErrors(urlsForm.value))
  // A field error shows once the field has a value or an Add was tried, so an empty form opens without red text.
  const urlsShowErrors = computed(() => urlsDialog.value.submitted || urlsForm.value.containerPort !== '' || urlsForm.value.listenPort !== '')
  // The preview under the form: an HTTP URL (https only on 443, the dash without a domain) or the server address of a stream.
  const urlPreview = computed(() => previewPublicUrl(urlsForm.value.transport, urlsForm.value.domain, parsePort(urlsForm.value.listenPort), serverIp.value))
  // A rule is being added or deleted: the dialog is persistent and a second request is not started.
  const urlsBusy = computed(() => urlsDialog.value.saving || urlsDialog.value.deletingId !== null)

  // The rules are asked, and Public URLs is offered, only with this privilege.
  const canManageUrls = computed(() => hasPrivilege(props.service, HOSTING_PRIVILEGES.MANAGE_PROXY_ROUTING))
  // The Public URLs column and the globe of a row: a project page with the privilege.
  const withPublicUrls = computed(() => isProject.value && canManageUrls.value)
  // The shared Public URLs button of the title is the fallback: a container whose ports are unknown (its URLs cannot be matched), or a rule that
  // belongs to no container.
  const showSharedUrlsButton = computed(() => {
    const group = projectGroup.value
    if (!withPublicUrls.value || !group) {
      return false
    }
    // No container (before the first deploy, a stopped project): no row has a globe, so the button is the only way to add a URL.
    return group.containers.length === 0
      || group.containers.some(item => containerPublishedPorts(item) === null)
      || unmatchedRules(proxyRules.value, group.account.username, group.containers).length > 0
  })
  function urlsCellOf (group: ContainerGroup, container: Container) {
    return publicUrlsCell(proxyRules.value, group.account.username, container, serverIp.value)
  }
  // The globe of a row needs at least one published port.
  function hasPublishedPorts (container: Container): boolean {
    return (containerPublishedPorts(container)?.length ?? 0) > 0
  }
  // The server IP: the first address of the first server account (`hosting`); in `project` it comes from the instance (prop).
  const serverIp = computed(() => isProject.value
    ? (props.serverIp ?? null)
    : (props.service.server_accounts[0]?.ipv4_addresses?.[0] ?? null))
  // `containerHeaders` yields `{ title, key, sortable, align }` columns; the table takes them as sort headers with the title as label.
  const tableHeaders = computed<DataTableHeader[]>(() => containerHeaders(key => t(key), withMetrics.value, withPublicUrls.value).map(column => ({
    text: column.key.toLowerCase(),
    label: column.title,
    value: column.key,
    sortable: column.sortable,
    align: column.align,
  })))
  // The mobile card reads its labels by column key, so an optional column does not move the others.
  const columnTitles = computed(() => Object.fromEntries(tableHeaders.value.map(column => [String(column.value), String(column.label ?? '')])) as Record<string, string>)
  function titleOf (key: string): string {
    return columnTitles.value[key] ?? ''
  }
  // The sort of each table (the v-for renders one table per group): a click on a sortable header sorts by it, a second one flips the direction.
  const sorts = reactive<Record<number, { by: LegacySortHeader | false, desc: boolean }>>({})
  // Reading does not write (the template calls it while rendering); the entry of a group is made by its first sort.
  function sortOf (group: ContainerGroup): { by: LegacySortHeader | false, desc: boolean } {
    return sorts[group.account.id] ?? { by: false, desc: false }
  }
  function setSort (group: ContainerGroup, change: Partial<{ by: LegacySortHeader | false, desc: boolean }>): void {
    sorts[group.account.id] = { ...sortOf(group), ...change }
  }
  // The label of a mobile field sorts as the header of the desktop table does.
  function clickSort (group: ContainerGroup, header: LegacySortHeader): void {
    const sort = sortOf(group)
    if (sort.by && sort.by.value === header.value) {
      setSort(group, { desc: !sort.desc })
    } else {
      setSort(group, { by: header })
    }
  }
  const copy = CONTAINERS_COPY
  // The footers and titles of the three dialogs (kit `BasicModal`). The spinner uses `loading`, not `submitting`: Cancel and X stay clickable
  // while a request runs, as before. Labels are computed, so they follow a language change.
  const closeButton = computed<ModalButton>(() => ({ id: 'close', label: t('button.close'), type: 'cancel', color: 'normal', customClass: 'cancel-btn' }))
  const confirmText = computed(() => confirmCopy(actionConfirm.value.target, t))
  const confirmButtons = computed<ModalButton[]>(() => [
    { id: 'confirm', label: confirmText.value.button, color: 'error' },
    cancelButton(t),
  ])
  const urlsButtons = computed<ModalButton[]>(() => [
    { id: 'add', label: editing.value ? copy.saveUrl : copy.addUrl, color: 'primary', disabled: urlsDialog.value.deletingId !== null },
    cancelButton(t),
  ])
  const logsButtons = computed<ModalButton[]>(() => [
    { id: 'refresh', label: t('button.refresh'), color: 'primary' },
    closeButton.value,
  ])

  function onLogsButton (id: string): void {
    if (id === 'refresh') {
      void refreshLogs()
      return
    }
    logsModal.value.open = false
  }

  // `BasicModal` renders the title as HTML: the service and project names are escaped.
  const logsTitle = computed(() => `${t('heading.hosting.containers.logs.title')}: ${escapeHtml(logsModal.value.service)}`)
  const urlsTitle = computed(() => {
    if (urlsDialog.value.container) {
      return escapeHtml(copy.containerDialogTitle(urlsDialog.value.container.service))
    }
    const account = urlsDialog.value.group?.account
    return escapeHtml(account ? `${copy.publicUrls} (${account.domain || account.username})` : copy.publicUrls)
  })

  // Confirm closes the dialog and runs the action, whose loader is in its own button; Cancel and X only close it.
  function onConfirmButton (id: string): void {
    const { group, target } = actionConfirm.value
    actionConfirm.value.open = false
    if (id !== 'confirm' || !group || !target) {
      return
    }
    if (target.scope === 'url') {
      void deletePublicUrl(target.rule)
    } else if (target.scope === 'project') {
      void doProjectAction(group, target.action)
    } else {
      void doServiceAction(group, target.service, target.action)
    }
  }

  function onUrlsButton (id: string): void {
    if (id === 'add') {
      void (editing.value ? savePublicUrl() : addPublicUrl())
      return
    }
    urlsDialog.value.open = false
  }
  // The list reloads silently this often while the page is visible; it replaces the legacy Refresh button.
  const POLL_INTERVAL_MS = 15_000
  // Every load takes a ticket: only the newest answer is written (see `loadAll`).
  let loadTicket = 0
  let logsTicket = 0
  let metricsLoading = false
  let refreshTimer: ReturnType<typeof setInterval> | undefined

  function asContainer (item: unknown): Container {
    return item as Container
  }

  /**
   * The CPU and memory cells load apart from the list, so a slow metrics call does not hold the rows back. Only one call runs at a time:
   * a load that starts while one is running asks nothing, so the answer of a call slower than the poll is still written. A failed call is
   * not an error of the page: the cells show the hyphen.
   */
  function loadMetrics (): void {
    if (!withMetrics.value || metricsLoading) {
      return
    }
    metricsLoading = true
    listContainerMetrics(props.instanceId!)
      .catch((): ContainerMetric[] => [])
      .then(next => {
        metrics.value = next
      })
      .finally(() => {
        metricsLoading = false
      })
  }

  /**
   * A silent load (the poll) shows no spinner and no alert. The rules are asked only with the privilege and their error is dropped. The
   * answer of an older load is not written; `loading` is reset by a non-silent load whatever its ticket, so a poll that overtakes it
   * cannot leave the spinner on.
   */
  async function loadAll (silent = false): Promise<void> {
    const ticket = ++loadTicket
    const serviceId = props.service.id
    const accountId = isProject.value ? props.service.server_accounts[0]?.id : undefined
    if (!silent) {
      loading.value = true
    }
    loadMetrics()
    try {
      const [nextGroups, nextRules] = await Promise.all([
        accountId === undefined ? listContainerGroups(serviceId) : listContainerGroups(serviceId, accountId),
        canManageUrls.value ? listProxyRules(serviceId).catch((): ProxyRule[] => []) : Promise.resolve<ProxyRule[]>([]),
      ])
      if (ticket === loadTicket) {
        // `project`: a panel that ignores `account` lists every project of the user; keep this one.
        groups.value = isProject.value ? scopeGroups(nextGroups, accountId) : nextGroups
        proxyRules.value = nextRules
        loaded.value = true
      }
    } catch (error) {
      if (!silent) {
        alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
      }
    } finally {
      if (!silent) {
        loading.value = false
      }
    }
  }

  /**
   * The spinner sits on the clicked button and the whole group is disabled while the
   * request runs. A success reloads the groups without the full spinner; a failure raises an alert.
   */
  async function doProjectAction (group: ContainerGroup, action: string): Promise<void> {
    const accountId = group.account.id
    actionLoading.value[accountId] = action
    try {
      await projectAction(props.service.id, accountId, action)
      await loadAll()
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      actionLoading.value[accountId] = undefined
    }
  }

  // A project action that stops or recreates containers opens the confirmation dialog; Start All runs at once.
  function confirmProjectAction (group: ContainerGroup, action: string): void {
    const target = confirmedProjectAction(action)
    if (!target) {
      void doProjectAction(group, action)
      return
    }
    actionConfirm.value = { open: true, group, target }
  }

  // The same for one container: Stop and Restart ask first, Start runs at once.
  function requestServiceAction (group: ContainerGroup, service: string, action: string): void {
    const target = confirmedServiceAction(service, action)
    if (!target) {
      void doServiceAction(group, service, action)
      return
    }
    actionConfirm.value = { open: true, group, target }
  }

  // `project` Actions menu: the items of the one group; `isActing` as in the legacy code.
  const menuActions = computed(() => projectActions(t))
  function isActing (action?: string): boolean {
    return isGroupActing(actionLoading.value, projectGroup.value?.account.id ?? null, action)
  }

  // An item of the menu runs its action on the one group, after the confirmation for Restart, Stop All and Pull & Redeploy.
  function onProjectActionSelect (id: string): void {
    const group = projectGroup.value
    if (!group) {
      return
    }
    confirmProjectAction(group, id)
  }

  /**
   * The spinner sits on the one container; its buttons and the project buttons are disabled
   * while the request runs.
   */
  /** A project action or an action of this container is running. */
  function rowBusy (group: ContainerGroup, container: Container): boolean {
    return !!actionLoading.value[group.account.id] || !!serviceLoading.value[serviceKey(group.account.id, container.service)]
  }

  /** `action` of this container is running (its button shows the loader). */
  function rowActing (group: ContainerGroup, container: Container, action: string): boolean {
    return serviceLoading.value[serviceKey(group.account.id, container.service)] === action
  }

  /** The one Start/Stop button: a running (or restarting) container stops, any other starts. */
  function toggleAction (state: string): 'start' | 'stop' {
    return canStop(state) ? 'stop' : 'start'
  }

  function toggleLabel (state: string): string {
    return t(`heading.hosting.containers.service.${toggleAction(state)}`)
  }

  async function doServiceAction (group: ContainerGroup, service: string, action: string): Promise<void> {
    const key = serviceKey(group.account.id, service)
    if (serviceLoading.value[key]) {
      return
    }
    serviceLoading.value[key] = action
    try {
      await serviceAction(props.service.id, group.account.id, service, action)
      await loadAll()
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      serviceLoading.value[key] = undefined
    }
  }

  // The dialog opens with the spinner and then asks for the log.
  async function openLogs (group: ContainerGroup, service: string): Promise<void> {
    logsModal.value = { open: true, loading: true, accountId: group.account.id, service, content: '' }
    await refreshLogs()
  }

  /**
   * A failed request writes the error text into the log block and raises no alert.
   * Only the newest request writes (a late log of an earlier container or refresh is dropped), as `loadAll` does.
   */
  async function refreshLogs (): Promise<void> {
    const { accountId, service } = logsModal.value
    if (accountId === null) {
      return
    }
    const ticket = ++logsTicket
    logsModal.value.loading = true
    let content: string
    try {
      content = await containerLogs(props.service.id, accountId, service)
    } catch {
      content = t('heading.hosting.containers.logs.error')
    }
    if (ticket === logsTicket) {
      logsModal.value.content = content
      logsModal.value.loading = false
    }
  }

  /**
   * The dialog opens at once with the project's rules and the domain select loading; the domains of the account are asked after that,
   * and a failure only leaves the select without options (a TCP or UDP URL needs none).
   */
  async function openPublicUrls (group: ContainerGroup, container: Container | null = null): Promise<void> {
    urlsDialog.value = {
      open: true,
      saving: false,
      deletingId: null,
      editingId: null,
      group,
      container,
      domainOptions: [],
      domainsLoading: true,
      defaultDomain: null,
      listenPortTouched: false,
      submitted: false,
    }
    urlsForm.value = emptyForm('http', null)
    // The dialog object is kept: a later open replaces `urlsDialog.value`, and a slow answer for this account must not reach it.
    const dialog = urlsDialog.value
    const form = urlsForm.value

    try {
      const domainItems = (await listDomains(group.account.id))
        .filter((item): item is { domain: string } => !!item.domain)
        .map(item => ({ label: item.domain, value: item.domain }))
      dialog.domainOptions = domainItems
      // The account's primary domain when it is in the list, else the first one.
      const primary = group.account.domain
      form.domain = (primary && domainItems.some(item => item.value === primary) ? primary : null)
        || (domainItems.length > 0 ? domainItems[0].value : null)
      dialog.defaultDomain = form.domain
    } catch {
      dialog.domainOptions = []
    } finally {
      dialog.domainsLoading = false
    }
  }

  /**
   * The Add form as it opens. From a container row the container port is the first port that container publishes and the listen port is its
   * default; the project dialog starts with both empty.
   */
  function emptyForm (transport: PublicUrlForm['transport'], domain: string | null): PublicUrlForm {
    const container = urlsContainer.value
    const containerPort = container ? String(containerPublishedPorts(container)?.[0] ?? '') : ''
    return { containerPort, transport, listenPort: container ? defaultListenPort(transport, containerPort) : '', domain, enabled: true }
  }

  /** From a container row: 443 for an HTTP URL, the container port for a TCP or UDP stream. */
  function defaultListenPort (transport: PublicUrlForm['transport'], containerPort: string): string {
    return transport === 'http' ? '443' : containerPort
  }

  /**
   * Until the listen port is typed, it follows the container port (the legacy default: the same port outside as inside). From a container
   * row it is 443 for HTTP and follows the container port for a stream.
   */
  function onContainerPortInput (value: string): void {
    if (!urlsDialog.value.listenPortTouched) {
      urlsForm.value.listenPort = urlsDialog.value.container ? defaultListenPort(urlsForm.value.transport, value) : value
    }
  }

  // A change of the protocol in a container dialog moves the default listen port too, until it is typed.
  watch(() => urlsForm.value.transport, transport => {
    const dialog = urlsDialog.value
    if (dialog.container && !editing.value && !dialog.listenPortTouched) {
      urlsForm.value.listenPort = defaultListenPort(transport, urlsForm.value.containerPort)
    }
  })

  // A poll may drop the port the select shows: the form goes back to the first port that is still published, so Add never sends a port the
  // container no longer publishes. A rule that is being edited keeps its port.
  watch(urlsContainerPortItems, items => {
    const dialog = urlsDialog.value
    if (!dialog.open || !dialog.container || editing.value || items.length === 0 || items.some(item => item.value === urlsForm.value.containerPort)) {
      return
    }
    urlsForm.value.containerPort = items[0]!.value
    onContainerPortInput(items[0]!.value)
  })

  /** A quick pick fills the container port as typing it would. */
  function pickContainerPort (port: number): void {
    urlsForm.value.containerPort = String(port)
    onContainerPortInput(String(port))
  }

  /**
   * A form with an error shows it and sends nothing. The alert comes first, then the reload; the dialog stays open with the new rule
   * listed and the ports emptied. A failure keeps the form.
   */
  async function addPublicUrl (): Promise<void> {
    const dialog = urlsDialog.value
    // A request is already running (Enter on the focused button still clicks it while it shows the spinner).
    if (dialog.saving || dialog.deletingId !== null || !dialog.group) {
      return
    }
    dialog.submitted = true
    const payload = publicUrlPayload(urlsForm.value, dialog.group.account.username)
    if (!payload) {
      if (urlsErrors.value.domain && !urlsErrors.value.containerPort && !urlsErrors.value.listenPort) {
        alerts.addAlert({ success: false, errorMessage: urlsErrors.value.domain })
      }
      return
    }

    dialog.saving = true
    try {
      await createProxyRule(props.service.id, payload)
      alerts.addAlert({ success: true, successMessage: copy.publicUrlAdded })
      await loadAll()
      urlsForm.value = emptyForm(urlsForm.value.transport, urlsForm.value.domain)
      dialog.listenPortTouched = false
      dialog.submitted = false
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      dialog.saving = false
    }
  }

  /** The pencil of a rule fills the form with its values; the domain and the listen port stay as they are. */
  function startEditUrl (rule: ProxyRule): void {
    const dialog = urlsDialog.value
    if (dialog.saving || dialog.deletingId !== null) {
      return
    }
    dialog.editingId = rule.id
    dialog.submitted = false
    urlsForm.value = publicUrlFormFromRule(rule)
  }

  /** Back to the Add form, empty as when the dialog opened (with the default domain, not the one of the rule that was edited). */
  function stopEditUrl (): void {
    const dialog = urlsDialog.value
    dialog.editingId = null
    dialog.submitted = false
    dialog.listenPortTouched = false
    urlsForm.value = emptyForm('http', dialog.defaultDomain)
  }

  /** The Save of the edit mode: the same alert and reload as Add; the dialog stays open and goes back to the Add form. */
  async function savePublicUrl (): Promise<void> {
    const dialog = urlsDialog.value
    const ruleId = dialog.editingId
    if (dialog.saving || dialog.deletingId !== null || !dialog.group || ruleId === null) {
      return
    }
    dialog.submitted = true
    const payload = publicUrlUpdatePayload(urlsForm.value, dialog.group.account.username)
    if (!payload) {
      return
    }

    dialog.saving = true
    try {
      await updateProxyRule(props.service.id, ruleId, payload)
      alerts.addAlert({ success: true, successMessage: copy.publicUrlUpdated })
      await loadAll()
      stopEditUrl()
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      dialog.saving = false
    }
  }

  // The trash icon of a rule asks first: the danger dialog opens over the URLs dialog, and its Remove deletes the rule.
  function confirmRemoveUrl (rule: ProxyRule): void {
    const dialog = urlsDialog.value
    if (!dialog.group || dialog.saving || dialog.deletingId !== null) {
      return
    }
    actionConfirm.value = {
      open: true,
      group: dialog.group,
      target: { scope: 'url', rule, url: ruleAddress(rule, serverIp.value), service: dialog.group.account.username },
    }
  }

  /** After the confirmation: alert, then reload. The URLs dialog stays open and lists the project's rules without the removed one. */
  async function deletePublicUrl (rule: ProxyRule): Promise<void> {
    const dialog = urlsDialog.value
    if (dialog.saving || dialog.deletingId !== null) {
      return
    }
    dialog.deletingId = rule.id
    try {
      await deleteProxyRule(props.service.id, rule.id)
      alerts.addAlert({ success: true, successMessage: copy.publicUrlRemoved })
      // Without the removed rule also when the reload fails (its alert is up and the old list stays).
      proxyRules.value = proxyRules.value.filter(item => item.id !== rule.id)
      if (dialog.editingId === rule.id) {
        stopEditUrl()
      }
      await loadAll()
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      dialog.deletingId = null
    }
  }

  onMounted(() => {
    void loadAll()
    refreshTimer = setInterval(() => {
      // A hidden tab skips the refresh.
      if (!isPageHidden()) {
        void loadAll(true)
      }
    }, POLL_INTERVAL_MS)
  })

  onBeforeUnmount(() => {
    clearInterval(refreshTimer)
  })
</script>

<style lang="scss" scoped src="@/views/hosting/hosting-screen.scss"></style>

<style lang="scss" scoped>
@use 'sass:map';
@use '@/app/styles/legacy/tokens/variables' as v;

.container {
  max-width: 100%;
}

// `hosting` group header: the V2 small contained buttons use the V2 button surface (#F5F5F5), the title `subtitle-1` has a 28px line.
.containers-group-btn {
  background-color: var(--v-btn-surface);
}

.containers-group-title {
  line-height: 1.75rem;
}

// A long image name (`registry/owner/name:tag`) stays on one line and is cut with an ellipsis.
.containers-image {
  display: block;
  max-width: 240px;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.containers-uptime {
  white-space: nowrap;
}

// Legacy `<v-card-text style="max-height: 60vh; overflow-y: auto;">` (Logs dialog).
.logs-dialog-body {
  max-height: 60vh;
  overflow-y: auto;
}

// Legacy `<v-card-text style="max-height: 70vh; overflow-y: auto;">` (Public URLs dialog).
.urls-dialog-body {
  max-height: 70vh;
  overflow-y: auto;
}

// The quick picks sit side by side, 6px apart.
.urls-quick-ports {
  gap: 6px;
}

// Two columns like the Public address form, one under 600px. A wide field takes the whole row.
.urls-fields {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0 16px;
  align-items: start;

  @media (max-width: 599px) {
    grid-template-columns: 1fr;
  }
}

.urls-field {
  min-width: 0;
  margin-bottom: 16px;
  display: flex;
  flex-direction: column;
}

.urls-field--wide {
  grid-column: 1 / -1;
}

.urls-preview {
  color: var(--v-text-darken1);
}

// A dark console block in both themes.
.logs-pre {
  font-family: monospace;
  font-size: 12px;
  white-space: pre-wrap;
  word-break: break-all;
  background: map.get(v.$log-console, bg);
  color: map.get(v.$log-console, text);
  padding: 16px;
  border-radius: 4px;
  margin: 0;
}
</style>
