import type { LoginDetails } from '@/views/hosting/ui/login-details'
import type { FtpDomain, FtpServerInfo } from './ftp.api'
import type { Translate } from '@/shared/i18n/translate'
// Pure builders: the view owns the modal state, the values and the requests.
import type { FieldRule } from '@/shared/ui/form/field-rule'
import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
import type {
  ModalCheckboxField,
  ModalGeneratePasswordField,
  ModalTextField,
  ModalTextSelectField,
} from '@/shared/ui/modal/basic-modal.types'
import { escapeHtml } from '@/shared/format/escape-html'
import { cancelButton } from '@/shared/ui/modal/action-modal'

export type FtpModalKind = 'add' | 'edit' | 'info' | 'delete'

/** The field types the FTP modals use (Add and Delete have fields; Info has none). */
export type FtpModalField = ModalTextField | ModalTextSelectField | ModalGeneratePasswordField | ModalCheckboxField

/** The values the modal fields write into. */
export type FtpFormValues = Record<string, unknown>

export interface FtpModal {
  kind: FtpModalKind
  title: string
  icon: string
  color?: string
  /** Trusted HTML (`v-html`): API values in it are escaped. */
  message?: string
  buttons: ModalButton[]
  fields: FtpModalField[]
  /** What the form starts with (the seed of Add). */
  initialValues: FtpFormValues
  /** The login details the Info modal shows in its body. */
  details?: LoginDetails
}

/**
 * The key a field writes to: the select part of a `text-select` is not used as its name. Typed structurally so the SFTP modal
 * fields (no `text-select`) use it too.
 */
export function modalFieldName (field: { type: string, name?: string, textName?: string }): string {
  return (field.type === 'text-select' ? field.textName : field.name) ?? ''
}

/**
 * Legacy username rules, run on the whole `user@domain` value. The fourth rule is ours: the username goes into the DELETE path
 * unencoded (`ftp.api.ts`, as legacy does), so `/`, `?`, `#` and `%` would change the request.
 */
function usernameRules (t: Translate): FieldRule[] {
  const label = t('form.label.username')
  return [
    value => !!value || t('form.validation.required', { field: label }),
    value => (!!value && /.+@.+/.test(String(value))) || t('form.validation.invalid', { field: label }),
    value => {
      const text = String(value ?? '')
      const at = text.lastIndexOf('@')
      return !text || at === -1 || !text.slice(0, Math.max(0, at)).includes('@') || t('form.validation.invalid', { field: label })
    },
    value => !/[/?#%]/.test(String(value ?? '')) || t('form.validation.invalid', { field: label }),
  ]
}

/** The username rules for a project with one domain: the field holds only the user part (no `@`, no characters that change the DELETE path). */
function userPartRules (t: Translate): FieldRule[] {
  const label = t('form.label.username')
  return [
    value => !!value || t('form.validation.required', { field: label }),
    value => !/[@/?#%]/.test(String(value ?? '')) || t('form.validation.invalid', { field: label }),
  ]
}

/** The server asks an FTP password only for a length (`min:8`), no character classes. */
const FTP_PASSWORD_MIN_LENGTH = 8

function passwordRules (t: Translate): FieldRule[] {
  const label = t('form.label.password')
  return [
    value => !!value || t('form.validation.required', { field: label }),
    value => (!!value && String(value).length >= FTP_PASSWORD_MIN_LENGTH) || t('form.validation.minLength', { field: label, length: FTP_PASSWORD_MIN_LENGTH }),
    value => String(value ?? '').length <= 255 || t('form.validation.maxLength', { field: label, length: 255 }),
  ]
}

function ftpPasswordHint (t: Translate): string {
  return t('form.hint.passwordMinLength', { length: FTP_PASSWORD_MIN_LENGTH, defaultValue: 'Use at least {{length}} characters.' })
}

/**
 * The username check: the three rules on `user@domain`. The text-select rules show their error on blur
 * (`TextSelectInput`); submit only blocks.
 */
export function isUsernameValid (t: Translate, user: string, domain: string): boolean {
  const value = `${user}@${domain}`
  return usernameRules(t).every(rule => rule(value) === true)
}

export function addFtpModal (t: Translate, options: { domains: FtpDomain[], homedir?: string, usageSupported: boolean }): FtpModal {
  // One domain: a plain username field and no domain is sent (the server uses the main domain). Otherwise the user picks the domain.
  const singleDomain = options.domains.length === 1
  const usernameField: FtpModalField = singleDomain
    ? {
        type: 'text',
        label: t('form.label.username'),
        name: 'user',
        tooltip: 'tooltip.add_ftp_account.username',
        rules: userPartRules(t),
      }
    : {
        type: 'text-select',
        label: t('form.label.username'),
        tooltip: 'tooltip.add_ftp_account.username',
        textName: 'user',
        selectName: 'domain',
        suffix: '@',
        options: options.domains.map(item => ({ label: item.domain, value: item.domain })),
        rules: usernameRules(t),
      }
  const fields: FtpModalField[] = [
    usernameField,
    {
      type: 'generatePassword',
      label: t('form.label.password'),
      name: 'password',
      tooltip: 'tooltip.add_ftp_account.password',
      rules: passwordRules(t),
      hint: ftpPasswordHint(t),
    },
    {
      type: 'text',
      label: t('form.label.directory'),
      name: 'directory',
      tooltip: 'tooltip.add_ftp_account.directory',
      prefix: options.homedir,
    },
  ]

  if (options.usageSupported) {
    fields.push(
      {
        type: 'checkbox',
        label: t('form.label.unlimitedQuota'),
        name: 'unlimited_quota',
        tooltip: 'tooltip.add_ftp_account.unlimited_quota',
      },
      {
        type: 'text',
        label: t('form.label.quota'),
        name: 'quota',
        tooltip: 'tooltip.add_ftp_account.quota',
        hidden: true,
      },
    )
  }

  return {
    kind: 'add',
    title: t('heading.hosting.ftp.modal.add.title'),
    icon: '$plus',
    buttons: [{ id: 'add', label: t('button.ftp.add'), color: 'primary' }, cancelButton(t)],
    fields,
    initialValues: singleDomain ? { unlimited_quota: true } : { domain: options.domains[0]?.domain, unlimited_quota: true },
  }
}

/** An unlimited account is sent with `quota = 0`; the other values go as they are. An unset domain is left out. */
export function buildCreatePayload (values: FtpFormValues): FtpFormValues {
  const payload: FtpFormValues = values.unlimited_quota ? { ...values, quota: 0 } : { ...values }
  if (!payload.domain) {
    delete payload.domain
  }
  return payload
}

export function editFtpModal (t: Translate, item: { user: string }): FtpModal {
  return {
    kind: 'edit',
    title: t('heading.hosting.ftp.modal.update.title'),
    icon: '$edit',
    message: `<b>${t('heading.hosting.ftp.modal.update.info')}:</b> ${escapeHtml(item.user)}`,
    buttons: [{ id: 'update', label: t('button.update'), color: 'primary' }, cancelButton(t)],
    fields: [
      {
        type: 'generatePassword',
        label: t('form.label.password'),
        name: 'password',
        tooltip: 'tooltip.edit_ftp_account.password',
        rules: passwordRules(t),
        hint: ftpPasswordHint(t),
      },
    ],
    initialValues: { password: null },
  }
}

/** A 422's password messages; null for any other failure. */
export function ftpPasswordRefusal (error: unknown): string[] | null {
  const response = (error as { response?: { status?: number, data?: { errors?: unknown } } } | null | undefined)?.response
  if (response?.status !== 422) {
    return null
  }
  const bag = (response.data?.errors && typeof response.data.errors === 'object' ? response.data.errors : {}) as Record<string, unknown>
  const password = bag.password
  if (password === undefined) {
    return null
  }
  const messages = (Array.isArray(password) ? password : [password]).map(String)
  return messages.length > 0 ? messages : null
}

export function withoutFtpPasswordMessage (modal: FtpModal): FtpModal {
  if (!modal.fields.some(field => field.type === 'generatePassword' && field.errorMessages?.length)) {
    return modal
  }
  return {
    ...modal,
    fields: modal.fields.map(field => (field.type === 'generatePassword' ? { ...field, errorMessages: [] } : field)),
  }
}

/** The server's host and port for the account, shown by the login-details view. One primary Close. */
export function infoFtpModal (t: Translate, item: { user: string }, info: FtpServerInfo): FtpModal {
  return {
    kind: 'info',
    title: t('heading.hosting.ftp.modal.loginDetails.title'),
    icon: '$keyIcon',
    message: '',
    buttons: [{ ...cancelButton(t), label: t('button.close'), color: 'primary', customClass: undefined }],
    fields: [],
    initialValues: {},
    details: { kind: 'ftp', username: item.user, host: info.host, port: info.port },
  }
}

/** The required `confirm` checkbox gates the Delete button (`confirm-required` in the view). */
export function deleteFtpModal (t: Translate): FtpModal {
  return {
    kind: 'delete',
    title: t('heading.hosting.ftp.modal.delete.title'),
    icon: '$alertwarning',
    color: 'error',
    buttons: [{ id: 'delete', label: t('button.delete'), color: 'error' }, cancelButton(t)],
    fields: [
      {
        type: 'checkbox',
        label: t('form.confirmDelete.ftp'),
        name: 'confirm',
        message: `<b>${t('message.confirmAction')}</b>`,
        required: true,
      },
    ],
    initialValues: {},
  }
}

/** On a change of `unlimited_quota`: the quota field is shown only while the account is not unlimited. */
export function toggleQuotaHidden (fields: FtpModalField[], unlimited: boolean): void {
  for (const field of fields) {
    if (modalFieldName(field) === 'quota') {
      field.hidden = unlimited
    }
  }
}
