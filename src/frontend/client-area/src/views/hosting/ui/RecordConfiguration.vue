<template>
  <basic-modal
    :buttons="buttons"
    class="record-configuration-modal"
    :error="error"
    icon="$settings"
    :message="message"
    :title="title ?? t('heading.hosting.emailAddress.modal.show.spfdkimConfig')"
    @button-click="emit('close')"
    @modal-close="emit('close')"
  >
    <template #custom>
      <Loader
        v-if="loading"
        data-testid="record-configuration-loading"
        :size="40"
      />

      <div
        v-for="section in visibleSections"
        :key="section.key"
        class="record-box"
        :class="section.key === 'spf' ? '' : 'mt-8'"
      >
        <h5 class="record-box-title">
          <span>{{ section.title }}</span>

          <StatusLabel
            class="record-label ms-3"
            :class="RECORD_STATE_CHIPS[section.state].className"
            :status="RECORD_STATE_CHIPS[section.state].status"
            :value="t(RECORD_STATE_CHIPS[section.state].labelKey)"
          />
        </h5>

        <p class="record-box-desc p-d">
          {{ section.description }}
        </p>

        <p
          v-if="section.note"
          class="record-box-note p-d"
          :data-testid="`record-note-${section.key}`"
        >
          {{ section.note }}
        </p>

        <div
          v-if="section.records.length === 0"
          class="well well--gray py-3 px-4 mb-2"
        >
          {{ t('message.emptyTable.noRecords') }}
        </div>

        <template v-else>
          <div
            v-for="(record, index) in section.records"
            :key="index"
            class="well well--gray py-3 px-4 mb-2"
          >
            <ul class="record-box-list">
              <copy-record-item
                v-for="[name, value] in Object.entries(record)"
                :key="`${section.key}-${index}-${name}`"
                :label="t(`general.${name}`)"
                location="top"
                :value="String(value)"
              />
            </ul>
          </div>
        </template>
      </div>
    </template>
  </basic-modal>
</template>

<script lang="ts" setup>
  // Opened by the
  // records chip of the email domain selector (`EmailDomainSelector.vue`) on the Email Addresses and Forwarders screens. The screen
  // owns the `AppDialog` around it (no body scroll lock, as legacy); the card is the kit `BasicModal`.
  import type { DnsRecord } from './hosting.types'
  import type { RecordSectionKey, RecordState } from './record-state'
  import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
  import { useTranslation } from 'i18next-vue'
  import { computed } from 'vue'
  import Loader from '@/shared/ui/loader/Loader.vue'
  import { cancelButton } from '@/shared/ui/modal/action-modal'
  import BasicModal from '@/shared/ui/modal/BasicModal.vue'
  import CopyRecordItem from '@/shared/ui/record-box/CopyRecordItem.vue'
  import StatusLabel from '@/shared/ui/status-label/StatusLabel.vue'
  import { RECORD_STATE_CHIPS } from './record-state'

  // The E-mail pages pass SPF and DKIM with a configured flag (two states). The mail DNS dialog of a domain also passes DMARC and MX (a
  // section shows only when its list is passed), `states` (configured, failed or wrong for each section), `notes`, a title and a message.

  const props = withDefaults(defineProps<{
    spfRecords?: DnsRecord[]
    dkimRecords?: DnsRecord[]
    spfConfigured?: boolean
    dkimConfigured?: boolean
    dmarcRecords?: DnsRecord[]
    mxRecords?: DnsRecord[]
    /** The state of a section. A section without one is `ok` when its `*Configured` flag is set, else `missing`. */
    states?: Partial<Record<RecordSectionKey, RecordState>>
    /** A line under the description of a section. */
    notes?: Partial<Record<RecordSectionKey, string>>
    title?: string
    /** HTML under the title (the caller escapes what it puts in). */
    message?: string
    /** The records are on their way: a loader instead of the sections. */
    loading?: boolean
    error?: string
  }>(), {
    spfRecords: () => [],
    dkimRecords: () => [],
    spfConfigured: false,
    dkimConfigured: false,
    dmarcRecords: undefined,
    mxRecords: undefined,
    states: () => ({}),
    notes: () => ({}),
    title: undefined,
    message: undefined,
    loading: false,
    error: undefined,
  })

  const emit = defineEmits<{
    close: []
  }>()

  const { t } = useTranslation()

  // The only footer button is Cancel (legacy outlined Cancel; the kit card draws it as the plain text button of every modal).
  const buttons = computed<ModalButton[]>(() => [cancelButton(t)])

  interface Section {
    key: RecordSectionKey
    title: string
    description: string
    records: DnsRecord[]
    state: RecordState
    note?: string
  }

  const sections = computed<Section[]>(() => {
    const list: Section[] = [
      {
        key: 'spf',
        title: t('heading.hosting.emailAddress.emailDomain.record.spf'),
        description: t('heading.hosting.emailAddress.modal.show.allowEmail'),
        records: props.spfRecords,
        state: props.states.spf ?? (props.spfConfigured ? 'ok' : 'missing'),
      },
      {
        key: 'dkim',
        title: t('heading.hosting.emailAddress.emailDomain.record.dkim'),
        description: t('heading.hosting.emailAddress.modal.show.digitalSignature'),
        records: props.dkimRecords,
        state: props.states.dkim ?? (props.dkimConfigured ? 'ok' : 'missing'),
      },
    ]
    if (props.dmarcRecords !== undefined) {
      list.push({
        key: 'dmarc',
        title: t('heading.hosting.emailAddress.emailDomain.record.dmarc'),
        description: t('heading.hosting.domains.mailDns.description.dmarc'),
        records: props.dmarcRecords,
        state: props.states.dmarc ?? 'missing',
      })
    }
    if (props.mxRecords !== undefined) {
      list.push({
        key: 'mx',
        title: t('heading.hosting.emailAddress.emailDomain.record.mx'),
        description: t('heading.hosting.domains.mailDns.description.mx'),
        records: props.mxRecords,
        state: props.states.mx ?? 'missing',
      })
    }
    return list.map(section => ({ ...section, note: props.notes[section.key] }))
  })

  // No sections while the records load or when their call was refused (the error shows under the title).
  const visibleSections = computed(() => (props.loading || props.error ? [] : sections.value))

  // The copy rows are `CopyRecordItem`: each row has its own hover and clipboard state (legacy had one for the whole modal, but only
  // the row under the cursor shows a tooltip).
</script>

<style lang="scss" scoped>
.record-box {
  &-note {
    margin-bottom: 8px;
    color: var(--v-text-darken1);
  }

  &-title {
    display: flex;
    align-items: center;
    margin-bottom: 8px;
    color: var(--v-text-darken2);
    font-size: 18px;
    line-height: 24px;
  }
}
</style>
