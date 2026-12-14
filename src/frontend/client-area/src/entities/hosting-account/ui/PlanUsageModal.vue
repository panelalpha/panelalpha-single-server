<template>
  <v-card
    class="plan-usage-modal"
    data-testid="plan-usage-modal"
    elevation="4"
  >
    <div class="plan-usage-modal__head">
      <div class="plan-usage-modal__title-row">
        <h6
          class="plan-usage-modal__title heading--text"
          data-testid="plan-usage-title"
        >
          {{ title }}
        </h6>

        <ModalCloseButton
          class="plan-usage-modal__x"
          data-testid="plan-usage-x"
          @click="emit('close')"
        />
      </div>

      <v-select
        v-if="service.server_accounts.length > 1"
        v-model="selectedAccount"
        :aria-label="t('heading.hosting.summary.hostingAccount')"
        class="plan-usage-modal__account v-input--md"
        data-testid="plan-usage-account-selector"
        hide-details
        item-title="domain"
        item-value="id"
        :items="service.server_accounts"
        :menu-props="{ offset: 4, contentClass: 'plan-usage-account-menu' }"
        prepend-inner-icon="$subdomainsIcon"
        return-object
        variant="outlined"
      />

      <p
        v-else-if="selectedAccount"
        class="plan-usage-modal__domain"
        data-testid="plan-usage-domain"
      >
        <v-icon
          icon="$subdomainsIcon"
          size="16"
        />

        <span>{{ selectedAccount.domain }}</span>
      </p>
    </div>

    <div
      class="plan-usage-modal__body"
      data-testid="plan-usage-body"
    >
      <AppMessage
        v-if="selectedAccount?.diagnostic_mode"
        data-testid="plan-usage-diagnostic"
        variant="warning"
      >
        {{ t('message.hostingAccountInDiagnosticMode') }}
      </AppMessage>

      <AppMessage
        v-else-if="error"
        data-testid="plan-usage-error"
        variant="error"
      >
        {{ error }}
      </AppMessage>

      <div
        v-else-if="loading"
        aria-busy="true"
        data-testid="plan-usage-skeleton"
      >
        <div class="plan-usage-modal__tiles">
          <div
            v-for="item in 2"
            :key="item"
            class="plan-usage-modal__tile"
          >
            <v-skeleton-loader
              class="plan-usage-modal__skeleton-ring"
              type="avatar"
            />

            <div class="plan-usage-modal__tile-text">
              <v-skeleton-loader
                type="text"
                width="90px"
              />

              <v-skeleton-loader
                type="text"
                width="120px"
              />
            </div>
          </div>
        </div>

        <div class="plan-usage-modal__limits">
          <div
            v-for="item in 6"
            :key="item"
            class="plan-usage-modal__limit"
          >
            <span class="plan-usage-modal__limit-icon" />

            <div class="plan-usage-modal__limit-main">
              <v-skeleton-loader
                type="text"
                width="70%"
              />
            </div>
          </div>
        </div>
      </div>

      <div
        v-else
        data-testid="plan-usage-card"
      >
        <div class="plan-usage-modal__tiles">
          <div
            v-for="item in tiles"
            :key="item.title"
            class="plan-usage-modal__tile"
            :data-testid="`plan-usage-tile-${item.title}`"
          >
            <v-progress-circular
              class="plan-usage-modal__ring"
              :class="`plan-usage-modal__ring--${item.level}`"
              :color="LEVEL_COLORS[item.level]"
              :model-value="item.ring"
              :size="56"
              :width="5"
            >
              <v-icon
                v-if="item.level === 'none'"
                :aria-label="INFINITY"
                data-testid="plan-usage-infinite"
                icon="$infiniteIcon"
                size="22"
              />

              <span
                v-else
                class="plan-usage-modal__ring-text"
              >{{ item.percent === null ? '-' : `${item.percent}%` }}</span>
            </v-progress-circular>

            <div class="plan-usage-modal__tile-text">
              <span class="plan-usage-modal__label">{{ item.label }}</span>

              <span
                class="plan-usage-modal__tile-value"
                :data-testid="`plan-usage-tile-${item.title}-used`"
              >
                <b :class="levelTextClass(item.level)">{{ item.valueText }}</b>

                <span class="plan-usage-modal__of">
                  /
                  <template v-if="item.availableText !== INFINITY">{{ item.availableText }}</template>

                  <v-icon
                    v-else
                    :aria-label="INFINITY"
                    icon="$infiniteIcon"
                    size="16"
                  />
                </span>
              </span>
            </div>
          </div>
        </div>

        <div
          v-if="limits.length > 0"
          class="plan-usage-modal__limits"
        >
          <div
            v-for="item in limits"
            :key="item.name"
            class="plan-usage-modal__limit"
            :data-testid="`plan-usage-row-${item.name}`"
          >
            <span class="plan-usage-modal__limit-icon">
              <v-icon
                :icon="`$${item.icon}`"
                size="18"
              />
            </span>

            <div class="plan-usage-modal__limit-main">
              <div class="plan-usage-modal__limit-head">
                <span class="plan-usage-modal__label">
                  {{ t(`heading.hosting.summary.planCard.usage.${item.name}`) }}
                </span>

                <router-link
                  v-if="item.url"
                  class="plan-usage-modal__manage"
                  :data-testid="`plan-usage-row-${item.name}-manage`"
                  :to="manageTarget(item.url)"
                >
                  {{ t('button.manage') }}
                </router-link>

                <span
                  class="plan-usage-modal__limit-value"
                  :data-testid="`plan-usage-row-${item.name}-value`"
                >
                  <v-icon
                    v-if="item.valueText === INFINITY"
                    :aria-label="INFINITY"
                    icon="$infiniteIcon"
                    size="16"
                  />

                  <b
                    v-else
                    :class="levelTextClass(item.level)"
                  >{{ item.valueText }}</b>

                  <span class="plan-usage-modal__of">
                    /
                    <v-icon
                      v-if="item.maxValueText === INFINITY"
                      :aria-label="INFINITY"
                      data-testid="plan-usage-infinite"
                      icon="$infiniteIcon"
                      size="16"
                    />

                    <template v-else>{{ item.maxValueText }}</template>
                  </span>
                </span>
              </div>

              <v-tooltip
                location="bottom"
                :offset="4"
                open-delay="150"
                transition="custom-tooltip"
                :z-index="1030"
              >
                <template #activator="{ props: activatorProps }">
                  <v-progress-linear
                    v-bind="activatorProps"
                    :aria-label="t(`heading.hosting.summary.planCard.usage.${item.name}`)"
                    bg-color="var(--v-gray-lighten4)"
                    bg-opacity="1"
                    class="plan-usage-modal__bar"
                    :color="LEVEL_COLORS[item.level]"
                    :data-testid="`plan-usage-row-${item.name}-bar`"
                    :height="4"
                    :model-value="item.bar"
                    rounded
                  />
                </template>

                <template v-if="item.level === 'none'">
                  {{ t('tooltip.hosting.summary.planCard.infinite') }}
                </template>

                <span
                  v-else
                  class="base--text font-weight-normal"
                >
                  <i18next :translation="t('tooltip.hosting.summary.planCard.usage')">
                    <template #percent>
                      <span class="header--text font-weight-600">{{ item.percent }}%</span>
                    </template>
                  </i18next>
                </span>
              </v-tooltip>
            </div>
          </div>
        </div>
      </div>
    </div>

    <div class="plan-usage-modal__foot">
      <AppButton
        v-if="service.plan_upgrade_link"
        class="plan-usage-modal__upgrade"
        color="info"
        data-testid="plan-usage-upgrade"
        :href="`${service.plan_upgrade_link}?paupgradeserviceid=${service.id}`"
        kind="link"
        rel="noopener noreferrer"
        target="_blank"
      >
        <v-icon
          class="mr-1"
          icon="$restorebackup"
          size="16"
        />

        <span class="font-weight-600">{{ t('button.upgrade') }}</span>
      </AppButton>

      <AppButton
        class="plan-usage-modal__close"
        data-testid="plan-usage-close"
        elevation="0"
        size="large"
        @click="emit('close')"
      >
        <span class="font-weight-600">{{ t('button.close') }}</span>
      </AppButton>
    </div>
  </v-card>
</template>

<script lang="ts" setup>
  // The plan usage of a service's hosting accounts in a modal (My Plans > Usage).
  // The project's RAM and CPU, disk and e-mail storage as rings, every other limit once in a grid. Mounted with the dialog, so the
  // request runs when it opens.
  import type { UsageService } from '@/entities/hosting-account/hosting-account.types'
  import type { UsageLevel } from '@/entities/hosting-account/plan-usage'
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import { buildPlanUsageHeader, INFINITY, LEVEL_COLORS, usageLevel, usedPercent } from '@/entities/hosting-account/plan-usage'
  import { usePlanUsage } from '@/entities/hosting-account/use-plan-usage'
  import { containerUsage, type Translate } from '@/entities/project/project-usage'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import AppMessage from '@/shared/ui/message/AppMessage.vue'
  import ModalCloseButton from '@/shared/ui/modal/ModalCloseButton.vue'

  const props = withDefaults(defineProps<{
    service: UsageService
    title: string
    /** Outside the My Server frame (My Plans): a Manage link opens the frame on this service. */
    openService?: boolean
  }>(), {
    openService: false,
  })

  const emit = defineEmits<{
    close: []
  }>()

  const { t } = useTranslation()

  const { selectedAccount, loading, error, usage, supported, resources, rows, manageTarget } = usePlanUsage(() => props.service, { openService: props.openService })

  /** Share of the limit for a bar or ring: 0 without a limit, at most 100. */
  function fill (percent: number): number {
    return Number.isFinite(percent) ? Math.min(Math.max(percent, 0), 100) : 0
  }

  // A zero limit has no share: anything used of it is all of it.
  function shareOf (value: number, maximum: number | null): number {
    if (maximum === 0) {
      return value > 0 ? 100 : 0
    }
    return usedPercent(value, maximum)
  }

  interface Tile {
    title: string
    label: string
    level: UsageLevel
    /** Null without a recent sample. */
    percent: number | null
    ring: number
    valueText: string
    availableText: string
  }

  // The RAM and CPU limits of the project, where the server sends them (`resources`): the container limits the plan's Limits column
  // names, before the disk.
  const containerTiles = computed<Tile[]>(() => resources.value
    ? containerUsage(resources.value, t as Translate).map(item => {
      const percent = item.used === null ? null : shareOf(item.used, item.limit)
      return {
        title: item.key,
        label: t(`heading.instance.advanced.projectUsage.card.${item.key}`),
        level: item.limit === null ? 'none' : (item.used === null ? 'normal' : usageLevel(item.used, item.limit)),
        percent,
        ring: percent === null ? 0 : fill(percent),
        valueText: item.usedText ?? '-',
        availableText: item.limitText ?? INFINITY,
      }
    })
    : [])

  // The e-mail account count stays a row, so only the storage joins the disk as a ring.
  const tiles = computed<Tile[]>(() => [...containerTiles.value, ...buildPlanUsageHeader(usage.value, supported.value, { emailAccounts: false }).map(item => {
    const percent = shareOf(item.value, item.available)
    return {
      ...item,
      label: t(`heading.hosting.summary.planCard.usage.${item.title === 'email' ? 'email_storage' : 'disk'}`),
      level: usageLevel(item.value, item.available),
      percent,
      ring: fill(percent),
    }
  })])

  const limits = computed(() => rows.value
    .filter(row => !(row.name === 'email_storage' && tiles.value.some(tile => tile.title === 'email')))
    .map(row => {
      const percent = shareOf(row.value, row.maxValue)
      return { ...row, level: usageLevel(row.value, row.maxValue), percent, bar: fill(percent) }
    }))

  function levelTextClass (level: UsageLevel): string | undefined {
    return level === 'near' || level === 'full' ? `text-${LEVEL_COLORS[level]}` : undefined
  }
</script>

<style lang="scss" scoped>
@use 'sass:map';
@use '@/app/styles/legacy/tokens/variables' as v;

// Header and footer stay put; only the body scrolls when the dialog is shorter than the content.
.v-card.plan-usage-modal {
  display: flex;
  flex-direction: column;
  max-height: 100%;
}

.plan-usage-modal__head {
  flex: none;
  padding: 20px 24px 20px 32px;
  border-bottom: 1px solid var(--v-gray-lighten5);
}

.plan-usage-modal__title-row {
  display: flex;
  align-items: center;
  gap: 16px;
  min-height: 36px;
}

.plan-usage-modal__title {
  flex: 1 1 auto;
  min-width: 0;
  overflow-wrap: anywhere;
}

.plan-usage-modal__domain {
  display: flex;
  align-items: center;
  gap: 6px;
  margin: 2px 0 0;
  color: var(--v-gray-darken1);
  font-size: v.$font-size-sm;
  line-height: 20px;
  overflow-wrap: anywhere;

  .v-icon {
    flex: none;
    color: var(--v-gray-darken1);
  }
}

// The X has its own padding, so the header ends 8px before the body; the select lines up with the body instead.
.plan-usage-modal__account {
  margin-top: 12px;
  margin-right: 8px;

  :deep(.v-field__prepend-inner .v-icon) {
    opacity: 1;
    color: var(--v-gray-darken1);
  }
}

.plan-usage-modal__body {
  flex: 1 1 auto;
  min-height: 0;
  overflow-y: auto;
  padding: 24px 32px 28px;
}

.plan-usage-modal__tiles {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: 16px;
}

// An odd last tile takes the whole row: RAM and CPU side by side, the disk under them.
.plan-usage-modal__tile:last-child:nth-child(odd) {
  grid-column: 1 / -1;
}

.plan-usage-modal__tile {
  display: flex;
  align-items: center;
  gap: 16px;
  min-width: 0;
  padding: 16px;
  border: 1px solid var(--v-gray-lighten4);
  border-radius: 8px;
}

.plan-usage-modal__ring {
  flex: none;

  :deep(.v-progress-circular__underlay) {
    stroke: var(--v-gray-lighten4);
    opacity: 1;
  }

  :deep(.v-progress-circular__overlay) {
    stroke-linecap: round;
  }

  .v-icon {
    color: var(--v-gray-darken1);
  }
}

.plan-usage-modal__ring-text {
  color: var(--v-text-darken2);
  font-size: 13px;
  font-weight: v.$font-weight-semibold;
}

.plan-usage-modal__tile-text {
  display: flex;
  flex-direction: column;
  gap: 2px;
  min-width: 0;
}

.plan-usage-modal__label {
  color: var(--v-gray-darken1);
  font-size: v.$font-size-sm;
  line-height: 20px;
}

// A long figure in a half-width tile ("0.38 cores / 16 cores") puts the limit on the next line instead of leaving the tile.
.plan-usage-modal__tile-value {
  display: inline-flex;
  flex-wrap: wrap;
  align-items: baseline;
  gap: 0 4px;
  color: var(--v-text-darken2);
  font-size: 18px;
  line-height: 26px;
  white-space: nowrap;

  b {
    font-weight: v.$font-weight-semibold;
  }

  .plan-usage-modal__of {
    font-size: v.$font-size-sm;
  }
}

.plan-usage-modal__of {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  color: var(--v-gray-darken1);

  .v-icon {
    color: var(--v-gray-darken1);
  }
}

.plan-usage-modal__limits {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 20px 32px;
  margin-top: 28px;
}

.plan-usage-modal__limit {
  display: flex;
  align-items: center;
  gap: 12px;
  min-width: 0;
}

.plan-usage-modal__limit-icon {
  display: inline-flex;
  flex: none;
  align-items: center;
  justify-content: center;
  width: 36px;
  height: 36px;
  border-radius: 8px;
  background: var(--v-gray-lighten5);

  .v-icon {
    color: var(--v-darkicon-base);
  }
}

.plan-usage-modal__limit-main {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  gap: 6px;
  min-width: 0;
}

.plan-usage-modal__limit-head {
  display: flex;
  align-items: center;
  gap: 8px;
  min-width: 0;
}

.plan-usage-modal__limit-head .plan-usage-modal__label {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.plan-usage-modal__manage {
  flex: none;
  color: var(--v-info-base);
  font-size: v.$font-size-sm;
  font-weight: v.$font-weight-semibold;
  line-height: 20px;
  text-decoration: none;

  &:hover {
    text-decoration: underline;
  }
}

.plan-usage-modal__limit-value {
  display: inline-flex;
  flex: none;
  align-items: center;
  gap: 4px;
  margin-left: auto;
  color: var(--v-text-darken2);
  font-size: v.$font-size-sm;
  line-height: 20px;
  white-space: nowrap;

  b {
    font-weight: v.$font-weight-semibold;
  }

  > .v-icon {
    color: var(--v-text-darken2);
  }
}

.plan-usage-modal__bar {
  flex: none;
}

.plan-usage-modal__skeleton-ring {
  flex: none;

  :deep(.v-skeleton-loader__avatar) {
    width: 56px;
    min-width: 56px;
    height: 56px;
    min-height: 56px;
    margin: 0;
  }
}

.plan-usage-modal__tile-text,
.plan-usage-modal__limit-main {
  :deep(.v-skeleton-loader__text) {
    margin: 4px 0;
  }
}

.plan-usage-modal__foot {
  display: flex;
  flex: none;
  flex-wrap: wrap;
  align-items: center;
  justify-content: flex-end;
  gap: 8px 16px;
  padding: 16px 32px;
  border-top: 1px solid var(--v-gray-lighten5);
}

// The link's own padding would indent its icon from the content edge.
.plan-usage-modal__upgrade {
  margin-right: auto;
  margin-left: -16px;
}

// V2 `v-btn` without a colour is the `#f5f5f5` surface (`#272727` in dark).
.plan-usage-modal__close {
  min-width: 120px;
  background-color: var(--v-btn-surface);
}

@media (max-width: map.get(v.$grid-breakpoints, sm)) {
  .plan-usage-modal__head {
    padding: 16px 16px 16px 20px;
  }

  .plan-usage-modal__account {
    margin-right: 4px;
  }

  .plan-usage-modal__body {
    padding: 20px;
  }

  .plan-usage-modal__limits {
    grid-template-columns: minmax(0, 1fr);
    gap: 16px;
    margin-top: 24px;
  }

  .plan-usage-modal__foot {
    padding: 12px 20px;
  }

  .plan-usage-modal__close {
    flex: 1 1 auto;
  }
}
</style>

<style lang="scss">
@use 'sass:map';
@use '@/app/styles/legacy/tokens/variables' as v;

// This dialog does not use `card-width-640`: it sets its own width and caps the card at the dialog box (`max-width: 100%`), because a
// 95vw cap is wider than the box on a phone.
.v-dialog.plan-usage-dialog > .v-overlay__content > .v-card.plan-usage-modal {
  width: 640px;
  max-width: 100%;
}

// On a phone the shared 48px dialog padding leaves a 260px card; this dialog gives its grid the width back. The box is 16px narrower
// than the viewport and sits at its left edge, so the card is centred by the left padding alone.
@media (max-width: map.get(v.$grid-breakpoints, sm)) {
  .v-dialog.plan-usage-dialog:not(.v-dialog--fullscreen) > .v-overlay__content {
    padding: 24px 0 24px 16px;
  }
}

.v-menu > .v-overlay__content.plan-usage-account-menu {
  color: var(--v-text-base);
}
</style>
