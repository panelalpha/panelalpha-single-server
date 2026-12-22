<?php

/**
 * Panel strings that the Client Area sees inside structured payloads, not on
 * their own page. `self_signed` is the 1.x panel's certificate label, shown
 * instead of the Engine's issuer name for a self-signed certificate.
 */
return [
    'self_signed' => 'Self-Signed',

    // The 1.x entity names and refusal message a project in diagnostic mode
    // answers with (the paid `DiagnosticMode` seam).
    'instance' => 'project',
    'hosting_account' => 'hosting account',
    'entity_diagnostic_mode_enabled' => 'Managing the :entity is currently not possible (Diagnostic Mode). Please contact support for more details.',
    // The 1.x panel's text.
    'wordpress_sso_user_restricted' => 'WordPress SSO is restricted to your assigned account.',
    'wordpress_user_restricted' => 'You can change only the WordPress user assigned to you, and not its role.',

    // The WordPress import's connection test when the Engine answers
    // `plugin_outdated`: the old site serves only the retired
    // wordpress-migrator, which the Engine does not remove itself.
    'wordpress_import_plugin_outdated' => "The old site still runs the old 'wordpress-migrator' plugin, which the import no longer works with. Delete it from the old site in its WordPress admin panel (Plugins) and try again: the import installs PanelAlpha Migrator itself.",

    // project-usage: PUT /projects/{id}/limits.
    'limits_staging_refused' => 'Limits cannot be changed on a staging project.',
    'limit_unlimited_or_positive' => 'The :attribute must be -1 (no limit) or at least 1.',
    'limit_unlimited_or_min_cpu' => 'The :attribute must be -1 (no limit) or at least :min.',

    // The panel's password policy: bcrypt reads only the first 72 bytes.
    'password_too_many_bytes' => 'The :attribute must not be longer than :max bytes. A letter with an accent or another special character takes two or more bytes.',

    // POST /projects/install from a project template: the Engine copies only
    // within itself, so a template it cannot copy refuses the install instead
    // of installing a clean WordPress.
    'template_not_offered' => 'Installing a site from a template is not available.',
    'template_other_server' => 'This template is not available on your server yet.',
    'template_engine_outdated' => 'Your server cannot install a site from a template yet. Contact your provider.',
    'template_missing' => 'This template is no longer available. Contact your provider.',
    'template_damaged' => 'The site could not be made from the template: the template\'s data is damaged (checksum mismatch or missing files). Contact your provider.',
    'template_changed' => 'The template was changed while the site was being made. Try again.',
    'template_store_unreachable' => 'The template could not be read from its storage. Try again later or contact your provider.',
    'template_other_kind' => 'This template cannot be installed on this kind of project.',
    'template_schema_unsupported' => 'This template was saved by a newer server version than your server can read. Contact your provider.',
    'template_project_not_empty' => 'A site can be made from a template only in a project that holds nothing yet.',

    // A restore or copy onto another server than the one that took the
    // backup (read from remote backup storage by its manifest): the Engine's
    // refusal codes, and what such a restore leaves out.
    'other_server_local' => 'This backup is kept on its server\'s own disk, so it can only be restored on that server. A backup can be restored on another server only when it is kept in a remote backup storage.',
    'other_server_engine_outdated' => 'The server of the chosen service cannot restore a backup taken on another server yet: its Engine needs an update. Choose a service on the backup\'s own server.',
    'other_server_store_unreachable' => 'The server of the chosen service could not reach the backup storage this backup is kept in.',
    'stored_backup_not_found' => 'This backup cannot be restored on another server: it is no longer in the backup storage, or it was taken before backups carried a description of their site. Restore it on the server it was taken on, or take a new backup.',
    'stored_manifest_invalid' => 'This backup cannot be restored on another server: the description of the site kept with it is damaged. Contact your provider.',
    'stored_manifest_schema_unsupported' => 'This backup was written by a newer server version than the chosen server can read. Your provider needs to update that server first.',
    'stored_backup_not_whole' => 'Only a backup of both the files and the databases can be restored on another server.',
    'stored_manifest_incomplete' => 'This backup cannot be restored on another server: it was saved without a part of the site\'s description a restore needs. Take a new backup.',
    'stored_backup_items_missing' => 'This backup cannot be restored: some of its files are missing from the backup storage or were changed.',
    'stored_backup_damaged' => 'The project could not be made from the backup: the backup\'s data is damaged (checksum mismatch or unsafe contents). Take a new backup or contact your provider.',
    'stored_backup_changed' => 'The backup changed while the project was being made. Try again.',
    'stored_backup_key_mismatch' => 'This backup is protected with a key the chosen server does not hold, so it cannot be restored there. Contact your provider.',
    'stored_store_unreachable' => 'The server could not read the backup storage. Try again later or contact your provider.',
    'stored_database_exists' => 'A database or database user the restored site needs already exists on the server. Try again under another project name.',
    'stored_project_not_empty' => 'A backup can be restored only into a project that holds nothing yet.',
    'stored_other_kind' => 'This backup is of another kind of project than the one it would be restored into.',
    'stored_backup_failed' => 'The project could not be made from the backup.',
    'restored_elsewhere_note' => 'The site was restored on another server with its files, its databases and one domain. Not carried over, so set them up again: :items.',
    'restored_elsewhere_note_general' => 'The site was restored on another server with its files, its databases and one domain. Additional domains, SSL certificates, cron jobs, FTP and SFTP accounts, the PHP version and settings, the site password and access rules are not carried over: set up the ones you need again.',
    'restored_elsewhere_note_complete' => 'The site was restored on another server with its files, its databases and one domain.',
    'not_restored' => [
        'extra_domains' => 'additional domains',
        'certificates' => 'SSL certificates',
        'cron_jobs' => 'cron jobs',
        'ftp_logins' => 'FTP and SFTP accounts',
        'php' => 'PHP version and settings',
        'site_password' => 'the site password',
        'access_rules' => 'access rules',
    ],
    'restored_again' => 'Set up again for you: :items.',
    'restored_again_items' => [
        'php_version' => 'PHP :version',
        'cron_jobs' => 'cron jobs (:count)',
        'extra_domains' => 'additional domains (:domains)',
    ],

    // A copy onto another server: the project is backed up into its remote
    // backup storage and an empty project on the other server is filled from
    // that backup.
    'copy_backup_failed' => 'The copy could not be made: the backup of the project failed.',
    'copy_backup_not_started' => 'The copy could not be made: the project could not be backed up.',
    'copy_timed_out' => 'The copy did not finish in time.',
    'copy_failed' => 'The copy did not finish.',
    'copy_backup_note' => 'Temporary backup for a copy onto another server',
    // A copy keeps its project's domain where the server does not have it yet
    // and is named `copied-NNNN-<domain>` otherwise; no such name was free.
    'copy_no_free_domain' => 'A free domain could not be found for the copy. Try again.',

    // An FTP account created without a domain takes the project's main domain;
    // the project has none.
    'ftp_no_main_domain' => 'This project has no main domain. Add one before you create an FTP account.',

    // Why a deleted project's backup the Engine kept cannot be restored, for
    // the administrator who restores it (KeptBackups::status()): the
    // Engine's own refusal (409 before anything is created), or what the
    // panel reads of the backup and its server.
    'kept_backup' => [
        'backup_without_project_record' => 'The server cannot read what this backup recorded of its deleted project (there is no record, or a later Engine version wrote it). It can be tried again once the server runs another Engine version.',
        'backup_project_record_unreadable' => 'What this backup recorded of its deleted project was sealed with an Engine APP_KEY that has changed since, so the server can no longer restore it.',
        'backup_without_account_config' => 'This backup was taken before the server could restore deleted sites of this kind, so it can no longer be restored.',
        'backup_key_mismatch' => 'This backup is sealed with a backup key the server does not hold. Import that key in the backup key settings, then try again.',
        'server_unsupported' => 'The server cannot restore backups of deleted projects: its Engine needs an update.',
        'server_unreachable' => 'The server did not answer, so this backup cannot be restored now.',
        'server_removed' => 'The server this backup was kept on was removed from the panel, so it can no longer be restored. Delete it to remove it from this list.',
        'deleting' => 'This backup is being deleted.',
        'incomplete' => 'Only a completed backup of both the files and the databases can be used to create a project.',
        'unrestorable' => 'This backup can no longer be restored on this server.',
    ],
    'control_panel_sso_disabled' => 'Single sign-on to the control panel is turned off for your account. Please contact your provider.',
    'control_panel_sso_failed' => 'Cannot sign in to the control panel. Please try again later.',
    'ssh_access_not_in_plan' => 'Your plan does not include changing SSH access. Please contact your provider.',
    // /projects/{id}/wordpress/edge-cache*: only a WP Cloud server has an edge cache.
    'edge_cache_wp_cloud_only' => 'Edge Cache is available only for projects on a WP Cloud server.',
    'api_key_name_taken' => 'You already have a key named ":name". Choose another name.',
];
