<template>
  <div
    class="table-item table-item--name item--title"
    :class="main ? 'group-start' : ''"
  >
    <template v-if="main">
      <div class="item item--main">
        <component
          :is="item.hasInstallFailed() ? 'span' : RouterLink"
          :to="item.hasInstallFailed() ? undefined : spaPath(`${item.id}/general`)"
        >
          <instance-avatar
            :documentation-link="documentationLink"
            :install-failed="item.hasInstallFailed()"
            :instance="item"
            :preview-offered="offered.preview"
            :size="40"
            @cancel-installation="emit('cancel-installation', item)"
            @dns-propagation-in-progress="isDnsPropagationInProgress = true"
            @restart-installation="restartInstall"
            @show-import-details="emit('show-import-details', item)"
          />
        </component>

        <div class="item__title-box">
          <div class="d-flex align-center">
            <component
              :is="!item.hasInstallInProgress() ? RouterLink : 'div'"
              class="d-flex align-center flex-wrap mw-100 item__title-row"
              :to="item.isActive ? spaPath(`${item.id}/general`) : ''"
            >
              <h6
                class="item__title text-truncate"
                data-testid="instance-table-title"
              >
                {{ item.title }}
              </h6>

              <SuspendChip
                v-if="isSuspended"
                class="ml-2 item__chip"
                data-testid="instance-table-suspend-chip"
              />

              <RunningWithErrorsChip
                v-else-if="item.runningWithErrors"
                class="ml-2 item__chip"
                data-testid="instance-table-running-with-errors"
                :warnings="item.statusWarnings"
              />
            </component>

            <v-menu
              v-if="item.hasInstallFailed() && !isImportFailed"
              center
              :close-on-content-click="false"
              location="bottom"
              :max-width="292"
              :offset="[38, 0]"
              open-delay="150"
              open-on-hover
              transition="custom-tooltip"
            >
              <template #activator="{ props: activatorProps }">
                <div v-bind="activatorProps">
                  <v-icon
                    class="ml-2 item__tooltip item__tooltip--failed"
                    color="error"
                    icon="$alertcircle"
                    size="16"
                  />
                </div>
              </template>

              <span>
                <div class="item__tooltip-content py-3 px-4 mb-0 p-sm text-center">
                  {{ t('message.status.instanceInstall.failed') }}
                  <a
                    class="text-underline text-info"
                    @click.stop.prevent="restartInstall"
                  >{{ t('button.try') }}</a>

                  <FailureReasons
                    class="mt-2 text-left"
                    data-testid="instance-table-failure-reasons"
                    :reasons="item.statusWarnings"
                  />
                </div>
              </span>
            </v-menu>
          </div>

          <a
            class="item__url instance-domain-link p-4"
            data-testid="instance-table-url"
            :href="item.url"
            @click="accessDetails.interceptLink($event, item)"
          >{{ item.url }}</a>

          <preview-site-button
            v-if="session.home?.app?.integrations?.preview_site_provider_enabled && isDnsPropagationInProgress"
            :instance="item"
          />
        </div>
      </div>
    </template>

    <template v-else>
      <div class="item">
        <div class="item__title-box">
          <!-- A failed staging copy has no page to open (as its card indicator): the name is not a link, and the error icon says why. -->
          <component
            :is="subinstanceFailed ? 'div' : RouterLink"
            :class="subinstanceFailed ? 'd-flex align-center' : ''"
            :to="subinstanceFailed ? undefined : spaPath(`${item.subinstance!.id}/general`)"
          >
            <p class="mb-0 p-2 font-weight-600 item__title">
              <v-tooltip
                location="bottom"
                open-delay="150"
                transition="custom-tooltip"
              >
                <template #activator="{ props: activatorProps }">
                  <div
                    class="d-inline"
                    v-bind="activatorProps"
                  >
                    <label-chip
                      class="subinstance-label"
                      data-testid="instance-table-sub-label"
                      :item="{ title: item.subinstance!.subinstanceLabel, color: 'info' }"
                      xsmall
                    />
                  </div>
                </template>

                <span>
                  {{ t('message.instance.hasSubinstance', { label: item.subinstance!.subinstanceLabel }) }}
                </span>
              </v-tooltip>
              {{ item.subinstance!.title }}
            </p>

            <v-menu
              v-if="subinstanceFailed"
              center
              :close-on-content-click="false"
              location="bottom"
              :max-width="292"
              open-delay="150"
              open-on-hover
              transition="custom-tooltip"
            >
              <template #activator="{ props: activatorProps }">
                <div
                  data-testid="instance-table-sub-failed"
                  v-bind="activatorProps"
                >
                  <v-icon
                    :aria-label="t('message.status.failed')"
                    class="ml-2 item__tooltip item__tooltip--failed"
                    color="error"
                    icon="$alertcircle"
                    size="16"
                  />
                </div>
              </template>

              <span>
                <div class="item__tooltip-content py-3 px-4 mb-0 p-sm text-center">
                  {{ t('message.status.staging.failed') }}

                  <FailureReasons
                    class="mt-2 text-left"
                    data-testid="instance-table-sub-failure-reasons"
                    :reasons="item.subinstance!.statusWarnings"
                  />
                </div>
              </span>
            </v-menu>
          </component>

          <a
            class="item__url p-4 instance-domain-link"
            :href="item.subinstance!.url"
            @click="accessDetails.interceptLink($event, item.subinstance)"
          >{{ item.subinstance!.url }}</a>
        </div>
      </div>
    </template>
  </div>
</template>

<script lang="ts" setup>
  // app-lite builds the links with `$spaResourcePath`.
  import type { InstanceResource } from '@/entities/project/instance-resource'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref } from 'vue'
  import { RouterLink } from 'vue-router'
  import PreviewSiteButton from '@/views/projects/PreviewSiteButton.vue'
  import { useAccessDetailsPopupStore } from '@/entities/project/access-details-popup.store'
  import FailureReasons from '@/entities/project/ui/FailureReasons.vue'
  import InstanceAvatar from '@/entities/project/ui/InstanceAvatar.vue'
  import RunningWithErrorsChip from '@/entities/project/ui/RunningWithErrorsChip.vue'
  import SuspendChip from '@/entities/project/ui/SuspendChip.vue'
  import { useSessionStore } from '@/shared/session/session.store'
  import { useCapabilities } from '@/shared/session/use-capabilities'
  import { useSpaResourcePath } from '@/shared/session/use-spa-resource-path'
  import LabelChip from '@/shared/ui/labels/LabelChip.vue'

  // The sub-row passes `{ ...item, subinstance }`.
  const props = withDefaults(defineProps<{
    item: InstanceResource & { subinstance?: InstanceResource }
    main?: boolean
    index?: number
  }>(), {
    main: false,
    index: undefined,
  })

  const emit = defineEmits<{
    'restart-installation': [instance: InstanceResource]
    'cancel-installation': [instance: InstanceResource]
    'show-import-details': [instance: InstanceResource]
  }>()

  const { t } = useTranslation()
  const session = useSessionStore()
  const { spaPath } = useSpaResourcePath()
  // A click on a project's address shows its access details popup first, when it has one (a staging only its own).
  const accessDetails = useAccessDetailsPopupStore()

  const isDnsPropagationInProgress = ref(false)
  const offered = useCapabilities()
  const documentationLink = computed(() => String(session.home?.app?.documentation_link ?? ''))

  const isSuspended = computed(() => props.item.service_status === 'suspended' || props.item.service_status === 'cancelled')

  // The sub-row's staging copy failed (its copy, or the project it belongs to, could not be made).
  const subinstanceFailed = computed(() => Boolean(props.item.subinstance && (props.item.subinstance.hasInstallFailed() || props.item.subinstance.failed)))

  const isImportFailed = computed(() => props.item.hasInstallFailed() && props.item.import_details !== null)

  // Legacy also did `$root.$emit('instance-retry-install', item)` next to the emit, so a retry ran twice. The host raises the
  // bus event from this one emit.
  function restartInstall (): void {
    emit('restart-installation', props.item)
  }
</script>

<style lang="scss" scoped>
@use 'sass:map';
@use '@/app/styles/legacy/tokens/variables' as v;

.table-item {
  padding-left: 0;
}

.item {
  max-width: 100%;
  width: 100%;

  &__title {
    color: map.get(v.$text, headings);
    transition: color 0.24s ease;

    &:hover {
      color: map.get(v.$primary, darken1);
    }
  }

  &__title-box {
    max-width: calc(100% - 40px);

    > a {
      text-overflow: ellipsis;
      overflow: hidden;
      white-space: nowrap;
    }
  }

  &:not(.item--main) {
    margin-left: 56px;
    position: relative;

    &::after {
      content: "";
      position: absolute;
      border-bottom: 1px solid var(--v-gray-lighten3);
      border-left: 1px solid var(--v-gray-lighten3);
      width: 30px;
      height: 68px;
      left: -36px;
      top: -32px;
    }
  }
}

// V2 `v-chip` is a 16px-radius chip without border or shadow, tinted by `color="info lighten-4 info--text"` (bg `info lighten-4`,
// text colour as `LabelChip` paints it); V4's is a pill with a thin border and an elevation shadow.
.subinstance-label.v-chip {
  // V2 colour classes set `background-color` and `border-color` together.
  // V4 `color="info"` paints `bg-info` with `!important`; the V2 `info lighten-4` tint has to win over it.
  background: var(--v-info-lighten4) !important;
  border: none;
  border-color: var(--v-info-lighten4);
  border-radius: 16px;
  box-shadow: none;
}

.mw-100 {
  max-width: 100%;
}

// A narrow Name column: the chip keeps its whole label and drops under the name, the name keeps a readable part.
.item__title-row {
  .item__title {
    min-width: 8ch;
    max-width: 100%;
  }

  .item__chip {
    flex-shrink: 0;
    white-space: nowrap;
  }
}

.item__tooltip {
  &.item__tooltip--failed {
    cursor: pointer;
  }
}
</style>
