<?php

/*
 * The backup key (`BackupKey\BackupKeys`) the panel gives its Engines to seal
 * the secret values of backup and template manifests (`backup_manifest_key`).
 */
return [
    'refusals' => [
        'backup_key_already_enabled' => 'A backup key already exists. Rotate it to start using a new one.',
        'backup_key_not_enabled' => 'No backup key exists yet. Enable the backup key first.',
        'backup_keys_full' => 'The panel already keeps 16 backup keys, as many as a server holds. Remove an earlier key that no backup or template needs any more, then try again.',
        'backup_key_not_found' => 'The panel keeps no backup key with that fingerprint.',
        'backup_key_is_current' => 'The current backup key cannot be removed: the servers would write new backups unprotected and could no longer restore the protected ones. Rotate the key instead.',
        'backup_key_in_use' => 'This backup key still protects backups or templates, which could no longer be restored without it. Delete them first, or keep the key.',
        'backup_key_invalid' => 'This is not a backup key. Paste the key (44 characters, as exported) or the whole content of the recovery file.',
        'backup_keys_unreadable' => 'The panel cannot read its stored backup key any more (its application key changed). Import the key from your recovery file.',
        'backup_keys_busy' => 'Another change to the backup keys is still running. Wait until it has finished, then try again.',
    ],

    // What a server's last sync ended with, shown beside the server.
    'engine' => [
        'backup_keys_full' => 'This server already holds 16 backup keys, so it could not take the key of the panel. Remove a key the server no longer needs by running pae backup:key:forget on the server, then synchronise again.',
        'unreachable' => 'The server could not be reached. The key is sent again at the next check.',
        'not_configured' => 'The connection to this server is not set up.',
        'refused' => 'The server refused the backup key: :error',
    ],

    // One server's state while the panel's key is in use, shown beside the
    // server (its row and its page) and in the backup key settings.
    'notice' => [
        'outdated' => 'This server runs a PanelAlpha Engine that cannot use the panel\'s backup key. Until its Engine is updated to 2.5.0 or later, protected backups of other servers and protected templates cannot be restored or installed here. Its own backups are written unprotected.',
        'unreadable' => 'This server can no longer read its backup keys, so its backups fail and protected backups and templates cannot be restored here. The panel sets the key again at the next check; to do it at once, use Backup key > Synchronise now.',
        'out_of_sync' => 'This server does not hold the panel\'s current backup key yet. Until it does, protected backups of other servers and protected templates may not restore here. The panel gives it the key at the next check; to do it at once, use Backup key > Synchronise now.',
    ],

    // The recovery file export of an account with two-factor authentication
    // (BackupKey\BackupKeyExportCode), on the `code` field.
    'export_code_required' => 'Enter the code from your authenticator app to export the recovery file.',
    'export_code_invalid' => 'The entered code is invalid.',

    // A restore, a copy or a template install an Engine refused with 409
    // `backup_key_mismatch`, after the panel could not give it the key.
    'mismatch' => 'This backup or template is protected with a backup key the server does not hold (fingerprint :fingerprint), so it cannot be restored there. The key has to be imported in the panel\'s backup key settings; contact your provider.',
    'mismatch_unknown' => 'This backup or template is protected with a backup key the server does not hold, so it cannot be restored there. The key has to be imported in the panel\'s backup key settings; contact your provider.',
    // The same refusal as the administrator reads it.
    'mismatch_admin' => 'It is protected with the backup key :fingerprint, which the server does not hold and the panel does not keep. Import that key (Backup key > Import key), then try again.',
    'mismatch_admin_unknown' => 'It is protected with a backup key the server does not hold. Synchronise the backup key (Backup key > Synchronise now), or import the key it was protected with, then try again.',
];
