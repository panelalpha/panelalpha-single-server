<template>
  <OnboardingDialog
    data-testid="onboarding-choose-backup-modal"
    :model-value="modelValue"
  >
    <OnboardingCard
      v-if="modelValue"
      @close="emit('remove-modal')"
    >
      <v-card-text class="px-8 pt-8">
        <div class="mb-4 d-flex flex-column">
          <h4
            id="onboarding-choose-backup-title"
            class="font-weight-light"
          >
            {{ t('heading.onboarding.chooseBackup.title') }}
          </h4>

          <p class="p-3 mt-2 mb-0 text--gray-darken1">
            {{ t('heading.onboarding.chooseBackup.subtitle') }}
          </p>
        </div>

        <div
          v-if="loading"
          class="choose-backup__state"
          data-testid="backups-loading"
        >
          <v-progress-circular
            color="primary"
            indeterminate
            size="24"
            width="2"
          />
        </div>

        <p
          v-else-if="loadError"
          class="p-3 mb-0 text-error"
          data-testid="backups-error"
        >
          {{ loadError }}
        </p>

        <p
          v-else-if="backups.length === 0"
          class="p-3 mb-0 text--gray-darken1"
          data-testid="backups-empty"
        >
          {{ t('heading.onboarding.chooseBackup.empty') }}
        </p>

        <ChoiceCardGrid
          v-else
          aria-labelledby="onboarding-choose-backup-title"
          class="choose-backup__list"
          column
        >
          <CheckboxBig
            v-for="backup in backups"
            :key="keyOf(backup)"
            :checked="selected !== null && keyOf(selected) === keyOf(backup)"
            data-testid="backup-item"
            :disabled="!usable(backup)"
            name="onboarding-backup"
            :value="keyOf(backup)"
            @check="selected = backup"
          >
            <template #custom>
              <div class="choose-backup__info text-left">
                <div class="d-flex align-center">
                  <span class="choose-backup__domain p-2 font-weight-bold text-truncate">{{ backup.domain }}</span>
                </div>

                <p class="p-3 mb-0 text--gray-darken1">
                  {{ formatDate(backup.created_at, { time: true }) }}
                  <span class="mx-1">&middot;</span>
                  {{ backup.size === null ? EMPTY_DATE : formatBytes(backup.size) }}
                  <span class="mx-1">&middot;</span>
                  {{ t(backup.type === 'automatic' ? 'heading.onboarding.chooseBackup.type.automatic' : 'heading.onboarding.chooseBackup.type.manual') }}
                </p>

                <p
                  v-if="backup.note"
                  class="p-3 mb-0 text--gray-darken1 text-truncate"
                >
                  {{ backup.note }}
                </p>

                <p
                  v-if="!usable(backup)"
                  class="p-3 mb-0 text--gray-darken1"
                  data-testid="backup-other-server-hint"
                >
                  {{ t('heading.onboarding.chooseBackup.noServiceOnServer') }}
                </p>
              </div>
            </template>
          </CheckboxBig>
        </ChoiceCardGrid>

        <OtherServerRestoreNote
          v-if="otherServer"
          class="mt-4"
          data-testid="backup-other-server-note"
          :message="t('heading.instance.otherServerRestore.restore')"
        />
      </v-card-text>

      <OnboardingStepFooter
        :back-label="t('button.cancel')"
        class="choose-backup__footer"
        :max-steps="4"
        :next-disabled="selected === null"
        :next-label="t('button.continue')"
        :step="2"
        @back="emit('go-back')"
        @next="selected && emit('backup-selected', selected)"
      />
    </OnboardingCard>
  </OnboardingDialog>
</template>

<script lang="ts" setup>
  import type { RestorableBackup } from '@/views/onboarding/onboarding.api'
  import { useTranslation } from 'i18next-vue'
  import { computed, ref, toRef, watch } from 'vue'
  import { backupServices, backupServicesFor, type OnboardingService } from '@/views/onboarding/onboarding-service'
  import { getRestorableBackups } from '@/views/onboarding/onboarding.api'
  import OnboardingDialog from '@/views/onboarding/ui/OnboardingDialog.vue'
  import OnboardingStepFooter from '@/views/onboarding/ui/OnboardingStepFooter.vue'
  import { backupGoesToOtherServer } from '@/entities/project/other-server-restore'
  import OtherServerRestoreNote from '@/entities/project/ui/OtherServerRestoreNote.vue'
  import { getErrorMessage } from '@/shared/api/error-message'
  import { formatBytes } from '@/shared/format/format-bytes'
  import { useSessionStore } from '@/shared/session/session.store'
  import { EMPTY_DATE } from '@/shared/time/date-format'
  import { useDateFormat } from '@/shared/time/use-date-format'
  import CheckboxBig from '@/shared/ui/buttons/CheckboxBig.vue'
  import OnboardingCard from '@/shared/ui/modal/OnboardingCard.vue'
  import ChoiceCardGrid from '@/shared/ui/selection/ChoiceCardGrid.vue'

  // "Create from backup": the backups of the user's projects a new project can be made from (`GET /backups/restorable`), loaded on
  // every open. Picking one and Continue hands it to the flow, which asks for the service and the domain next. A backup none of
  // the user's services can take (they are on servers it cannot be restored on) is listed but cannot be picked; one that every
  // such service would restore on another server than its own shows what such a restore does not carry.
  const props = defineProps<{
    modelValue: boolean
  }>()
  const emit = defineEmits<{
    'backup-selected': [backup: RestorableBackup]
    'go-back': []
    'remove-modal': []
  }>()

  const { t } = useTranslation()
  const formatDate = useDateFormat()
  const session = useSessionStore()

  const backups = ref<RestorableBackup[]>([])
  const loading = ref(false)
  const loadError = ref<string | null>(null)
  const selected = ref<RestorableBackup | null>(null)

  // The services that offer "Create from backup". With none the list is left as it is: the flow does not get here then.
  const services = computed(() => backupServices(session.services as OnboardingService[]))

  function usable (backup: RestorableBackup): boolean {
    return services.value.length === 0 || backupServicesFor(services.value, backup).length > 0
  }

  // The picked backup goes onto another server whichever service is chosen next. With a choice left between its own server and
  // another one, the service step shows the note instead.
  const otherServer = computed(() => {
    const backup = selected.value
    if (!backup) {
      return false
    }
    const fitting = backupServicesFor(services.value, backup)
    return fitting.length > 0 && fitting.every(service => backupGoesToOtherServer(backup, service))
  })

  // A backup id is one Engine's: the project names it too.
  function keyOf (backup: RestorableBackup): string {
    return `${backup.instance_id}-${backup.id}`
  }

  async function load (): Promise<void> {
    backups.value = []
    selected.value = null
    loadError.value = null
    loading.value = true
    try {
      backups.value = await getRestorableBackups()
    } catch (error) {
      loadError.value = getErrorMessage(error)
    } finally {
      loading.value = false
    }
  }

  watch(toRef(props, 'modelValue'), open => {
    if (open) {
      void load()
    }
  }, { immediate: true })
</script>

<style lang="scss" scoped>
  .choose-backup__state {
    display: flex;
    justify-content: center;
    padding: 24px 0;
  }

  // A long domain has no break points: without a set width the text block grows to it and the card (`overflow: hidden`) cuts it.
  // The block takes the card's width and the domain, a flex item, may shrink, so `text-truncate` ends it with an ellipsis.
  .choose-backup__info {
    width: 100%;
    min-width: 0;
  }

  .choose-backup__domain {
    min-width: 0;
  }

  .choose-backup__list {
    max-height: 360px;
    overflow-y: auto;
    // Room for the 2px focus ring with 2px offset (CheckboxBig.vue:120-123) and the card border; the negative margin keeps the cards in line with the title.
    padding: 4px;
    margin: -4px;
  }

  // The footer stays at the bottom of the scrolling dialog, on the card's background, as in the installation type step. No media query:
  // at 1366x768 with the other-server note it was below the fold. `bottom: -48px`: the dialog box has a 48px padding (`_dialog.scss`), and
  // sticky stops at its edge, which left 48px of empty card under the footer.
  .choose-backup__footer {
    position: sticky;
    bottom: -48px;
    z-index: 1;
    background: rgb(var(--v-theme-surface));
    border-radius: 0 0 8px 8px;
  }
</style>
