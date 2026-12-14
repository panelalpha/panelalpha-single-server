<template>
  <AppDialog
    v-model="open"
    overlay
    :persistent="adding"
    scroll-lock="mobile"
    transition="custom-dialog-transition"
  >
    <BasicModal
      :key="render"
      ref="basic"
      :buttons="buttons"
      class="card-width-640 public-address-modal"
      data-testid="public-address-modal"
      :error="errorMessage"
      icon="$globe"
      :message="t('heading.hosting.domains.publicAddress.info', { domain: escapeHtml(domain) })"
      :submitting="adding"
      :title="t('heading.hosting.domains.publicAddress.title')"
      @button-click="onButton"
      @modal-close="open = false"
    >
      <template #custom>
        <Loader
          v-if="loading"
          data-testid="public-address-loading"
          :size="40"
        />

        <AppMessage
          v-else-if="listError"
          class="mb-4"
          data-testid="public-address-list-error"
          variant="error"
        >
          {{ listError }}
        </AppMessage>

        <p
          v-else-if="tunnels.length === 0"
          class="public-address__empty"
          data-testid="public-address-empty"
        >
          {{ t('heading.hosting.domains.publicAddress.empty') }}
        </p>

        <AddressList
          v-else
          data-testid="public-address-table"
        >
          <AddressListRow
            v-for="tunnel in tunnels"
            :key="tunnel.hostname"
            :address="tunnel.hostname"
            :copy-label="t('button.publicAddress.copy')"
            copy-test-id="public-address-copy"
            :copy-text="tunnelUrl(tunnel)"
            data-testid="public-address-row"
            :href="tunnelUrl(tunnel)"
            meta-test-id="public-address-meta"
            :meta-title="tunnel.valid_until ? formatDate(tunnel.valid_until) : ''"
          >
            <template #meta>
              <v-icon
                v-if="providerIcon(tunnel.provider)"
                aria-hidden="true"
                class="me-1"
                data-testid="public-address-row-icon"
                :icon="providerIcon(tunnel.provider)!"
                size="16"
              />
              {{ metaText(tunnel) }}
            </template>

            <template #extra>
              <StatusLabel
                v-if="isPreviewTunnel(tunnel)"
                class="mt-1"
                data-testid="public-address-preview"
                status="info"
              >
                {{ t('heading.hosting.domains.publicAddress.usedByPreview') }}
              </StatusLabel>
            </template>

            <template #actions>
              <AppButton
                v-if="!isPreviewTunnel(tunnel)"
                :aria-label="`${t('button.publicAddress.delete')}: ${tunnel.hostname}`"
                data-testid="public-address-delete"
                :disabled="adding || deletingHostname !== null"
                kind="row-action"
                :loading="deletingHostname === tunnel.hostname"
                :tooltip="t('button.publicAddress.delete')"
                @click="onDelete(tunnel)"
              >
                <v-icon icon="$thrash" />
              </AppButton>
            </template>
          </AddressListRow>
        </AddressList>

        <AddressListHeading>
          {{ t('heading.hosting.domains.publicAddress.add') }}
        </AddressListHeading>

        <ChoiceCardGrid
          v-if="providers.length > 1"
          :aria-label="t('heading.hosting.domains.publicAddress.form.provider')"
          class="public-address__providers"
          data-testid="public-address-providers"
        >
          <CheckboxBig
            v-for="provider in providers"
            :key="provider"
            :checked="values.provider === provider"
            :data-testid="`public-address-provider-${provider}`"
            name="public-address-provider"
            :title="providerLabel(provider)"
            :value="provider"
            @check="values.provider = provider"
          >
            <template #default>
              <v-icon
                v-if="providerIcon(provider)"
                aria-hidden="true"
                :data-testid="`public-address-provider-icon-${provider}`"
                :icon="providerIcon(provider)!"
                size="20"
              />
            </template>

            <template #custom>
              <span class="public-address__provider-hint">
                {{ providerHint(provider) }}
              </span>
            </template>
          </CheckboxBig>
        </ChoiceCardGrid>
      </template>

      <div
        class="public-address__fields"
        data-testid="public-address-fields"
      >
        <BasicModalField
          v-for="(field, index) in fields"
          :key="index"
          :field="field"
          :last="false"
          :model-value="fieldValue(field)"
          @update:model-value="setFieldValue(field, $event)"
        />
      </div>

      <AppMessage
        v-if="tokenMissing"
        class="mb-2"
        data-testid="public-address-token-hint"
        variant="warning"
      >
        <i18next :translation="t('heading.hosting.domains.publicAddress.tokenMissing')">
          <template #link>
            <router-link
              class="font-weight-bold"
              :to="securityPath"
            >
              {{ t('heading.hosting.domains.publicAddress.securityPage') }}
            </router-link>
          </template>
        </i18next>
      </AppMessage>
    </BasicModal>
  </AppDialog>
</template>

<script lang="ts" setup>
  // "Public address": the tunnel hostnames of one domain. The list loads when the dialog opens (`open(instanceId, domain)`): one row per address
  // with a copy button and a line for provider and expiry. Add posts a new one, the delete button removes one. The address the Preview button
  // opened (`purpose: 'preview'`) is listed but cannot be deleted here. The provider is picked with cards, shown only when there is a choice:
  // Cloudflare is offered for a container project only, and it needs the Cloudflare API token of the project (Security page).
  import type { Tunnel, TunnelProvider } from './tunnels.api'
  import type { ModalField } from '@/shared/ui/modal/basic-modal.types'
  import { useTranslation } from 'i18next-vue'
  import { computed, reactive, ref, useTemplateRef } from 'vue'
  import { CLOUDFLARE_TOKEN_KEY, isProjectSettingSet, listProjectSettings } from '@/entities/project/project-settings.api'
  import { useAlertsStore } from '@/shared/alerts/alerts.store'
  import { getErrorMessage } from '@/shared/api/error-message'
  import { escapeHtml } from '@/shared/format/escape-html'
  import { useSpaResourcePath } from '@/shared/session/use-spa-resource-path'
  import { fromNow } from '@/shared/time/from-now'
  import { useDateFormat } from '@/shared/time/use-date-format'
  import AddressList from '@/shared/ui/address-list/AddressList.vue'
  import AddressListHeading from '@/shared/ui/address-list/AddressListHeading.vue'
  import AddressListRow from '@/shared/ui/address-list/AddressListRow.vue'
  import AppButton from '@/shared/ui/buttons/AppButton.vue'
  import CheckboxBig from '@/shared/ui/buttons/CheckboxBig.vue'
  import Loader from '@/shared/ui/loader/Loader.vue'
  import AppMessage from '@/shared/ui/message/AppMessage.vue'
  import { cancelButton } from '@/shared/ui/modal/action-modal'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'
  import BasicModalField from '@/shared/ui/modal/BasicModalField.vue'
  import { useBodyScrollLock } from '@/shared/ui/modal/body-scroll-lock'
  import ChoiceCardGrid from '@/shared/ui/selection/ChoiceCardGrid.vue'
  import StatusLabel from '@/shared/ui/status-label/StatusLabel.vue'
  import { createBody, DEFAULT_TTL_MINUTES, isPreviewTunnel, needsCloudflareToken, providerOptions, TTL_OPTIONS } from './tunnels'
  import { createTunnel, deleteTunnel, listTunnels } from './tunnels.api'

  const props = defineProps<{
    /** A container project: Cloudflare is offered next to PanelAlpha Online. */
    isContainer: boolean
  }>()

  const { t } = useTranslation()
  const alerts = useAlertsStore()
  const formatDate = useDateFormat()
  const { spaPath } = useSpaResourcePath()

  const basic = useTemplateRef<{ validate: () => Promise<{ valid: boolean }> }>('basic')

  const open = ref(false)
  // Every open creates the `BasicModal` again, so its fields start clean.
  const render = ref(0)
  const loading = ref(false)
  const adding = ref(false)
  const deletingHostname = ref<string | null>(null)
  const instanceId = ref<number | string>(0)
  const domain = ref('')
  const tunnels = ref<Tunnel[]>([])
  const listError = ref('')
  const errorMessage = ref('')
  // `null` while unknown (not asked yet, or the read failed): that does not block Add.
  const tokenSet = ref<boolean | null>(null)
  const values = reactive<{ provider: TunnelProvider, hostname: string, ttl_minutes: number }>({
    provider: 'panelalpha',
    hostname: '',
    ttl_minutes: DEFAULT_TTL_MINUTES,
  })
  // A newer open drops the answers of an older one.
  let openSeq = 0

  useBodyScrollLock(open)

  const securityPath = computed(() => spaPath(`${instanceId.value}/advanced/security`))
  const tokenMissing = computed(() => needsCloudflareToken(values.provider, tokenSet.value))

  const providers = computed(() => providerOptions(props.isContainer))

  // The provider is not a field: the cards set `values.provider`, and the hostname rules follow it.
  const fields = computed<ModalField[]>(() => {
    const cloudflare = values.provider === 'cloudflare'
    return [
      {
        type: 'text',
        name: 'hostname',
        label: t('heading.hosting.domains.publicAddress.form.hostname'),
        placeholder: t(`heading.hosting.domains.publicAddress.form.hostnamePlaceholder.${cloudflare ? 'cloudflare' : 'panelalpha'}`),
        required: cloudflare,
      },
      {
        type: 'select',
        name: 'ttl_minutes',
        label: t('heading.hosting.domains.publicAddress.form.ttl'),
        options: TTL_OPTIONS.map(option => ({ label: t(`heading.hosting.domains.publicAddress.ttl.${option.key}`), value: option.value })),
      },
    ]
  })

  const buttons = computed(() => [
    {
      id: 'add',
      label: t('button.publicAddress.add'),
      color: 'primary',
      disabled: tokenMissing.value || loading.value || deletingHostname.value !== null,
      testId: 'public-address-add',
    },
    cancelButton(t),
  ])

  function providerLabel (provider: string): string {
    return provider === 'panelalpha' || provider === 'cloudflare' ? t(`heading.hosting.domains.publicAddress.provider.${provider}`) : provider
  }

  /** "PanelAlpha Online · Expires in 23 hours", or "· Never expires" when the address has no end. */
  function metaText (tunnel: Tunnel): string {
    const provider = providerLabel(tunnel.provider)
    return tunnel.valid_until
      ? t('heading.hosting.domains.publicAddress.meta.expires', { provider, time: fromNow(tunnel.valid_until) })
      : t('heading.hosting.domains.publicAddress.meta.never', { provider })
  }

  /** The brand mark of a provider; an unknown provider gets no icon. */
  function providerIcon (provider: string): string | null {
    if (provider === 'panelalpha') {
      return '$panelalphaMark'
    }
    return provider === 'cloudflare' ? '$cloudflare' : null
  }

  function providerHint (provider: TunnelProvider): string {
    return provider === 'cloudflare'
      ? t('heading.hosting.domains.publicAddress.providerHint.cloudflare')
      : t('heading.hosting.domains.publicAddress.providerHint.panelalpha')
  }

  function tunnelUrl (tunnel: Tunnel): string {
    return tunnel.url ?? `https://${tunnel.hostname}/`
  }

  function fieldValue (field: ModalField): unknown {
    return 'name' in field && field.name !== undefined ? (values as Record<string, unknown>)[field.name] : undefined
  }

  function setFieldValue (field: ModalField, value: unknown): void {
    if ('name' in field && field.name !== undefined) {
      (values as Record<string, unknown>)[field.name] = value
    }
  }

  async function loadTunnels (seq: number): Promise<void> {
    try {
      const list = await listTunnels(instanceId.value, domain.value)
      if (seq === openSeq) {
        tunnels.value = list
      }
    } catch (error) {
      if (seq === openSeq) {
        listError.value = getErrorMessage(error)
      }
    }
  }

  /** Only a container project can pick Cloudflare, so only then the token is looked up. A failed read leaves the state unknown. */
  async function loadTokenState (seq: number): Promise<void> {
    if (!props.isContainer) {
      return
    }
    try {
      const settings = await listProjectSettings(instanceId.value)
      if (seq === openSeq) {
        tokenSet.value = isProjectSettingSet(settings, CLOUDFLARE_TOKEN_KEY)
      }
    } catch {
      // The hint is a help only: the Engine still refuses a Cloudflare address without a token, and the refusal is shown.
    }
  }

  async function openDialog (id: number | string, name: string): Promise<void> {
    const seq = ++openSeq
    instanceId.value = id
    domain.value = name
    tunnels.value = []
    listError.value = ''
    errorMessage.value = ''
    tokenSet.value = null
    values.provider = 'panelalpha'
    values.hostname = ''
    values.ttl_minutes = DEFAULT_TTL_MINUTES
    deletingHostname.value = null
    adding.value = false
    render.value++
    loading.value = true
    open.value = true
    await Promise.all([loadTunnels(seq), loadTokenState(seq)])
    if (seq === openSeq) {
      loading.value = false
    }
  }

  async function add (): Promise<void> {
    if (adding.value || tokenMissing.value || (await basic.value?.validate())?.valid === false) {
      return
    }
    errorMessage.value = ''
    adding.value = true
    try {
      await createTunnel(instanceId.value, domain.value, createBody(values))
      alerts.addAlert({ success: true, successMessage: t('notification.hosting.publicAddress.add.success') })
      values.hostname = ''
      render.value++
      await loadTunnels(openSeq)
    } catch (error) {
      errorMessage.value = getErrorMessage(error)
    } finally {
      adding.value = false
    }
  }

  async function onDelete (tunnel: Tunnel): Promise<void> {
    if (deletingHostname.value !== null || isPreviewTunnel(tunnel)) {
      return
    }
    errorMessage.value = ''
    deletingHostname.value = tunnel.hostname
    try {
      await deleteTunnel(instanceId.value, domain.value, tunnel.hostname)
      tunnels.value = tunnels.value.filter(item => item.hostname !== tunnel.hostname)
      alerts.addAlert({ success: true, successMessage: t('notification.hosting.publicAddress.delete.success') })
    } catch (error) {
      errorMessage.value = getErrorMessage(error)
    } finally {
      deletingHostname.value = null
    }
  }

  function onButton (id: string): void {
    if (id === 'add') {
      void add()
    } else if (id === 'cancel') {
      open.value = false
    }
  }

  defineExpose({ open: openDialog })
</script>

<style lang="scss" scoped>
.public-address__empty {
  margin: 0 0 16px;
  text-align: start;
}

.public-address__providers {
  margin-bottom: 16px;

  // The icon sits above the card title, about 8px apart (mockup 612523).
  :deep(.checkbox-big__icon) {
    display: flex;
    margin-bottom: 8px;
  }
}

.public-address__provider-hint {
  margin-top: 4px;
  color: var(--v-text-darken1);
  font-size: 13px;
  font-weight: 400;
  text-align: center;
}

.public-address__fields {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 0 16px;

  @media (max-width: 599px) {
    grid-template-columns: 1fr;
  }
}
</style>
