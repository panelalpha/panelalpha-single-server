import type { Device } from './account.api'
// The modals and the outcome of each request.
import type { Translate } from '@/shared/i18n/translate'
import type { ModalButton } from '@/shared/ui/modal/basic-modal-buttons'
import type { ModalCheckboxField } from '@/shared/ui/modal/basic-modal.types'
import { escapeHtml } from '@/shared/format/escape-html'
import { cancelButton } from '@/shared/ui/modal/action-modal'

export type DeviceModalKind = 'forget' | 'mass-forget' | 'logout'

export interface DeviceModal {
  kind: DeviceModalKind
  title: string
  /** Trusted HTML (`v-html` in the modal): the ip is escaped. */
  message: string
  color: 'error'
  icon: '$alertwarning'
  /** The required `confirm` checkbox, rendered in the modal's form. */
  confirmField: ModalCheckboxField
  buttons: ModalButton[]
  /** The devices the action runs on (one for forget and logout). */
  devices: Device[]
}

/** The `<b>ip</b>` of the modal copy; the ip comes from the API, so it is escaped. */
function boldIp (device: Device): string {
  return `<b>${escapeHtml(device.ip_address)}</b>`
}

function confirmField (t: Translate, labelKey: string, count?: number): ModalCheckboxField {
  return {
    type: 'checkbox',
    name: 'confirm',
    required: true,
    message: `<b>${t('message.confirmAction')}</b>`,
    label: t(labelKey, count === undefined ? undefined : { count }),
  }
}

/** Legacy `resetModal` buttons: the action first, then Cancel (`customClass: cancel-btn`). */
function buttons (t: Translate, id: string, label: string): ModalButton[] {
  return [
    { id, label, color: 'error' },
    cancelButton(t),
  ]
}

export function forgetDeviceOptions (t: Translate, device: Device): DeviceModal {
  return {
    kind: 'forget',
    title: t('heading.accountPage.modal.device.forget.title', { count: 1 }),
    message: t('heading.accountPage.modal.device.forget.info', { count: 1, ip: boldIp(device) }),
    color: 'error',
    icon: '$alertwarning',
    confirmField: confirmField(t, 'form.confirmDelete.forgetDevice', 1),
    buttons: buttons(t, 'forget', t('button.device.forget', { count: 1 })),
    devices: [device],
  }
}

/**
 * The list has a row per session, so one device signed in twice is selected twice: it is forgotten once (a second
 * POST would answer 404 "Not found" after the first had worked) and counted once. One device names its ip, as the
 * singular `info` does for a single forget; the plural ignores it.
 */
export function massForgetOptions (t: Translate, selected: Device[]): DeviceModal {
  const devices = selected.filter((device, index) => selected.findIndex(other => other.device_id === device.device_id) === index)
  const count = devices.length
  return {
    kind: 'mass-forget',
    title: t('heading.accountPage.modal.device.forget.title', { count }),
    message: t('heading.accountPage.modal.device.forget.info', count === 1 ? { count, ip: boldIp(devices[0]!) } : { count }),
    color: 'error',
    icon: '$alertwarning',
    confirmField: confirmField(t, 'form.confirmDelete.forgetDevice', count),
    buttons: buttons(t, 'forget', t('button.device.forget', { count })),
    devices,
  }
}

export function logoutDeviceOptions (t: Translate, device: Device): DeviceModal {
  return {
    kind: 'logout',
    title: t('heading.accountPage.modal.device.logout.title'),
    message: t('heading.accountPage.modal.device.logout.info', { ip: boldIp(device) }),
    color: 'error',
    icon: '$alertwarning',
    confirmField: confirmField(t, 'form.confirmDelete.logoutDevice'),
    buttons: buttons(t, 'logout', t('button.logout')),
    devices: [device],
  }
}

/** Legacy: a 200 reloads the list; any other success (204 for the current device) ends the session. */
export function deviceActionOutcome (status: number): 'reload' | 'login' {
  return status === 200 ? 'reload' : 'login'
}

/** Legacy mass forget: only a 204 among the answers ends the session; everything else reloads. */
export function massForgetOutcome (statuses: number[]): 'reload' | 'login' {
  return statuses.includes(204) ? 'login' : 'reload'
}

/** Legacy hard-coded copy of a successful logout (not an i18n key). */
export const LOGOUT_SUCCESS_MESSAGE = 'Device has been logged off'
