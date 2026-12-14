<template>
  <SourceInfoCardShell
    :chip="chip"
    :title="t('heading.instance.siteDetails.installation.title')"
  >
    <!-- A failed install is the project's state, not "WordPress is not installed": the site does not exist yet. -->
    <SourceInfoRow
      :data-testid="installFailed ? 'installation-failed' : undefined"
      :empty="installFailed ? t('message.status.install.failed') : t('message.status.install.no')"
      :label="t('general.wordpress')"
      :value="installFailed ? '' : (wordpress.version ?? '')"
    >
      <template
        v-if="installFailed"
        #action
      >
        <AppButton
          data-testid="installation-retry"
          kind="secondary"
          size="x-small"
          @click="emit('action-button-retry', instance)"
        >
          {{ t('button.try') }}
        </AppButton>
      </template>
    </SourceInfoRow>

    <SourceInfoRow
      :empty="woocommerce.installing ? t('message.status.install.inProgress') : t('message.status.install.no')"
      :label="t('general.woocommerce')"
      :value="woocommerce.version ?? ''"
    >
      <template
        v-if="showInstallWoocommerce"
        #action
      >
        <AppButton
          kind="secondary"
          size="x-small"
          @click="emit('action-button-install-woocommerce', instance)"
        >
          {{ t('button.installNow') }}
        </AppButton>
      </template>
    </SourceInfoRow>

    <template
      v-if="action"
      #actions
    >
      <AppButton
        v-if="action === 'current'"
        key="current"
        block
        class="font-weight-bold current-button"
        disabled
        kind="primary"
        :loading="instance.hasUpdateInProgress()"
      >
        <v-icon
          icon="$checkcircle"
          size="16"
        />

        <span v-if="woocommerce.version">{{ t('heading.instance.siteDetails.installation.current.system') }}</span>

        <span v-else>{{ t('heading.instance.siteDetails.installation.current.wordpress') }}</span>
      </AppButton>

      <AppButton
        v-else
        key="update"
        block
        class="font-weight-bold"
        kind="primary"
        :loading="instance.hasUpdateInProgress()"
        @click="onUpdateClick"
      >
        <v-icon icon="$update" size="16" />
        <span v-if="wordpress.updateAvailable">{{ t('button.wordpress.update') }}</span>
        <span v-else>{{ t('button.woocommerce.update') }}</span>
      </AppButton>
    </template>
  </SourceInfoCardShell>
</template>

<script lang="ts" setup>
  // List layout: a status chip in the title, the WordPress and WooCommerce rows with a small row button, one action.
  // The update modal is owned by the frame: the card emits `action-button-update` (WordPress) or `action-update-woocommerce`.
  // The WooCommerce install and the retry of a failed install are emitted for the frame too.
  import type { InstanceResource } from '@/entities/project/instance-resource'
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import SourceInfoCardShell from '@/views/projects/project/general/cards/SourceInfoCardShell.vue'
  import { installationChip } from '@/views/projects/project/general/source-info'
  import SourceInfoRow from '@/views/projects/project/general/ui/SourceInfoRow.vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import { versionGreater } from '@/shared/version/compare-versions'

  const props = defineProps<{
    instance: InstanceResource
  }>()

  const emit = defineEmits<{
    'action-button-update': [instance: InstanceResource]
    'action-button-retry': [instance: InstanceResource]
    'action-update-woocommerce': []
    'action-button-install-woocommerce': [instance: InstanceResource]
  }>()

  const { t } = useTranslation()

  const wordpress = computed(() => ({
    version: props.instance.status.wordpress,
    updateAvailable: versionGreater(props.instance.status.wordpress_available, props.instance.status.wordpress),
  }))

  const woocommerce = computed(() => ({
    version: props.instance.status.woocommerce,
    installing: props.instance.status.woocommerce_installing === true,
    updateAvailable: versionGreater(props.instance.status.woocommerce_available, props.instance.status.woocommerce),
  }))

  const installFailed = computed(() => props.instance.hasInstallFailed())
  const anyUpdate = computed(() => wordpress.value.updateAvailable || woocommerce.value.updateAvailable)

  const chip = computed(() => {
    const item = installationChip({
      installFailed: installFailed.value,
      updateInProgress: props.instance.hasUpdateInProgress(),
      updateAvailable: anyUpdate.value,
      wordpressVersion: wordpress.value.version ?? '',
    })
    return item
      ? { status: item.status, icon: item.icon, text: t(item.key, { defaultValue: item.defaultValue }) }
      : null
  })

  // "Install Now" for WooCommerce: nothing installed, nothing running, the privilege, and no failed install.
  const showInstallWoocommerce = computed(() => !woocommerce.value.version
    && !woocommerce.value.installing
    && !installFailed.value
    && props.instance.hasManagePluginsPrivilege())

  // The footer: the disabled current button, the update button, or no row.
  const action = computed<'current' | 'update' | null>(() => {
    if (!anyUpdate.value && wordpress.value.version) {
      return 'current'
    }
    return anyUpdate.value && props.instance.hasWordPressUpdatePrivilege() ? 'update' : null
  })

  function onUpdateClick (): void {
    if (wordpress.value.updateAvailable) {
      emit('action-button-update', props.instance)
      return
    }
    emit('action-update-woocommerce')
  }
</script>
