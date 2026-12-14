<template>
  <OnboardingDialog
    content-class="installation-type__dialog"
    data-testid="onboarding-installation-type-modal"
    :model-value="modelValue"
  >
    <OnboardingCard
      v-if="modelValue"
      @close="emit('remove-modal')"
    >
      <v-card-text class="px-8 pt-8">
        <div class="mb-8 d-flex align-center">
          <h4
            id="onboarding-installation-type-title"
            class="font-weight-light"
          >
            {{ t('heading.onboarding.instanceSource.title') }}
          </h4>
        </div>

        <ChoiceCardGrid
          aria-labelledby="onboarding-installation-type-title"
          class="installation-type__list"
          column
        >
          <CheckboxBig
            v-if="available.includes('wordpress')"
            :checked="selected === 'wordpress'"
            class="installation-type__card"
            name="onboarding-installation-type"
            value="wordpress"
            @check="select('wordpress')"
          >
            <template #custom>
              <div class="installation-type__row text-left">
                <v-icon
                  color="primary"
                  icon="$wordpress"
                  size="24"
                />

                <div>
                  <h5 class="p-1 font-weight-bold mb-0">
                    {{ t('heading.onboarding.instanceSource.wordpress.title') }}
                  </h5>

                  <p class="p-3 font-weight-light mb-0 text--gray-darken1">
                    {{ t('heading.onboarding.instanceSource.wordpress.subtitle') }}
                  </p>
                </div>
              </div>
            </template>
          </CheckboxBig>

          <CheckboxBig
            v-if="available.includes('git')"
            :checked="selected === 'git'"
            class="installation-type__card"
            name="onboarding-installation-type"
            value="git"
            @check="select('git')"
          >
            <template #custom>
              <div class="installation-type__row text-left">
                <v-icon
                  color="primary"
                  icon="$github"
                  size="24"
                />

                <div>
                  <h5 class="p-1 font-weight-bold mb-0">
                    {{ t('heading.onboarding.instanceSource.git.title') }}
                  </h5>

                  <p class="p-3 font-weight-light mb-0 text--gray-darken1">
                    {{ t('heading.onboarding.instanceSource.git.subtitle') }}
                  </p>
                </div>
              </div>
            </template>
          </CheckboxBig>

          <CheckboxBig
            v-if="available.includes('files')"
            :checked="selected === 'files'"
            class="installation-type__card"
            name="onboarding-installation-type"
            value="files"
            @check="select('files')"
          >
            <template #custom>
              <div class="installation-type__row text-left">
                <v-icon
                  color="primary"
                  icon="$filetext"
                  size="24"
                />

                <div>
                  <h5 class="p-1 font-weight-bold mb-0">
                    {{ t('heading.onboarding.instanceSource.zip.title') }}
                  </h5>

                  <p class="p-3 font-weight-light mb-0 text--gray-darken1">
                    {{ t('heading.onboarding.instanceSource.zip.subtitle') }}
                  </p>
                </div>
              </div>
            </template>
          </CheckboxBig>

          <!-- "Create from backup": a new project from a backup of one of the user's projects (a service whose plan allows it). -->
          <CheckboxBig
            v-if="available.includes('backup')"
            :checked="selected === 'backup'"
            class="installation-type__card"
            data-testid="onboarding-installation-type-backup"
            name="onboarding-installation-type"
            value="backup"
            @check="select('backup')"
          >
            <template #custom>
              <div class="installation-type__row text-left">
                <v-icon
                  color="primary"
                  icon="$restorebackup"
                  size="24"
                />

                <div>
                  <h5 class="p-1 font-weight-bold mb-0">
                    {{ t('heading.onboarding.instanceSource.backup.title') }}
                  </h5>

                  <p class="p-3 font-weight-light mb-0 text--gray-darken1">
                    {{ t('heading.onboarding.instanceSource.backup.subtitle') }}
                  </p>
                </div>
              </div>
            </template>
          </CheckboxBig>

          <!-- PanelAlpha Go, always the last row (without the legacy "coming soon" chip): the next step is Go's catalog, full page. -->
          <CheckboxBig
            v-if="available.includes('go') && !goLocked"
            :checked="selected === 'go'"
            class="installation-type__card"
            data-testid="onboarding-installation-type-go"
            name="onboarding-installation-type"
            value="go"
            @check="select('go')"
          >
            <template #custom>
              <div class="installation-type__row text-left">
                <img
                  alt=""
                  class="installation-type__go-mark"
                  height="24"
                  :src="goMark"
                  width="24"
                >

                <div>
                  <h5 class="p-1 font-weight-bold mb-0">
                    {{ t('heading.onboarding.instanceSource.go.title') }}
                  </h5>

                  <p class="p-3 font-weight-light mb-0 text--gray-darken1">
                    {{ t('heading.onboarding.instanceSource.go.subtitle') }}
                  </p>
                </div>
              </div>
            </template>
          </CheckboxBig>

          <!-- Not paired with PanelAlpha Hub: the Go row is greyed and not selectable, with a small Connect link (Settings). Last row, like the paired one. -->
          <div
            v-if="available.includes('go') && goLocked"
            class="installation-type__go-locked"
            data-testid="onboarding-installation-type-go-locked"
          >
            <div class="installation-type__row installation-type__go-locked-body text-left">
              <img
                alt=""
                class="installation-type__go-mark"
                height="24"
                :src="goMark"
                width="24"
              >

              <div>
                <h5 class="p-1 font-weight-bold mb-0">
                  {{ t('heading.onboarding.instanceSource.go.title') }}
                </h5>

                <p class="p-3 font-weight-light mb-0 text--gray-darken1">
                  {{ t('heading.onboarding.instanceSource.go.lockedSubtitle') }}
                </p>
              </div>
            </div>

            <AppButton
              :aria-label="t('button.onboarding.goCatalog.connectHub')"
              class="installation-type__go-connect"
              data-testid="onboarding-installation-type-go-connect"
              kind="link"
              size="small"
              @click="emit('connect-hub')"
            >
              {{ t('button.connect.default') }}
              <v-icon
                end
                icon="$arrowright"
                size="16"
              />
            </AppButton>
          </div>
        </ChoiceCardGrid>
      </v-card-text>

      <OnboardingStepFooter
        :back-label="t('button.cancel')"
        class="installation-type__footer"
        :loading="loading"
        :max-steps="4"
        :next-label="t('button.continue')"
        :step="1"
        @back="emit('remove-modal')"
        @next="selected && !(selected === 'go' && goLocked) && emit('next', selected)"
      />
    </OnboardingCard>
  </OnboardingDialog>
</template>

<script lang="ts" setup>
  import type { InstallationTypeKey } from '@/views/onboarding/onboarding-service'
  import { useTranslation } from 'i18next-vue'
  import { watch } from 'vue'
  import goMark from '@/views/onboarding/go/assets/logo-go-mark.svg'
  import OnboardingDialog from '@/views/onboarding/ui/OnboardingDialog.vue'
  import OnboardingStepFooter from '@/views/onboarding/ui/OnboardingStepFooter.vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import CheckboxBig from '@/shared/ui/buttons/CheckboxBig.vue'
  import { preloadSocialIcons } from '@/shared/ui/icons/socials/lazy-socials'
  import OnboardingCard from '@/shared/ui/modal/OnboardingCard.vue'
  import ChoiceCardGrid from '@/shared/ui/selection/ChoiceCardGrid.vue'

  const props = defineProps<{
    modelValue: boolean
    loading?: boolean
    available: InstallationTypeKey[]
    selected: InstallationTypeKey | null
    /** PanelAlpha Go needs the Hub pairing: unpaired, its card is greyed and asks to connect first. */
    goLocked?: boolean
  }>()
  const emit = defineEmits<{
    'update:selected': [type: InstallationTypeKey]
    'next': [type: InstallationTypeKey]
    'connect-hub': []
    'remove-modal': []
  }>()

  const { t } = useTranslation()

  function select (type: InstallationTypeKey): void {
    emit('update:selected', type)
  }

  // The "git" card draws the GitHub logo, a separate chunk (`lazy-socials.ts`). `OnboardingModalWrapper` already fetches it at start-up
  // (this component only mounts with the first step); the call stays as a cached safety net so the card never renders without it.
  watch(() => props.available.includes('git'), hasGit => {
    if (hasGit) {
      void preloadSocialIcons(['github'])
    }
  }, { immediate: true })
</script>

<style lang="scss" scoped>
  // Compact rows: 12px / 16px padding, 8px between the rows.
  .installation-type__list {
    --choice-card-grid-gap: 8px;
  }

  .installation-type__card {
    --checkbox-big-padding-y: 12px;
    --checkbox-big-padding-x: 16px;
  }

  // One row: the icon centred on the two text lines (title and description).
  .installation-type__row {
    display: flex;
    align-items: center;
    gap: 12px;
  }

  // The locked PanelAlpha Go row: the frame size of the other rows, greyed, with the connect link on the right.
  .installation-type__go-locked {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 12px 16px;
    border: 1px solid var(--v-gray-lighten2);
    border-radius: 8px;
    background: rgba(var(--v-theme-on-surface), 0.04);
  }

  // The PanelAlpha GO! mark (brand colours, in its own SVG) in place of a line icon.
  .installation-type__go-mark {
    flex: none;
    display: block;
  }

  // Only the text is dimmed; the connect link stays at full colour.
  .installation-type__go-locked-body {
    flex: 1 1 0;
    min-width: 0;
    opacity: 0.5;
  }

  .installation-type__go-connect {
    flex: none;
    margin-left: auto;
  }

  // On a phone (under 550px) or a screen too short for the dialog (under 800px) the rows scroll in the dialog; the footer stays at
  // the bottom of the scrolling dialog, on the card's background, with the card's bottom corners when it is in its own place.
  // When nothing scrolls, sticky changes nothing.
  // The dialog box pads its bottom by 48px (`_dialog.scss`) and a sticky element stops at the padding edge, so the footer hung 48px
  // above the screen's edge and the rows scrolling through that strip showed under it. Without that padding it sticks to the edge.
  @media (max-width: 549px), (max-height: 799px) {
    .installation-type__footer {
      position: sticky;
      bottom: 0;
      z-index: 1;
      background: rgb(var(--v-theme-surface));
      border-radius: 0 0 8px 8px;
    }

    // Doubled class: the global `.v-dialog:not(.v-dialog--fullscreen) > .v-overlay__content` rule has the same specificity otherwise.
    :global(.v-dialog > .v-overlay__content.installation-type__dialog.installation-type__dialog) {
      padding-bottom: 0;
    }
  }
</style>
