<template>
  <info-card class="site-details-card">
    <v-img
      v-if="instance.screenshot_url"
      class="site-details-card__media"
      cover
      position="top center"
      :src="instance.screenshot_url"
    />

    <InstanceCardImgNotAvailable
      v-else
      class="no-preview-image site-details-card__media"
      :instance="instance"
    />

    <div class="actions d-flex flex-column">
      <AppButton
        class="action-button visit-button"
        kind="secondary"
        size="small"
        @click.prevent="openProject"
      >
        <span class="font-weight-bold base--text">{{ t('button.openProject') }}</span>
      </AppButton>

      <AppButton
        v-if="instance.hasRefreshThumbnailPrivilege() && speedEnabled"
        class="action-button mt-4 refresh-button"
        kind="secondary"
        :loading="thumbnailLoading"
        size="small"
        @click="refreshThumbnail"
      >
        <span class="font-weight-bold base--text">{{ t('button.refresh.thumbnail') }}</span>
      </AppButton>

      <div
        v-if="!instance.screenshot_url"
        class="p-4 mt-4"
      >
        {{ t('message.notPreview.title') }}

        <v-tooltip
          location="bottom"
          offset-overflow
          open-delay="150"
          open-on-click
          transition="custom-tooltip"
          z-index="99"
        >
          <template #activator="{ props: activatorProps }">
            <a
              class="why-link"
              href="#"
              v-bind="activatorProps"
              @click.prevent
            >{{ t('message.notPreview.suffix') }}</a>
          </template>

          <span v-if="instance.isNew()">
            {{ t('message.notPreview.info.new') }}
          </span>

          <span v-else>
            {{ t('message.notPreview.info.other') }}
          </span>
        </v-tooltip>
      </div>
    </div>

    <PreviewSiteModal
      v-model="previewOpen"
      :instance="instance"
    />
  </info-card>
</template>

<script lang="ts" setup>
  // The app-lite overlay is used: "Open project" opens a PanelAlpha-hosted site
  // directly and any other site through the preview modal; the app "Visit website" link is not used here.
  import type { InstanceResource } from '@/entities/project/instance-resource'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref } from 'vue'
  import { speedCardsEnabled } from '@/views/projects/project/general/general-cards'
  import InfoCard from '@/views/projects/project/general/ui/InfoCard.vue'
  import { useAccessDetailsPopupStore } from '@/entities/project/access-details-popup.store'
  import InstanceCardImgNotAvailable from '@/entities/project/ui/InstanceCardImgNotAvailable.vue'
  import PreviewSiteModal from '@/entities/project/ui/PreviewSiteModal.vue'
  import { useThumbnailRefresh } from '@/entities/project/use-thumbnail-refresh'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import { useSessionStore } from '@/shared/session/session.store'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'

  const THUMBNAIL_FAILED = 'The screenshot is currently unavailable.'
  const THUMBNAIL_LATER = 'The new screenshot is taking longer than usual. It will appear here when it is ready.'

  const props = defineProps<{
    instance: InstanceResource
  }>()

  const { t } = useTranslation()
  const session = useSessionStore()
  const alerts = useAlertsStore()

  const previewOpen = ref(false)
  const { loading: thumbnailLoading, refresh: queueThumbnailRefresh } = useThumbnailRefresh()

  const speedEnabled = computed(() => speedCardsEnabled(session.home))

  const accessDetails = useAccessDetailsPopupStore()

  // A panelalpha.online site opens in a new tab, any other gets the preview modal; the access details popup first when
  // the app has a generated login to show.
  function openProject (): void {
    accessDetails.openProject(props.instance, () => {
      previewOpen.value = true
    })
  }

  // The screenshot is taken in the background: the button keeps loading while the status is polled (3 minutes at most). Done swaps
  // the picture, failed shows the error; when the polls run out the picture appears later, and an unmounted card shows nothing.
  async function refreshThumbnail (): Promise<void> {
    try {
      const result = await queueThumbnailRefresh(props.instance.id)
      switch (result.outcome) {
        case 'done': {
          props.instance.refreshScreenshot(result.screenshotTime)
          break
        }
        case 'failed': {
          alerts.addAlert({
            success: false,
            errorMessage: t('notification.instance.thumbnail.refresh.failed', { defaultValue: result.message ?? THUMBNAIL_FAILED }),
          })
          break
        }
        case 'later': {
          alerts.addAlert({ success: true, successMessage: t('notification.instance.thumbnail.refresh.later', { defaultValue: THUMBNAIL_LATER }) })
          break
        }
        // `stopped`: the card is gone, nothing to show.
      }
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    }
  }
</script>

<style lang="scss" scoped>
@use 'sass:map';
@use '@/app/styles/legacy/tokens/variables' as v;

.site-details-card {
  // The card is rendered by `InfoCard` (this class reaches it as an attribute); V4 `.v-card` is already `position: relative` with
  // `overflow: hidden`, and the nested rules end on this template's own elements, so they keep this scope id.
  .actions {
    position: absolute;
    background: transparent;
    width: 100%;
    height: 100%;
    backdrop-filter: blur(8px);
    opacity: 0;
    transition: opacity 0.24s ease;
    display: flex;
    align-items: center;
    justify-content: center;
  }

  &:hover .actions {
    opacity: 1;
  }
}

// The picture adds no height of its own: at `sm` and up it fills the card the row stretched (the Security card sets the row height);
// at `xs`, where the card stands alone, it is 200px high like the project list card.
.site-details-card__media {
  height: 200px;
}

@media (min-width: 576px) {
  .site-details-card__media {
    position: absolute;
    inset: 0;
    height: 100%;
  }

  // The picture adds no height, so a row without a taller neighbour keeps the same 200px as at `xs`.
  .site-details-card {
    min-height: 200px;
  }
}

// The doubled class beats the `.v-btn` sizing and the `z-index` of the component root (legacy used an inline `style`).
.no-preview-image.no-preview-image {
  z-index: 0;
}

.action-button.action-button {
  min-width: 184px;
  max-width: 184px;
}

// Doubled class instead of `!important` for `background-color`; `border-color` keeps `!important` because the global outlined
// button layer (`_buttons.scss`, `.v-btn--variant-outlined { border-color: … !important }`) wins otherwise.
.visit-button {
  background-color: var(--v-white-base);

  &.visit-button:hover {
    background-color: var(--v-white-base);
    border-color: var(--v-gray-lighten5) !important;
  }
}

// Top-level `.v-theme--dark .x`, never `:global(.v-theme--dark) .x` (that compiles to a bare `.v-theme--dark{}`).
.v-theme--dark .visit-button {
  background-color: var(--v-black-base);

  &.visit-button:hover {
    background-color: var(--v-gray-base);
    border-color: var(--v-gray-base) !important;
  }
}

// The overlay label colour of `_general.scss` (`.v-main .v-card .actions … span`, `!important`) is the dark grey of the light button,
// unreadable on the dark button (1.17:1). The doubled class outweighs it; its hover colour still wins.
.v-theme--dark .visit-button.visit-button .v-btn__content span {
  color: rgb(var(--v-theme-on-surface)) !important;
}

.refresh-button {
  background: white;
}

// V2 `.v-application a { color: var(--v-anchor-base) }` (primary); V4 leaves the user-agent blue. Brand primary, as the "Why?" of
// `InstanceItemActions.vue` (`text-primary`).
.why-link {
  color: var(--v-primary-base);
}
</style>
