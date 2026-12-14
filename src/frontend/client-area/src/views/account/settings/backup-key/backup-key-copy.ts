// The texts of the Backup key row of Settings > Backups and its dialogs. The keys are `settings.backupKey.*`; each has its English text as
// the `defaultValue` here (`backupKeyText`), for the ones the backend's translation does not have yet. A text there wins.
import type { Translate } from '@/shared/i18n/translate'

export const BACKUP_KEY_COPY = {
  'settings.backupKey.sections.key': 'Backup Key',
  'settings.backupKey.sections.earlier': 'Earlier Keys',

  'settings.backupKey.about': 'The panel creates one backup key and keeps it. The key protects the passwords and other secrets saved with each backup. With it, a reinstalled or new server of this panel can still restore your backups.',
  'settings.backupKey.notEncrypted': 'Only these secrets are protected. The files and databases in a backup are not encrypted.',
  'settings.backupKey.keepSafe': 'A backup protected with a key that nobody has any more cannot be restored on another server. Export the recovery file and keep it outside the panel.',
  'settings.backupKey.summary': 'Protects the passwords and other secrets in your backups.',
  'settings.backupKey.status.off': 'Not enabled',
  'settings.backupKey.status.active': 'Fingerprint: {{fingerprint}}',
  'settings.backupKey.status.waiting': 'Waiting for the PanelAlpha Engine update',
  'settings.backupKey.status.unreadable': 'Unreadable',
  'settings.backupKey.status.unknown': 'Status not loaded',
  'settings.backupKey.attention.unreadable': 'The panel can no longer read its key. Import it from your recovery file.',
  'settings.backupKey.attention.exportNeeded': 'Export the recovery file of the current key and keep it outside the panel.',
  'settings.backupKey.attention.unknownKeys': 'The server has a key that the panel does not have. Import it.',
  'settings.backupKey.attention.server': 'The server and the panel do not have the same keys.',
  'settings.backupKey.noDisable': 'Once turned on, the backup key cannot be turned off. To stop using a key, rotate it. New backups then use the new key.',

  'settings.backupKey.off.none': 'No backup key yet. The secrets in your backups are not protected.',
  'settings.backupKey.off.engineOutdated': 'Protection starts when the PanelAlpha Engine on the server is updated to 2.5.0 or later. You can enable the backup key now. The panel creates and keeps it, and sends it to the server after the update.',
  'settings.backupKey.waiting': 'The key exists, but the PanelAlpha Engine on the server is too old to use it. Update it to 2.5.0 or later. The panel then sends the key to the server automatically.',
  'settings.backupKey.unreadable': 'The panel can no longer read its stored backup key because its application key changed. Import the key from your recovery file.',

  'settings.backupKey.exportNeeded': 'The current backup key has never been exported. If this panel is lost, backups protected with it cannot be restored on another server. Export the recovery file now and keep it outside the panel.',
  'settings.backupKey.exported': 'Recovery file exported {{date}}',
  'settings.backupKey.exportedBy': 'Recovery file exported {{date}} by {{by}}',

  'settings.backupKey.fingerprint': 'Fingerprint',
  'settings.backupKey.created': 'Created',
  'settings.backupKey.server.label': 'Server',
  'settings.backupKey.server.in_sync': 'In sync. The server has the same keys as the panel.',
  'settings.backupKey.server.out_of_sync': 'Out of sync. The server does not have the same keys as the panel. Select Synchronize Now to fix this.',
  'settings.backupKey.server.pending': 'The key is being sent to the server.',
  'settings.backupKey.server.outdated': 'The PanelAlpha Engine on the server is too old to use the key. It gets the key automatically after you update to 2.5.0 or later.',
  'settings.backupKey.server.unreadable': 'The server cannot read its keys. This is being fixed automatically.',
  'settings.backupKey.server.error': 'The server could not accept the key.',
  'settings.backupKey.warnings.unknownKeys': 'The server has a key the panel does not have ({{fingerprints}}). Backups protected with it cannot be restored on another server until you import that key here.',

  'settings.backupKey.enable': 'Enable Backup Key',
  'settings.backupKey.export': 'Export Recovery File',
  'settings.backupKey.import': 'Import Key',
  'settings.backupKey.rotate': 'Rotate Key',
  'settings.backupKey.sync': 'Synchronize Now',
  'settings.backupKey.synced': 'The server\'s keys were checked against the panel\'s keys.',
  'settings.backupKey.rotateFull': 'The panel already keeps {{max}} backup keys, which is the most a server can hold. Remove an earlier key before you rotate.',

  'settings.backupKey.earlier.about': 'Kept so you can restore backups made before a rotation. Remove a key only when no backup needs it any more.',
  'settings.backupKey.earlier.created': 'Created {{date}}',

  'settings.backupKey.enableModal.title': 'Enable Backup Key',
  'settings.backupKey.enableModal.permanent': 'You cannot turn it off afterwards, only rotate it. You get the recovery file right after this. Keep it safe, outside the panel.',
  'settings.backupKey.enableModal.acknowledge': 'I understand that the backup key cannot be turned off and that I have to keep its recovery file',
  'settings.backupKey.enableModal.confirm': 'Enable Backup Key',
  'settings.backupKey.enabled': 'The backup key is on.',

  'settings.backupKey.rotateModal.title': 'Rotate backup key',
  'settings.backupKey.rotateModal.text': 'The panel creates a new key and uses it for new backups. The old key is kept as an earlier key, so your existing backups can still be restored.',
  'settings.backupKey.rotateModal.export': 'The recovery file you have does not include the new key. Export a new recovery file right after this.',
  'settings.backupKey.rotateModal.acknowledge': 'I will export the new recovery file and keep it',
  'settings.backupKey.rotateModal.confirm': 'Rotate Key',
  'settings.backupKey.rotated': 'The backup key was rotated.',

  'settings.backupKey.removeModal.title': 'Remove earlier key',
  'settings.backupKey.removeModal.text': 'The key {{fingerprint}} is removed from the panel and from the server. Backups protected with it can no longer be restored on another server.',
  'settings.backupKey.removeModal.safe': 'Remove an earlier key only when you no longer keep any backup made before the rotation. The server cannot tell the panel whether a key is still in use.',
  'settings.backupKey.removeModal.usage.counting': 'Counting the backups that still need this key...',
  'settings.backupKey.removeModal.usage.failed': 'The panel could not count the backups that still need this key.',
  'settings.backupKey.removeModal.usage.used_one': 'This key is still needed. {{count}} backup is protected with it, including backups kept from deleted projects. If you remove the key, you cannot restore this backup on another server.',
  'settings.backupKey.removeModal.usage.used_other': 'This key is still needed. {{count}} backups are protected with it, including backups kept from deleted projects. If you remove the key, you cannot restore these backups on another server.',
  'settings.backupKey.removeModal.usage.none': 'No backup on the server needs this key.',
  'settings.backupKey.removeModal.usage.unknown_one': '{{count}} backup was made before the server recorded how backups are protected. It may still need this key.',
  'settings.backupKey.removeModal.usage.unknown_other': '{{count}} backups were made before the server recorded how backups are protected. They may still need this key.',
  'settings.backupKey.removeModal.usage.unread': 'The server did not answer, so its backups could not be counted.',
  'settings.backupKey.removeModal.usage.notCounted': 'The server does not say how its backups are protected, so they could not be counted.',
  'settings.backupKey.removeModal.acknowledge': 'I understand that backups protected with this key can no longer be restored on another server',
  'settings.backupKey.removeModal.confirm': 'Remove Key',
  'settings.backupKey.removed': 'The earlier key was removed.',

  'settings.backupKey.exportModal.title': 'Recovery file',
  'settings.backupKey.exportModal.about': 'Whoever has this key can read the secrets in your backups. Keep the recovery file outside the panel, where only you can reach it.',
  'settings.backupKey.exportModal.key': 'Backup Key',
  'settings.backupKey.exportModal.show': 'Show',
  'settings.backupKey.exportModal.hide': 'Hide',
  'settings.backupKey.exportModal.copy': 'Copy Backup Key',
  'settings.backupKey.exportModal.earlier_one': 'The file also holds {{count}} earlier key.',
  'settings.backupKey.exportModal.earlier_other': 'The file also holds {{count}} earlier keys.',
  'settings.backupKey.exportModal.download': 'Download Recovery File',
  'settings.backupKey.exportModal.codeAbout': 'Your account uses two-factor authentication. Enter the code from your authenticator app to export the recovery file.',
  'settings.backupKey.exportModal.code': 'Authentication Code',
  'settings.backupKey.exportModal.codeSubmit': 'Export',

  'settings.backupKey.importModal.title': 'Import backup key',
  'settings.backupKey.importModal.about': 'Paste the key (44 characters) or the full content of a recovery file. You can also choose the file.',
  'settings.backupKey.importModal.field': 'Key or Recovery File',
  'settings.backupKey.importModal.required': 'Paste the key or the content of the recovery file.',
  'settings.backupKey.importModal.chooseFile': 'Choose Recovery File',
  'settings.backupKey.importModal.fileUnreadable': 'The file could not be read.',
  'settings.backupKey.importModal.confirm': 'Import Key',
  'settings.backupKey.imported.current': 'The key {{fingerprint}} is now the backup key of the panel.',
  'settings.backupKey.imported.earlier': 'The key {{fingerprint}} is kept as an earlier key, so older backups can still be restored.',
  'settings.backupKey.imported.held': 'The panel already had the key {{fingerprint}}.',
  'settings.backupKey.imported.serverHeld': 'The server already had it.',
  'settings.backupKey.imported.serverGiven': 'The server did not have it yet. The panel sends it to the server.',
} as const

export type BackupKeyCopyKey = keyof typeof BACKUP_KEY_COPY

type PluralKey<K> = K extends `${infer Base}_one` ? Base : never

/** `t` for the tab's own counted keys (`<key>_one` / `<key>_other`). */
export function backupKeyCount (t: Translate): (key: PluralKey<BackupKeyCopyKey>, count: number) => string {
  return (key, count) => t(key, { count, defaultValue_one: BACKUP_KEY_COPY[`${key}_one`], defaultValue_other: BACKUP_KEY_COPY[`${key}_other`] })
}

/** `t` for the tab's own keys: the English text is the `defaultValue`. */
export function backupKeyText (t: Translate): (key: BackupKeyCopyKey, options?: Record<string, unknown>) => string {
  return (key, options = {}) => t(key, { defaultValue: BACKUP_KEY_COPY[key], ...options })
}
