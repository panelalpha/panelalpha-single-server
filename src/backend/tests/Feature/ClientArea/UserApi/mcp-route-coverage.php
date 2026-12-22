<?php

/*
| Every signed-in Client Area route `<panel>/mcp` does not run as a tool yet,
| for McpRouteCoverage. `excluded`: a route of the host app that is never a
| tool, with the reason (a package names its own through
| McpToolCatalogue::exclude()). `pending`: a route still to become a tool,
| with its area; this list only shrinks. Routes of every edition.
*/

$signIn = 'Signing in, the session and the account\'s own security are the user\'s, in the browser.';
$preference = 'A browser preference of the Client Area itself.';
$signInLink = 'It mints a sign-in link for a browser, which a key never hands out.';
$file = 'A file or an image the browser downloads, not a tool\'s answer.';
$password = 'It needs the user\'s password confirmed in the browser.';

return [
    'excluded' => [
        'uri:api/broadcasting/auth' => "The Client Area's live-update channel, not a feature.",
        'uri:api/logout' => $signIn,
        'password.confirm' => $signIn,
        'password.confirmed-status' => $signIn,
        'two-factor.confirm' => $signIn,
        'two-factor.enable' => $signIn,
        'two-factor.disable' => $signIn,
        'two-factor.qr-code' => $signIn,
        'two-factor.recovery-codes' => $signIn,
        'two-factor.recovery-codes.store' => $signIn,
        'two-factor.recovery-codes.pending' => $signIn,
        'two-factor.recovery-codes.pending.store' => $signIn,
        'two-factor.secret-key' => $signIn,
        'user-password.update' => $signIn,
        'account.email_update' => $signIn,
        'account.device.forget' => $signIn,
        'account.device.logout' => $signIn,
        'account.device.list' => $signIn,
        'account.set_dark_mode' => $preference,
        'account.set_language' => $preference,
        'client-area.hosting.mysql.phpmyadmin_preview_sso' => $signInLink,
        'client-area.hosting.control_panel_sso' => $signInLink,
        'client-area.projects.sso_preview_url' => $signInLink,
        'client-area.projects.users.sso_preview_url' => $signInLink,
        'client-area.file_manager.download' => $file,
        'client-area.instances.php_logs.download' => $file,
        'client-area.instances.screenshot.jpg' => $file,
        'client-area.instances.webserver_logs.download' => $file,
        'client-area.instances.wordpress.backups.download' => $file,
        'client-area.instances.wordpress.themes.screenshot' => $file,
        'client-area.instances.wordpress_logs.download' => $file,
        'client-area.projects.screenshot' => $file,
        'client-area.projects.deploy_logs.download' => $file,
        'client-area.projects.php_logs.download' => $file,
        'client-area.projects.screenshot.jpg' => $file,
        'client-area.projects.webserver_logs.download' => $file,
        'client-area.projects.wordpress.backups.download' => $file,
        'client-area.projects.wordpress.themes.screenshot' => $file,
        'client-area.projects.wordpress_logs.download' => $file,
        'client-area.projects.wordpress.secrets_reveal' => $password,
        'client-area.hosting.env_file.confirm' => 'The browser\'s password or 2FA confirmation before it shows an env value; env_file_get reads the values masked and MCP changes none.',
        'client-area.hosting.env_file.reveal' => 'One masked env value for the browser; env_file_get reads the whole file masked.',
        'client-area.file_manager.stream_file' => $file,
        'client-area.file_manager.thumbnails' => 'Pictures of image files for the browser\'s file list; file_contents reads a file.',
        'client-area.instances.deploy' => 'The old /instances path of the route project_deploy runs.',
        'client-area.instances.deploy_key' => 'The old /instances path of the route project_deploy_key_create runs.',
        'client-area.instances.upload_files' => 'The old /instances path of the route project_files_upload runs.',
        'client-area.instances.wordpress_versions' => 'The old /instances path of the route wp_version_list runs.',
        'client-area.instances.refresh_thumbnail' => 'The old /instances path of the route project_screenshot_refresh runs.',
        'client-area.instances.refresh_thumbnail.status' => 'The old /instances path of the route project_screenshot_refresh_status runs.',
        'client-area.instances.onboarding.ssl_certificate' => 'The old /instances path of the route domain_certificate_check runs.',
        'client-area.instances.onboarding.themes' => 'The old /instances path of the route onboarding_theme_list runs.',
        'client-area.instances.ssl.detected_by_url' => 'The old /instances path of the route ssl_cert_detect_by_url runs.',
        'client-area.hosting.ssl.retry' => 'The same order as `client-area.hosting.ssl.order` (ssl_cert_request), which orders again after a failure.',
        'client-area.hosting.sftp.set_access_type' => 'No Engine can change the access type: only a WP Cloud site has one, so the route refuses everywhere else; it becomes a tool once the Engine can do it.',
        'client-area.hosting.ssl.eligibility' => 'The SSL dialog\'s check before Generate; ssl_cert_request itself answers the refusal, with its reason, to an agent.',
    ],
    'pending' => [
    ],
];
