<template>
  <v-progress-circular
    v-if="loading"
    :aria-label="t('heading.instance.advanced.siteDetails.card.site.language')"
    data-testid="site-language-select"
    indeterminate
    size="16"
    width="2"
  />

  <span
    v-else-if="loadFailed"
    data-testid="site-language-select"
  >-</span>

  <EditableSelect
    v-else
    :aria-label="t('heading.instance.advanced.siteDetails.card.site.language')"
    data-testid="site-language-select"
    :display-text="displayText"
    :items="items"
    :loading="saving"
    :model-value="current"
    @update:model-value="onChange"
  />
</template>

<script lang="ts" setup>
  // The site language of a WordPress project. The value is the site's `WPLANG` option; a change installs the language pack, which can
  // take up to 50 s, so a 503, a 504 or no answer reads as "it may still be running" (`getLongCallErrorMessage`).
  import { useTranslation } from 'i18next-vue'
  import { computed, onMounted, ref } from 'vue'
  import { WP_LANGUAGES } from '@/entities/wordpress/wp-languages'
  import { getSiteLanguage, setSiteLanguage } from '@/entities/wordpress/wp-tools.api'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage, getLongCallErrorMessage } from '@/shared/api/error-message'
  import EditableSelect from './EditableSelect.vue'

  const props = defineProps<{
    instanceId: number | string
  }>()

  const { t } = useTranslation()
  const alerts = useAlertsStore()

  const current = ref<string | null>(null)
  const loading = ref(true)
  const saving = ref(false)
  // No editor when the value could not be read: a change would be a guess.
  const loadFailed = ref(false)

  // A language the list does not know (a locale set in wp-admin) is shown under its own code.
  const items = computed(() => {
    const codes = current.value && !WP_LANGUAGES.includes(current.value) ? [current.value, ...WP_LANGUAGES] : WP_LANGUAGES
    return codes.map(code => ({ title: WP_LANGUAGES.includes(code) ? t(`languages.${code}`) : code, value: code }))
  })

  const displayText = computed(() => items.value.find(item => item.value === current.value)?.title ?? '-')

  async function load (): Promise<void> {
    try {
      current.value = await getSiteLanguage(props.instanceId)
    } catch (error) {
      loadFailed.value = true
      alerts.addAlert({ success: false, errorMessage: getErrorMessage(error) })
    } finally {
      loading.value = false
    }
  }

  async function onChange (value: string | null): Promise<void> {
    if (!value || value === current.value || saving.value) {
      return
    }
    saving.value = true
    try {
      await setSiteLanguage(props.instanceId, value)
      current.value = value
      alerts.addAlert({ success: true, successMessage: t('notification.instance.siteLanguage.success') })
    } catch (error) {
      // The editor keeps the language the site still has.
      alerts.addAlert({ success: false, errorMessage: getLongCallErrorMessage(error, key => t(key)) })
    } finally {
      saving.value = false
    }
  }

  onMounted(() => {
    void load()
  })
</script>
