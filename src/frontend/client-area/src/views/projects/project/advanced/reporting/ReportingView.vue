<template>
  <div>
    <AdvancedPageLayout :title="t('heading.instance.advanced.reporting.title')">
      <v-col
        class="pb-2"
        cols="12"
      >
        <SettingCard
          :description="t('heading.instance.advanced.reporting.tag.subtitle')"
          :title="t('heading.instance.advanced.reporting.tag.title')"
        >
          <template
            v-if="instance.report_provider_tag_disabled"
            #alert
          >
            <AppMessage
              data-testid="reporting-tag-disabled-note"
              icon="$alertcircle"
              variant="warning"
            >
              <span>{{ t('heading.instance.advanced.reporting.tag.disabledNote') }}</span>
            </AppMessage>
          </template>

          <template #action>
            <ButtonSwitch
              :aria-label="t('heading.instance.advanced.reporting.tag.title')"
              class="mt-0"
              :loading="submitting"
              :model-value="!instance.report_provider_tag_disabled"
              @click="toggleTag"
            />
          </template>
        </SettingCard>
      </v-col>
    </AdvancedPageLayout>
  </div>
</template>

<script lang="ts" setup>
  // Advanced → Reporting (legacy app `views/instance/advanced/Reporting.vue`): one switch for the report provider's tracking tag on the
  // site. The switch shows the instance's `report_provider_tag_disabled`; the PUT sends the opposite and the instance keeps the new
  // value only after the server accepted it. The sidebar offers the page with `general.manage_reporting` and an enabled report provider.
  import type { InstanceResource } from '@/entities/project/instance-resource'
  import { useTranslation } from 'i18next-vue'
  import { ref } from 'vue'
  import AdvancedPageLayout from '@/views/projects/project/advanced/ui/AdvancedPageLayout.vue'
  import { useInstanceStore } from '@/views/projects/project/instance.store'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import ButtonSwitch from '@/shared/ui/buttons/ButtonSwitch.vue'
  import AppMessage from '@/shared/ui/message/AppMessage.vue'
  import SettingCard from '@/shared/ui/setting-card/SettingCard.vue'
  import { updateReportProviderTag } from './reporting.api'

  const props = defineProps<{
    instance: InstanceResource
  }>()

  const { t } = useTranslation()
  const alerts = useAlertsStore()
  const instanceStore = useInstanceStore()

  const submitting = ref(false)

  /** A click while a save is in flight is ignored (legacy showed the switch loading and took no second click). */
  async function toggleTag (): Promise<void> {
    if (submitting.value) {
      return
    }
    submitting.value = true
    const disabled = !props.instance.report_provider_tag_disabled
    try {
      await updateReportProviderTag(props.instance.id, disabled)
      instanceStore.patchReportProviderTagDisabled(disabled)
      alerts.addAlert({ success: true, successMessage: t('notification.instance.settings.update') })
    } catch (error) {
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      submitting.value = false
    }
  }
</script>
