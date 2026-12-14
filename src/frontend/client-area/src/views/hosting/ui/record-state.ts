// The state of one record in `RecordConfiguration`: the E-mail pages know two (configured, failed), the mail DNS dialog adds `wrong`.

export type RecordState = 'ok' | 'missing' | 'wrong'

export type RecordSectionKey = 'spf' | 'dkim' | 'dmarc' | 'mx'

/** Label key and class of the chip of a state. `ok` and `missing` keep the texts and classes of the E-mail pages. */
export const RECORD_STATE_CHIPS: Readonly<Record<RecordState, { labelKey: string, className: string, status: 'primary' | 'error' | 'warning' }>> = {
  ok: { labelKey: 'heading.hosting.emailAddress.emailDomain.record.configured', className: 'configured', status: 'primary' },
  missing: { labelKey: 'heading.hosting.emailAddress.emailDomain.record.failed', className: 'failed', status: 'error' },
  wrong: { labelKey: 'heading.hosting.emailAddress.emailDomain.record.wrong', className: 'wrong', status: 'warning' },
}
