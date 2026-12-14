import type { HostingService } from '@/views/hosting/hosting.types'
import type { SftpAccount } from './sftp.api'
import type { Translate } from '@/shared/i18n/translate'
import type { LegacySortHeader } from '@/shared/ui/data-iterator/sort-model'

/** A list row: the API item plus the fields the page computes while mapping the response. */
export interface SftpRow extends SftpAccount {
  updated_at_text: string
  infoButtonLoading: boolean
  actions: string[]
}

/** Legacy headers: SFTP has no directory or usage column, unlike FTP. */
export const sftpHeaders: LegacySortHeader[] = [
  { text: 'user', value: 'user', sortable: true },
  { text: 'updated', value: 'updated_at', sortable: true },
  { text: 'actions', value: 'actions' },
]

/** The map: every row takes the account's `meta.actions`, `updated_at_text` is relative time or `-`. */
export function toSftpRow (account: SftpAccount, actions: string[], fromNow: (date: string) => string): SftpRow {
  return {
    ...account,
    updated_at_text: account.updated_at ? fromNow(account.updated_at) : '-',
    infoButtonLoading: false,
    actions,
  }
}

export interface SftpMenuAction {
  id: 'disconnect' | 'access'
  title: string
  icon: string
  iconSize: string
}

/**
 * Only "Disconnect all". "Manage SSH access" stays hidden even when the plan
 * lets the user enable SSH: the Engine cannot change an account's access type
 * yet, so the panel refuses every value and the dialog could only fail.
 * `service` and `variant` stay for when it returns.
 */
export function sftpMenuActions (t: Translate, _service: HostingService, _variant: 'hosting' | 'project' = 'hosting'): SftpMenuAction[] {
  return [
    { id: 'disconnect', title: t('button.disconnect.all'), icon: '$logout', iconSize: '20' },
  ]
}
