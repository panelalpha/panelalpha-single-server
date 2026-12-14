<template>
  <AppDialog
    v-model="open"
    overlay
    scroll-lock="mobile"
    transition="custom-dialog-transition"
  >
    <BasicModal
      :buttons="[cancelButton(t)]"
      class="card-width-560"
      data-testid="ssl-check-modal"
      icon="$lock"
      :message="t('heading.instance.advanced.security.sslCheck.info', { domain: escapeHtml(domain) })"
      :title="t('heading.instance.advanced.security.sslCheck.title')"
      @button-click="open = false"
      @modal-close="open = false"
    >
      <Loader
        v-if="loading"
        data-testid="ssl-check-loading"
        :size="40"
      />

      <AppMessage
        v-else-if="errorMessage"
        data-testid="ssl-check-error"
        variant="error"
      >
        {{ errorMessage }}
      </AppMessage>

      <div
        v-else
        class="ssl-check"
      >
        <section
          v-for="block in blocks"
          :key="block.side"
          class="ssl-check__block"
          :data-testid="`ssl-check-${block.side}`"
        >
          <div class="d-flex align-center justify-space-between ga-2">
            <h6 class="ssl-check__title">
              {{ t(`heading.instance.advanced.security.sslCheck.${block.side}`) }}
            </h6>

            <StatusLabel
              :data-testid="`ssl-check-${block.side}-status`"
              :status="block.color"
            >
              {{ t(`heading.instance.advanced.security.sslCheck.status.${block.status}`) }}
            </StatusLabel>
          </div>

          <dl
            v-if="block.issuer || block.names.length > 0 || block.expiresAt"
            class="ssl-check__facts"
          >
            <template v-if="block.issuer">
              <dt>{{ t('heading.instance.advanced.security.sslCheck.issuer') }}</dt>
              <dd>{{ block.issuer }}</dd>
            </template>

            <template v-if="block.names.length > 0">
              <dt>{{ t('heading.instance.advanced.security.sslCheck.names') }}</dt>
              <dd>{{ block.names.join(', ') }}</dd>
            </template>

            <template v-if="block.expiresAt">
              <dt>{{ t('heading.instance.advanced.security.sslCheck.expires') }}</dt>
              <dd>{{ formatDate(block.expiresAt) }}</dd>
            </template>
          </dl>

          <p
            v-else-if="block.error"
            class="ssl-check__error mb-0"
          >
            {{ block.error }}
          </p>

          <AppMessage
            v-if="block.notInstalled"
            class="mt-3"
            variant="warning"
          >
            {{ t('heading.instance.advanced.security.sslCheck.notInstalled') }}
          </AppMessage>
        </section>
      </div>
    </BasicModal>
  </AppDialog>
</template>

<script lang="ts" setup>
  // "Check what visitors see": the certificate the domain really serves, from the internet and from the server.
  // The request starts when the dialog opens (`open(instanceId, domain)`); a refusal shows in the dialog.
  import type { SslCheckBlock } from './ssl-check'
  import { useTranslation } from 'i18next-vue'
  import { ref } from 'vue'
  import { getSslCheck } from '@/entities/ssl/ssl-certificates.api'
  import { getErrorMessage } from '@/shared/api/error-message'
  import { escapeHtml } from '@/shared/format/escape-html'
  import { useDateFormat } from '@/shared/time/use-date-format'
  import Loader from '@/shared/ui/loader/Loader.vue'
  import AppMessage from '@/shared/ui/message/AppMessage.vue'
  import { cancelButton } from '@/shared/ui/modal/action-modal'
  import AppDialog from '@/shared/ui/modal/AppDialog.vue'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'
  import { useBodyScrollLock } from '@/shared/ui/modal/body-scroll-lock'
  import StatusLabel from '@/shared/ui/status-label/StatusLabel.vue'
  import { sslCheckBlocks } from './ssl-check'

  const { t } = useTranslation()
  const formatDate = useDateFormat()

  const open = ref(false)
  const loading = ref(false)
  const domain = ref('')
  const blocks = ref<SslCheckBlock[]>([])
  const errorMessage = ref('')
  // A newer open drops the answer of an older request.
  let requestSeq = 0

  useBodyScrollLock(open)

  async function openCheck (instanceId: number | string, name: string): Promise<void> {
    const seq = ++requestSeq
    domain.value = name
    blocks.value = []
    errorMessage.value = ''
    loading.value = true
    open.value = true
    try {
      const result = await getSslCheck(instanceId, name)
      if (seq === requestSeq) {
        blocks.value = sslCheckBlocks(result)
      }
    } catch (error) {
      if (seq === requestSeq) {
        errorMessage.value = getErrorMessage(error)
      }
    } finally {
      if (seq === requestSeq) {
        loading.value = false
      }
    }
  }

  defineExpose({ open: openCheck })
</script>

<style lang="scss" scoped>
.ssl-check {
  display: flex;
  flex-direction: column;
  gap: 16px;
  text-align: start;
}

.ssl-check__block {
  padding: 12px 16px;
  border: 1px solid var(--v-gray-lighten2);
  border-radius: 8px;
}

.ssl-check__title {
  margin: 0;
}

.ssl-check__facts {
  display: grid;
  grid-template-columns: max-content 1fr;
  gap: 4px 16px;
  margin: 12px 0 0;

  dt {
    font-weight: 600;
  }

  dd {
    margin: 0;
    overflow-wrap: anywhere;
  }
}

.ssl-check__error {
  margin-top: 12px;
}
</style>
