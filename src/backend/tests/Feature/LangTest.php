<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Validator;
use PanelAlpha\ClientArea\Access\Privileges;
use PanelAlpha\ClientArea\Http\Requests\Hosting\FtpAccountStoreRequest;
use PanelAlpha\ClientArea\Http\Requests\Hosting\SftpAccountStoreRequest;
use PanelAlpha\Community\Http\Requests\SettingsUrlRequest;
use Tests\TestCase;

/**
 * @see packages/api/routes/api.php (old /{lang}/translation.json, user.app.lang)
 * @see packages/client-area/src/router/fetchData.js (translation load)
 */
class LangTest extends TestCase
{
    public function test_english_translation_json_is_served_with_single_server_overlay(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59 (`axios.get(`${apiUrl}/${lang}/translation.json`)`)
        $response = $this->getJson('/api/en/translation.json');

        // CA reads: src/frontend/client-area/src/app/i18n.ts:59 (the CA loads the translation bundle into i18next)
        $response
            ->assertOk()
            ->assertJsonPath('heading.onboarding.zipDeploy.title', 'Upload your project')
            ->assertJsonStructure([
                'heading',
                'notification',
                'form',
            ]);
    }

    /**
     * Keys of the old panel's bundle: the Hub login button and its invalid-link
     * page, the paid edition's Admin Area dropdown and the activity entry of a
     * Hub sign-in. Texts from packages/api/resources/lang/en/clientarea/translation.json.
     *
     * Each key is its nesting in the bundle (a segment may itself contain a
     * dot, as i18next resolves `heading.hubLoginPage.invalid`).
     *
     * @return array<string, array{list<string>, string}>
     */
    public static function hubAndPaidKeys(): array
    {
        return [
            // CA reads: src/frontend/client-area/src/views/auth/LoginView.vue:300
            'Hub login button' => [['button', 'signInWithPanelAlpha'], 'Sign In with PanelAlpha'],
            // CA reads: src/frontend/client-area/src/views/auth/HubLoginView.vue:13
            'Hub invalid link' => [['heading', 'hubLoginPage.invalid'], 'This login link is not valid any more. Log in again from PanelAlpha.'],
            'Login banner sign-up closed' => [['heading', 'loginPage.message.registrationClosed'], 'Sign-up is closed. Ask the administrator for an account.'],
            'Login banner no e-mail' => [['heading', 'loginPage.message.noEmail'], 'Your account with this provider gives no confirmed email address. Sign up with your email instead.'],
            'Login banner 2FA on' => [['heading', 'loginPage.message.twoFactorEnabled'], 'Two-factor authentication is on for this account. Sign in with your email and password.'],
            // /sso-login opened without its token: the client area sends the visitor to the login page with this banner.
            'Login banner SSO link without token' => [['heading', 'loginPage.message.ssoLinkInvalid'], 'This sign-in link is incomplete. Open it again from the Admin Area, or sign in with your email and password.'],
            'Full server management' => [['button', 'fullServerManagement'], 'Full Server Management'],
            'Admin Area dropdown' => [['appSingleServer', 'adminAreaDropdown', 'goTo'], 'Go to Admin Area'],
            'Admin Area dropdown tasks' => [['appSingleServer', 'adminAreaDropdown', 'tasks'], 'Tasks'],
            'Hub sign-in activity' => [['activityLog', 'action', 'user.login_from_hub'], 'Logged In from PanelAlpha'],
            // client-area-next (native file manager, first-run wizard, chunk error alert): keys the new client area reads.
            'File manager button' => [['button', 'fileManager.upload'], 'Upload'],
            'File manager message' => [['message', 'fileManager.uploaded'], 'All files uploaded.'],
            'Wizard step label' => [['setup', 'wizard.steps.signIn'], 'Sign in'],
            // CA reads: src/frontend/client-area/src/entities/hub/hub-benefits.ts:27
            'Hub GO! benefit text' => [['setup', 'wizard.connect.card.points.go.text'], 'Quick install apps from PanelAlpha GO!'],
            'Page load failed alert' => [['message', 'alertManager', 'pageLoadFailed'], 'We could not load this page. Check your internet connection and refresh the page. If the problem stays, the application may have been updated. Refresh again to load the new version.'],
            // Log tables (Logs page): column headers.
            'Log table time header' => [['table', 'header', 'time'], 'Time'],
            'Log table level header' => [['table', 'header', 'level'], 'Level'],
            'Log table message header' => [['table', 'header', 'message'], 'Message'],
            'Log table stage header' => [['table', 'header', 'stage'], 'Stage'],
            'Log table request header' => [['table', 'header', 'request'], 'Request'],
            // Containers page: the confirmation of an action that stops or recreates containers.
            'Containers restart confirmation' => [['heading', 'hosting', 'containers.confirm.restart.title'], 'Restart All Containers?'],
            'Containers stop confirmation' => [['heading', 'hosting', 'containers.confirm.stop.title'], 'Stop All Containers?'],
            'Containers pull confirmation' => [['heading', 'hosting', 'containers.confirm.pull.title'], 'Pull Images and Redeploy?'],
            'Container stop confirmation' => [['heading', 'hosting', 'containers.confirm.serviceStop.title'], 'Stop {{service}}?'],
            'Container restart confirmation' => [['heading', 'hosting', 'containers.confirm.serviceRestart.title'], 'Restart {{service}}?'],
            'Public URL remove confirmation' => [['heading', 'hosting', 'containers.confirm.removeUrl.title'], 'Remove the Public URL?'],
            // Cron jobs of a container project: the service a job runs in.
            'Cron service label' => [['form', 'label', 'service'], 'Service'],
            'Cron service column' => [['table', 'header', 'service'], 'Service'],
            'Cron service tooltip' => [['tooltip', 'add_cron_job.service'], 'Select the container service the command runs in. A run is skipped while that service is not running.'],
            // Cron jobs of a container project without containers: Add is disabled with the reason.
            'Cron no services message' => [['message', 'hosting', 'cron', 'noServices'], 'This project has no container services yet. Deploy or start the project, then add a cron job.'],
            // Two-Factor Authentication: the backup codes could not be loaded after the code was confirmed (My Account modal).
            'Two-Factor recovery codes message' => [['message', 'account', '2fa', 'recoveryCodesFailed'], 'Two-Factor Authentication is on, but your backup codes could not be loaded. Please try again. If it keeps failing, turn Two-Factor Authentication off and on again to get new backup codes.'],
            // The password prompt before the 2FA routes answer 423 (`password.confirm`): My Account -> Security -> the 2FA switch.
            // CA reads: src/frontend/client-area/src/views/account/profile/MyAccountView.vue (the password-confirm dialog)
            'Two-Factor password prompt title' => [['heading', 'accountPage', 'modal.confirmPassword.title'], 'Confirm Your Password'],
            'Two-Factor password prompt info' => [['heading', 'accountPage', 'modal.confirmPassword.info'], 'Enter your password to continue with Two-Factor Authentication.'],
            // The delete dialog keeps the staging refusal and names what to do about it (the delete dialog's inline error).
            'Staging delete hint' => [['message', 'instance.delete.stagingFirst'], 'This project still has a staging copy, so it cannot be deleted. Delete the staging copy first, then delete the project.'],
            'SSL certificate card subtitle' => [['heading', 'instance', 'advanced.security.certificate.subtitle'], 'The SSL certificate this domain uses.'],
            'Max length validation' => [['form', 'validation', 'maxLength'], '{{field}} must be at most {{length}} characters long'],
            'FTP add modal title' => [['heading', 'hosting', 'ftp.modal.add.title'], 'Add FTP Account'],
            'SFTP add modal title' => [['heading', 'hosting', 'sftp.modal.add.title'], 'Add SFTP Account'],
            'SSH add modal title' => [['heading', 'hosting', 'ssh.modal.add.title'], 'Add SSH Account'],
            'Database add modal title' => [['heading', 'hosting', 'databases.modal.database.add.title'], 'Add Database'],
            'Env file page title' => [['title', 'env-file'], '{{- app_name}}: {{instance_name}} - Environment Variables'],
            'Connect AI token step' => [['heading', 'connectAi', 'instructions.replaceToken'], 'Replace YOUR_TOKEN with your token. If you do not have one, use Create Token above.'],
            'Git deploy subtitle' => [['heading', 'onboarding', 'gitDeploy', 'subtitle'], 'Connect a repository to create a project.'],
            'No installation type info' => [['heading', 'onboarding', 'noInstallationType.info'], 'You cannot install a project at this time. Please contact support for more details.'],
            'Empty project list subtitle' => [['message', 'emptyTable', 'instances.subtitle'], 'No projects available. Please create a project to start building your website.'],
            'Git connect subtitle' => [['heading', 'instance', 'advanced.git.connect.subtitle'], 'Link this project to a Git repository (GitHub, GitLab, or Bitbucket).'],
            // The last deployed commit card: the commit row carries the commit's own date, the deploy row the deploy time.
            'Git commit date label' => [['heading', 'instance', 'advanced.git.lastCommit.committedAt'], 'Committed'],
            'Details card name label' => [['heading', 'instance', 'advanced.siteDetails.card.site.siteName'], 'Project Name'],
            'Onboarding site name label stays' => [['form', 'label', 'siteName'], 'Site Name'],
            'Files deploy subtitle' => [['heading', 'onboarding', 'zipDeploy', 'subtitle'], 'Upload your project folder, its files, or one .zip or .tar.gz archive.'],
            'Files deploy drop zone title' => [['heading', 'onboarding', 'zipDeploy', 'dropZone', 'title'], 'Drop your project folder, files or archive here'],
            'Files deploy drop zone hint' => [['heading', 'onboarding', 'zipDeploy', 'dropZone', 'hint'], 'or click to browse, up to {{size}} in total'],
            'Files deploy invalid type' => [['heading', 'onboarding', 'zipDeploy', 'file', 'invalidType'], 'Allowed file types: .zip, .tar.gz'],
            'Files deploy up to five picks' => [['heading', 'onboarding', 'zipDeploy', 'file', 'maxSelections'], 'Up to {{count}} files or folders in total.'],
            'Files deploy empty' => [['heading', 'onboarding', 'zipDeploy', 'file', 'empty'], 'Add at least one file or folder.'],
            'Files deploy read failed' => [['heading', 'onboarding', 'zipDeploy', 'file', 'readFailed'], 'Could not read the dropped file.'],
            'Files deploy upload hint' => [['heading', 'onboarding', 'zipDeploy', 'whatCanIUpload', 'backup', 'title'], 'An archive of your project'],
            // The deploy steps of a files project: the `cloning` stage unpacks the archive, there is no repository to clone.
            'Files deploy step label' => [['deployLogs', 'step', 'files'], 'Unpacking Your Files'],
            // The project list also takes a dropped folder (packed into one zip in the browser).
            'Project list drop overlay' => [['heading', 'instance', 'dropOverlay', 'title'], 'Drop a folder or an archive with your project to deploy it'],
            'Create project button' => [['button', 'website.create'], 'Create Project'],
            // The navigation tabs, beside the API tab's label.
            'My Projects tab' => [['heading', 'navbar', 'tab.myProjects'], 'My Projects'],
            'Connect AI tab' => [['heading', 'navbar', 'tab.connectAi'], 'Connect AI'],
            // Connect AI tool picker (tiles, variant choice, token fallback): the Connect AI page and wizard step 3.
            // CA reads: src/frontend/client-area/src/views/connect-ai/ConnectAiView.vue:38 and src/frontend/client-area/src/views/wizard/steps/ConnectAiStep.vue:36
            'Connect AI pick title' => [['heading', 'connectAi', 'pick.title'], 'Choose Your AI Tool'],
            // CA reads: src/frontend/client-area/src/views/connect-ai/McpToolPanel.vue:22 and src/frontend/client-area/src/views/wizard/steps/ConnectAiStep.vue:74
            'Connect AI pick variant' => [['heading', 'connectAi', 'pick.variant'], 'Select the one you use.'],
            // CA reads: src/frontend/client-area/src/entities/mcp/ui/AiToolTiles.vue:32
            'Connect AI one click badge' => [['heading', 'connectAi', 'pick.oneClick'], 'One Click'],
            // CA reads: src/frontend/client-area/src/views/connect-ai/McpToolSidebar.vue:32
            'Connect AI sidebar entry' => [['heading', 'connectAi', 'tiles.entry'], 'Connect Your AI Tool'],
            // CA reads: src/frontend/client-area/src/entities/mcp/connect-ai-tools.ts:100-111 (`tiles.<group>`)
            'Connect AI tile Claude' => [['heading', 'connectAi', 'tiles.claude'], 'Claude App or Claude Code'],
            'Connect AI tile other' => [['heading', 'connectAi', 'tiles.other'], 'Any Tool That Supports MCP'],
            // CA reads: src/frontend/client-area/src/entities/mcp/connect-ai-tools.ts:91-94
            'Connect AI variant Claude app' => [['heading', 'connectAi', 'variant.claudeApp'], 'Claude App'],
            'Connect AI variant ChatGPT app' => [['heading', 'connectAi', 'variant.chatgptApp'], 'ChatGPT App'],
            // CA reads: src/frontend/client-area/src/views/connect-ai/McpToolPanel.vue:129 (tokenTitle), :147-156 (the rest) and src/frontend/client-area/src/views/wizard/steps/ConnectAiStep.vue:135 (tokenTitle), :147-157 (the rest) (`oauth` is an object: these keys sit inside it)
            'Connect AI token prompt' => [['heading', 'connectAi', 'oauth', 'tokenPrompt'], 'Your tool cannot sign in to PanelAlpha?'],
            'Connect AI token link' => [['heading', 'connectAi', 'oauth', 'tokenLink'], 'Create a token'],
            'Connect AI token title' => [['heading', 'connectAi', 'oauth', 'tokenTitle'], 'Set It Up with a Token'],
            'Connect AI hide token' => [['heading', 'connectAi', 'oauth', 'hideToken'], 'Hide the Token Setup'],
            'API tab' => [['heading', 'navbar', 'tab.api'], 'API'],
            // CA reads: src/frontend/client-area/src/entities/project/instance-row-actions.ts (runPushToLive / runPushToStaging, both push boxes clear)
            'Push to live nothing selected' => [['notification', 'instance', 'modal.pushToLive.nothingSelected'], 'Nothing is selected. Select at least one option to push.'],
            'Push to staging nothing selected' => [['notification', 'instance', 'modal.pushToStaging.nothingSelected'], 'Nothing is selected. Select at least one option to push.'],
            // CA reads: src/frontend/client-area/src/views/hosting/domains/row-actions.ts (deleteDomainFields)
            'Delete domain keeps files' => [['heading', 'hosting', 'domains.modal.delete.filesKept'], 'The domain is removed from the project, but its folder stays in the project\'s files. It may hold older files or be used by another domain. Delete it in the File Manager if you no longer need it.'],
            // CA reads: src/frontend/client-area/src/views/hosting/domains/PublicAddressModal.vue:69 (copy aria-label), :158 (token hint), :283-284 (meta text), :289-290 (provider hint)
            'Public address token missing' => [['heading', 'hosting', 'domains.publicAddress.tokenMissing'], 'Cloudflare needs an API token for this project. Set it first on the {link} page.'],
            'Public address meta expires' => [['heading', 'hosting', 'domains.publicAddress.meta.expires'], '{{provider}} · Expires {{time}}'],
            'Public address meta never' => [['heading', 'hosting', 'domains.publicAddress.meta.never'], '{{provider}} · Never expires'],
            'Public address hint panelalpha' => [['heading', 'hosting', 'domains.publicAddress.providerHint.panelalpha'], 'A free name on panelalpha.online'],
            'Public address hint cloudflare' => [['heading', 'hosting', 'domains.publicAddress.providerHint.cloudflare'], 'Your own hostname, through your Cloudflare account'],
            'Public address copy button' => [['button', 'publicAddress.copy'], 'Copy Address'],
            // CA reads: src/frontend/client-area/src/views/projects/InstanceItem.vue:79 (the card notice of a project of a cancelled service)
            'Cancelled service notice' => [['message', 'serviceCancelled'], 'This service is cancelled.'],
            // The SQL import writes to the WordPress database only (wp-config DB_NAME), so the dialog names it.
            // CA reads: src/frontend/client-area/src/views/hosting/databases/ImportSqlModal.vue:19
            'Import SQL info' => [['heading', 'hosting', 'databases.import.info'], 'The import overwrites the database of this WordPress site, named below. Tables in the file replace the tables with the same name, and this cannot be undone. Make a backup first.'],
            // CA reads: src/frontend/client-area/src/views/hosting/databases/ImportSqlModal.vue:37
            'Import SQL target' => [['heading', 'hosting', 'databases.import.target'], 'Database to overwrite:'],
            // CA reads: src/frontend/client-area/src/views/hosting/databases/ImportSqlModal.vue:45
            'Import SQL target unknown' => [['heading', 'hosting', 'databases.import.targetUnknown'], 'Database to overwrite: the database of this WordPress site'],
            // CA reads: src/frontend/client-area/src/views/hosting/databases/ImportSqlModal.vue:152
            'Import SQL confirm' => [['form', 'confirmDatabaseImport'], 'Yes, I understand that this overwrites the database of this WordPress site.'],
            // The Bandwidth total beside the card name: "0 B", "512 B" like the chart axis, not "0 Bytes".
            // CA reads: src/frontend/client-area/src/views/projects/project/general/GeneralView.vue:234
            'Bandwidth total byte unit' => [['general', 'size', 'b'], 'B'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('hubAndPaidKeys')]
    /**
     * @param  list<string>  $segments
     */
    public function test_the_hub_login_and_paid_navigation_labels_are_served(array $segments, string $text): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59
        $bundle = $this->getJson('/api/en/translation.json')
            ->assertOk()
            ->json();

        // CA reads: src/frontend/client-area/src/app/i18n.ts:59 (the CA loads the translation bundle into i18next)
        $value = $bundle;
        foreach ($segments as $segment) {
            $value = is_array($value) ? ($value[$segment] ?? null) : null;
        }
        $this->assertSame($text, $value);
    }

    /**
     * The confirmation dialogs that read as a sentence ("are you sure that you want to ...") and the note under a
     * webserver log file the panel cannot preview.
     *
     * @return array<string, array{list<string>, string}>
     */
    public static function confirmationTexts(): array
    {
        return [
            // CA reads: src/views/account/profile/TwoFactorAuthDisableConfirmation.vue:8-15
            'Two-factor disable' => [['heading', 'accountPage', 'modal.disable2fa.info'], 'Are you sure that you want to disable Two-Factor Authentication?'],
            'Defensive mode' => [['heading', 'instance', 'advanced.edge-cache.modal.defensive-mode.info'], 'Are you sure that you want to enable Defensive Mode for {{value}}?'],
            'SFTP disconnect all' => [['heading', 'hosting', 'sftp.modal.disconnect.message'], 'Are you sure that you want to disconnect all SFTP users?'],
            'SSH disconnect all' => [['heading', 'hosting', 'ssh.modal.disconnect.message'], 'Are you sure that you want to disconnect all SSH users?'],
            // CA reads: src/views/projects/project/advanced/logs/LogsView.vue:409-410
            'Webserver log file download' => [['message', 'emptyTable', 'webserverLogs.downloadDescription'], 'Please download the log file to view its contents.'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('confirmationTexts')]
    /**
     * @param  list<string>  $segments
     */
    public function test_the_confirmation_dialogs_read_as_sentences(array $segments, string $text): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59 (the CA loads the translation bundle into i18next)
        $bundle = $this->getJson('/api/en/translation.json')
            ->assertOk()
            ->json();

        $value = $bundle;
        foreach ($segments as $segment) {
            $value = is_array($value) ? ($value[$segment] ?? null) : null;
        }
        $this->assertSame($text, $value);
    }

    /**
     * Renaming a project (top bar, Project Details) names the field "Project Name" in its required and max-length
     * messages, not "Site Name"; "Site Name" stays for the WordPress onboarding.
     */
    public function test_the_project_rename_field_is_named_as_the_project(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59 (the CA loads the translation bundle into i18next)
        $bundle = $this->getJson('/api/en/translation.json')
            ->assertOk()
            ->json();

        // CA reads: src/frontend/client-area/src/shared/ui/form/use-form-rules.ts:122 (projectNameRules)
        $this->assertSame('Project Name', $bundle['form']['label']['projectName'] ?? null);
        $this->assertSame('Site Name', $bundle['form']['label']['siteName'] ?? null);
    }

    /**
     * The files deploy takes one archive, or folders and files the Client Area packs into one archive, and refuses a
     * database dump: a deploy imports no database. The copy says so, in the single-server overlay too.
     *
     * @see src/frontend/client-area/src/shared/files/drop-files.ts (DROP_ERROR_KEYS)
     */
    public function test_the_files_deploy_copy_names_folders_and_refuses_database_dumps(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59
        $deploy = $this->getJson('/api/en/translation.json')
            ->assertOk()
            ->json('heading.onboarding.zipDeploy');

        // CA reads: src/frontend/client-area/src/app/i18n.ts:59
        $this->assertSame('Up to {{count}} files or folders in total.', $deploy['file']['maxSelections']);
        $this->assertSame('Add at least one file or folder.', $deploy['file']['empty']);
        $this->assertStringContainsString('is not imported with a deploy', $deploy['file']['databaseDump']);
        $this->assertStringContainsString('on its own', $deploy['file']['archiveAlone']);
        $this->assertStringContainsString('{{name}}', $deploy['file']['duplicateName']);
        $this->assertStringContainsString('{{size}}', $deploy['file']['tooLarge']);
        $this->assertSame('{{name}} ({{count}} files)', $deploy['selection']['folderSummary']);
        // A WordPress site from another host deployed as files has no database (its wp-config.php points at the old one):
        // the archive hint sends WordPress moves to Import instead of promising that a hosting backup just works.
        // CA reads: src/frontend/client-area/src/views/onboarding/modals/OnboardingDeployFromZipModal.vue:74
        $backup = $deploy['whatCanIUpload']['backup']['description'];
        $this->assertStringNotContainsString('old hosting', $backup);
        $this->assertStringContainsString('WordPress', $backup);
        $this->assertStringContainsString('Import', $backup);
        $this->assertStringContainsString('{{size}}', $backup);
        // The single-server overlay replaces the subtitle and the zone's copy: both name the folder.
        $this->assertStringContainsString('folder', $deploy['subtitle']);
        $this->assertStringContainsString('folder', $deploy['dropZone']['title']);
        $this->assertStringContainsString('{{size}}', $deploy['dropZone']['hint']);
    }

    /**
     * The env file editor's path field, key/value and raw modes, missing-file notice and confirm dialog: the old editor's copy
     * (packages/api/resources/lang/en/clientarea/translation.json), back with the raw editor, and the new raw-editor notes.
     *
     * @see src/frontend/client-area/src/views/projects/project/advanced/env-file/EnvFileView.vue
     */
    public function test_the_env_file_editor_copy_is_served(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59
        $instance = $this->getJson('/api/en/translation.json')
            ->assertOk()
            ->json('heading.instance');

        // CA reads: src/frontend/client-area/src/app/i18n.ts:59
        $this->assertSame('File Path', $instance['advanced.envFile.pathLabel']);
        $this->assertSame('Key / Value', $instance['advanced.envFile.mode.kv']);
        $this->assertSame('Raw', $instance['advanced.envFile.mode.raw']);
        $this->assertSame('This file does not exist yet. Add variables and save to create it.', $instance['advanced.envFile.missing']);
        // CA reads: src/frontend/client-area/src/app/i18n.ts:59
        $this->assertSame('Save Environment Variables', $instance['advanced.envFile.confirm.title']);
        foreach (['added', 'removed', 'changed'] as $kind) {
            $this->assertSame($kind, $instance["advanced.envFile.confirm.diff.{$kind}"]);
        }
        $this->assertSame('Save', $instance['advanced.envFile.confirm.save']);
        $this->assertSame('Cancel', $instance['advanced.envFile.confirm.cancel']);
        $this->assertSame('No changes detected.', $instance['advanced.envFile.confirm.noChanges']);
        $this->assertNotEmpty($instance['advanced.envFile.pathFixed']);
        $this->assertNotEmpty($instance['advanced.envFile.rawContainerNotice']);
        // CA reads: src/frontend/client-area/src/app/i18n.ts:59 (the hidden values are new: the legacy editor showed them)
        foreach (['show', 'reveal.title', 'reveal.notice', 'confirmIdentity.title', 'confirmIdentity.password', 'confirmIdentity.code', 'confirmIdentity.codeLabel', 'confirmIdentity.tooManyAttempts', 'rawMaskedNotice'] as $key) {
            $this->assertNotEmpty($instance["advanced.envFile.{$key}"] ?? null, $key);
        }
    }

    /**
     * The app Users page of an app whose user script cannot manage its users says so instead of listing them.
     *
     * @see src/frontend/client-area/src/views/projects/project/advanced/users/UsersView.vue
     */
    public function test_the_app_users_page_says_when_the_app_cannot_manage_its_users(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59
        $instance = $this->getJson('/api/en/translation.json')
            ->assertOk()
            ->json('heading.instance');

        // CA reads: src/frontend/client-area/src/app/i18n.ts:59 (the page's title; the notice under it is new)
        $this->assertSame('Users', $instance['advanced.users.title']);
        $this->assertSame(
            'This application does not support managing its users from the panel.',
            $instance['advanced.users.unsupported'],
        );
    }

    /**
     * The Remove dialog of the Plugins screen is titled Delete, not like the Deactivate one.
     *
     * @see src/frontend/client-area/src/views/projects/project/plugins/plugin-actions.ts (buildDeleteModal, buildMassDeleteModal)
     */
    public function test_the_plugin_delete_dialogs_are_titled_delete(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59
        $instance = $this->getJson('/api/en/translation.json')
            ->assertOk()
            ->json('heading.instance');

        $this->assertSame('Delete Plugin', $instance['plugin.delete.title_one']);
        $this->assertSame('Delete Plugins', $instance['plugin.delete.title_other']);
        $this->assertNotSame($instance['plugin.deactivate.title_one'], $instance['plugin.delete.title_one']);
    }

    /**
     * The Engine's copy task carries `details.action: "copy"` and `job_type: App\\Jobs\\CopyProject`; the Tasks view names it after the
     * action, so the bundle needs a name for it like for the other actions.
     *
     * @see src/frontend/client-area/src/views/account/tasks/tasks-table.ts (TASK_ACTIONS)
     */
    public function test_the_copy_task_action_has_a_name(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59
        $actions = $this->getJson('/api/en/translation.json')
            ->assertOk()
            ->json('tasks.actions');

        $this->assertSame('Copy Project', $actions['copy']);
    }

    public function test_the_engine_housekeeping_task_actions_have_names(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59
        $actions = $this->getJson('/api/en/translation.json')
            ->assertOk()
            ->json('tasks.actions');

        $this->assertSame('Publish Base Image', $actions['operator_image_publish']);
        $this->assertSame('Refresh Base Image', $actions['operator_image_refresh']);
        $this->assertSame('Remove Base Image', $actions['operator_image_remove']);
        $this->assertSame('Build Repository Cache', $actions['build_cache_build']);
    }

    /**
     * Every action and job the Engine records a task for has a name, or the
     * Tasks view shows the raw class; the CA's `tasks-table.ts` keeps the same
     * list (ENGINE_TASK_ACTIONS / ENGINE_TASK_JOB_TYPES).
     */
    public function test_every_engine_task_action_and_job_has_a_name(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59
        $tasks = $this->getJson('/api/en/translation.json')
            ->assertOk()
            ->json('tasks');

        // Engine (develop-2-5-0): the `action` of every Task::start — Lib/Project/ProjectRebuild.php:51-61,
        // ProjectCreator.php:53, ProjectRestore.php:35, ProjectFiller.php:24, ProjectCopier.php:58,
        // Backup/Template/TemplateCreation.php:23, TemplateRemoval.php:19, TemplateRestore.php:227 ({create,fill}_from_{template,backup}),
        // Http/Controllers/User/BackupController.php:113/216/345, BackupContainerController.php:260, StagingController.php:139/244,
        // EnvVarsController.php:195, Lib/Project/ApiAccess.php:54, Mysql/DatabaseController.php:289,
        // System/Services/Pgsql/ProjectDatabases.php:81, Deploy/CacheManager/OperatorImages.php:274, BuildCaches.php:70.
        $actions = [
            'deploy', 'rebuild', 'deploy_archive', 'attach_source', 'git_pull', 'change_branch', 'revert',
            'backup', 'restore', 'delete', 'delete_container', 'staging', 'push', 'env_apply', 'api_access_apply',
            'mysql_database_rename', 'pgsql_database_rename', 'copy', 'attach_copy', 'restore_into',
            'template_create', 'template_delete', 'create_from_template', 'create_from_backup',
            'fill_from_template', 'fill_from_backup',
            'operator_image_publish', 'operator_image_refresh', 'operator_image_remove', 'build_cache_build',
            // The panel's names for the two directions of `push` (TaskRow::pushDirection()).
            'push_to_staging', 'push_to_live',
        ];
        // Engine: the `jobType` of every Task::start (core/app/Jobs/*), and the panel's own RunHookDelivery.
        $jobs = [
            'ApplyEnvVars', 'ApplyOperatorImage', 'BuildRepositoryCache', 'CopyProject', 'CreateBackup', 'CreateStaging',
            'CreateTemplate', 'DeleteBackup', 'DeleteBackupContainer', 'DeleteTemplate', 'DeployProject', 'FillFromStored',
            'FillProject', 'PushState', 'RebuildProject', 'RenameMysqlDatabase', 'RenamePgsqlDatabase', 'RestoreBackup',
            'RestoreBackupInto', 'RestoreStoredInto', 'RunHookDelivery',
        ];

        $this->assertSame([], array_values(array_filter($actions, static fn (string $action): bool => ! is_string($tasks['actions'][$action] ?? null) || $tasks['actions'][$action] === '')));
        $this->assertSame([], array_values(array_filter($jobs, static fn (string $job): bool => ! is_string($tasks['jobTypes'][$job] ?? null) || $tasks['jobTypes'][$job] === '')));
        $this->assertSame('Restore Backup Into a New Project', $tasks['actions']['restore_into']);
        $this->assertSame('Push Live to Staging', $tasks['actions']['push_to_staging']);
        $this->assertSame('Push Staging to Live', $tasks['actions']['push_to_live']);
    }

    public function test_the_cancel_installation_dialog_talks_about_the_installation(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59
        $instance = $this->getJson('/api/en/translation.json')
            ->assertOk()
            ->json('heading.instance');

        // CA reads: src/frontend/client-area/src/entities/project/ui/CancelInstallationDialog.vue (a dialog that is not an import)
        $this->assertSame('Cancel Installation', $instance['modal.cancelInstanceInstallation.title']);
        $this->assertStringNotContainsStringIgnoringCase('import', $instance['modal.cancelInstanceInstallation.desc']);
        $this->assertStringNotContainsStringIgnoringCase('import', $instance['modal.cancelInstanceInstallation.checkbox']);
        $this->assertStringContainsString('cancel the installation', $instance['modal.cancelInstanceInstallation.checkbox']);
    }

    /**
     * A project's backups go with it ({@see \PanelAlpha\ClientArea\Projects\KeptBackups::keeperOf()}: always in
     * Community), so the delete dialog names them with the files and databases.
     */
    public function test_the_delete_project_dialog_says_the_backups_are_deleted(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59
        $instance = $this->getJson('/api/en/translation.json')
            ->assertOk()
            ->json('heading.instance');

        // CA reads: src/frontend/client-area/src/entities/project/action-modal.ts:77
        $this->assertSame('Delete this project? Its files, databases and backups are deleted. <b>This cannot be undone.</b>', $instance['delete.message_one']);
        $this->assertSame('Delete {{count}} projects? Their files, databases and backups are deleted. <b>This cannot be undone.</b>', $instance['delete.message_other']);
    }

    /**
     * A key that holds a dot (`tab.myProjects`) is out of i18next's reach once
     * a sibling object takes its first segment (`tab: {api}`): the lookup goes
     * into that object and the CA shows the raw key.
     */
    public function test_no_dotted_key_is_hidden_by_an_object_of_its_first_segment(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59
        $bundle = $this->getJson('/api/en/translation.json')->assertOk()->json();

        // CA reads: src/frontend/client-area/src/app/i18n.ts:59 (the CA loads the translation bundle into i18next)
        $this->assertSame([], self::hiddenKeys((array) $bundle, ''));
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @return list<string>
     */
    private static function hiddenKeys(array $node, string $path): array
    {
        $hidden = [];
        foreach ($node as $key => $value) {
            $head = explode('.', (string) $key)[0];
            if (str_contains((string) $key, '.') && is_array($node[$head] ?? null)) {
                $hidden[] = $path.$key;
            }
            if (is_array($value)) {
                $hidden = [...$hidden, ...self::hiddenKeys($value, $path.$key.'.')];
            }
        }

        return $hidden;
    }

    public function test_unknown_language_returns_validation_error(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59
        $this->getJson('/api/zz/translation.json')->assertStatus(422);
    }

    /**
     * The account dialog of a page titled SSH or SFTP reads its field tooltips as `tooltip.add_<pageType>_account.<field>`
     * and `tooltip.edit_<pageType>_account.<field>`, so the SSH variants are served beside the SFTP and FTP ones.
     */
    public function test_the_account_dialogs_name_their_fields_for_both_ssh_and_sftp(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59 (the CA loads the bundle into i18next)
        $tooltip = $this->getJson('/api/en/translation.json')
            ->assertOk()
            ->json('tooltip');

        // CA reads: src/frontend/client-area/src/views/hosting/sftp/sftp-modals.ts:87-108,130-144
        $keys = [];
        foreach (['ssh', 'sftp'] as $pageType) {
            foreach (['username', 'type', 'password', 'public_key'] as $field) {
                $keys[] = "add_{$pageType}_account.{$field}";
            }
            foreach (['password', 'public_key'] as $field) {
                $keys[] = "edit_{$pageType}_account.{$field}";
            }
        }

        $missing = array_values(array_filter(
            $keys,
            fn (string $key): bool => ! is_string($tooltip[$key] ?? null) || $tooltip[$key] === '',
        ));

        $this->assertSame([], $missing, 'The account dialog shows these keys as raw tooltips.');
    }

    /**
     * The password hints of the account dialogs name the rules the requests apply: an SFTP or SSH password follows
     * `Password::defaults()` (8 characters, mixed case, a number and a symbol), an FTP password needs only 8 characters.
     */
    public function test_the_account_password_hints_name_the_request_rules(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59 (the CA loads the bundle into i18next)
        $hint = $this->getJson('/api/en/translation.json')
            ->assertOk()
            ->json('form.hint');

        $this->assertSame(
            'Use at least {{length}} characters, with an uppercase letter, a lowercase letter, a number and a symbol.',
            $hint['passwordPolicy'] ?? null,
        );
        $this->assertSame('Use at least {{length}} characters.', $hint['passwordMinLength'] ?? null);

        $sftp = fn (string $password): bool => Validator::make(
            ['type' => 'password', 'password' => $password],
            SftpAccountStoreRequest::credentialRules(),
        )->passes();
        $this->assertTrue($sftp('Abcdef1!'));
        foreach (['Abcde1!', 'abcdef1!', 'ABCDEF1!', 'Abcdefg!', 'Abcdefg1'] as $weak) {
            $this->assertFalse($sftp($weak), $weak);
        }

        $ftp = fn (string $password): bool => Validator::make(
            ['password' => $password],
            ['password' => (new FtpAccountStoreRequest)->rules()['password']],
        )->passes();
        $this->assertTrue($ftp('abcdefgh'));
        $this->assertFalse($ftp('abcdefg'));
    }

    /**
     * The custom privileges screen of the share dialog labels every privilege of the list it gets with
     * `privileges.list.<privilege>`; a privilege without a label would show as its raw key.
     */
    public function test_every_privilege_the_panel_names_has_a_label(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59 (the CA loads the bundle into i18next)
        $labels = $this->getJson('/api/en/translation.json')
            ->assertOk()
            ->json('privileges.list');

        // `Privileges::SERVICE` (`service.create_instance`) is a right to create and install, never a label in the list.
        // CA reads: src/frontend/client-area/src/entities/privileges/list-privileges.ts:89 (`privileges.list.<key>`)
        // Everything the paid product grants (its DNS, e-mail and Cloudflare ones, and any it adds) is offered there too.
        $privileges = array_values(array_diff(array_unique([...Privileges::ALL, ...Privileges::PAID]), Privileges::SERVICE));

        $missing = array_values(array_filter(
            $privileges,
            fn (string $name): bool => ! is_string($labels[$name] ?? null) || $labels[$name] === '',
        ));

        $this->assertSame([], $missing, 'The custom privileges screen shows these privileges as raw keys.');
    }

    public function test_the_application_url_sentences_are_the_ones_the_backend_answers(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59
        $validation = $this->getJson('/api/en/translation.json')
            ->assertOk()
            ->json('settings.validation');

        // The SPA's urlRules show these texts, as the legacy modal's rules did (`UrlChangeModal.vue:86-151`).
        $this->assertSame(SettingsUrlRequest::NOT_AN_ORIGIN, $validation['url'] ?? null);
        $this->assertSame(SettingsUrlRequest::BAD_PORT, $validation['port'] ?? null);
        $this->assertSame(SettingsUrlRequest::NOT_HTTPS, $validation['urlHttps'] ?? null);
    }

    /**
     * Keys the Client Area reads with an inline English default (`t(key, { defaultValue })`), and the PTR record
     * tooltip. Each key is in the bundle, where the other languages can translate it.
     *
     * @return list<string>
     */
    private static function keysWithInlineDefaults(): array
    {
        return [
            'button.fileManager.up',
            'button.goToProject',
            'button.manageLimits',
            'emailAddress.addAddress',
            'form.hint.passwordMinLength',
            'form.hint.passwordPolicy',
            'form.label.backupItem.code',
            'form.label.backupItem.database',
            'form.label.backupItem.manifest',
            'form.label.backupItem.volume',
            'form.label.restoreCode',
            'form.label.restoreData',
            'heading.fileManager.folders',
            'heading.hosting.usage.currentLoad',
            'heading.hosting.usage.graphs.nextUpdate',
            'heading.hosting.usage.graphs.period',
            'heading.instance.advanced.projectLimits.summary.core',
            'heading.instance.advanced.projectLimits.summary.cores',
            'heading.instance.advanced.projectLimits.summary.cpu',
            'heading.instance.advanced.projectLimits.summary.disk',
            'heading.instance.advanced.projectLimits.summary.ram',
            'heading.instance.advanced.projectUsage.server',
            'heading.instance.advanced.users.unsupportedTitle',
            'heading.instance.modal.sharedAccess.inviteRefused',
            'heading.instance.modal.sharedAccess.table.empty',
            'heading.instance.siteDetails.installation.updateAvailable',
            'heading.instance.siteDetails.source.deployNew',
            'heading.instance.siteDetails.source.newCommits_one',
            'heading.instance.siteDetails.source.newCommits_other',
            'heading.instance.siteDetails.source.uploaded',
            'heading.instance.tab.statistics',
            'heading.navbar.hub.checking',
            'heading.navbar.hub.connectedText',
            'heading.navbar.hub.errorText',
            'heading.navbar.hub.label',
            'heading.navbar.hub.manage',
            'heading.navbar.hub.offText',
            'heading.navbar.hub.open',
            'heading.navbar.hub.unknown',
            'heading.navbar.license.freeText',
            'heading.navbar.license.points.branding',
            'heading.navbar.license.points.dns',
            'heading.navbar.license.points.sharing',
            'heading.navbar.license.points.stripe',
            'heading.navbar.license.points.users',
            'heading.navbar.license.title',
            'message.backup.custom.createInfo',
            'message.backup.custom.restoreWarning',
            'message.backup.noStore.contactProvider',
            'message.backup.noStore.hint',
            'message.backup.noStore.setUp',
            'message.backup.noStore.setUpShort',
            'message.backup.noStore.status',
            'message.backup.noStore.tabSettings',
            'message.backup.noStore.tabTitle',
            'message.emptyTable.instanceLogs.description',
            'message.emptyTable.instanceLogs.title',
            'message.fileManager.emptyFolder',
            'message.projectNotFound',
            'notification.instance.backup.restore.choice',
            'proFeature.adminArea.highlights.api.name',
            'proFeature.adminArea.highlights.api.text',
            'proFeature.adminArea.highlights.branding.name',
            'proFeature.adminArea.highlights.branding.text',
            'proFeature.adminArea.highlights.integrations.name',
            'proFeature.adminArea.highlights.integrations.text',
            'proFeature.adminArea.highlights.logs.name',
            'proFeature.adminArea.highlights.logs.text',
            'proFeature.adminArea.highlights.plans.name',
            'proFeature.adminArea.highlights.plans.text',
            'proFeature.adminArea.highlights.previewAlt',
            'proFeature.adminArea.highlights.projects.name',
            'proFeature.adminArea.highlights.projects.text',
            'proFeature.adminArea.highlights.stripe.name',
            'proFeature.adminArea.highlights.stripe.text',
            'proFeature.adminArea.highlights.title',
            'proFeature.adminArea.highlights.users.name',
            'proFeature.adminArea.highlights.users.text',
            'proFeature.adminArea.lockedLabel',
            'proFeature.adminArea.points.business',
            'proFeature.adminArea.points.logs',
            'proFeature.adminArea.points.users',
            'proFeature.adminArea.text',
            'proFeature.adminArea.title',
            'proFeature.comparePlans',
            'proFeature.dns.points.emailDns',
            'proFeature.dns.points.integrations',
            'proFeature.dns.text',
            'proFeature.dns.title',
            'proFeature.email.points.emailDns',
            'proFeature.email.points.integrations',
            'proFeature.email.text',
            'proFeature.email.title',
            'proFeature.includedIn.business',
            'proFeature.includedIn.pro',
            'proFeature.keepsWorking',
            'proFeature.lockedPage.title',
            'proFeature.notNow',
            'proFeature.projectSharing.lockedLabel',
            'proFeature.projectSharing.points.privileges',
            'proFeature.projectSharing.points.users',
            'proFeature.projectSharing.text',
            'proFeature.projectSharing.title',
            'proFeature.upgradeTo',
            'settings.panelalphaHub.benefits.account.text',
            'settings.panelalphaHub.connect',
            'settings.panelalphaHub.connectedAccount',
            'settings.panelalphaHub.connectedTitle',
            'settings.panelalphaHub.diagramAlt',
            'settings.panelalphaHub.disconnectSetPassword',
            'settings.panelalphaHub.disconnectTitle',
            'settings.panelalphaHub.disconnectWarning',
            'settings.panelalphaHub.disconnected',
            'settings.panelalphaHub.lead',
            'settings.panelalphaHub.offerFlag',
            'settings.panelalphaHub.pendingNote',
            'settings.panelalphaHub.redirectNote',
            'settings.panelalphaHub.title',
            'settings.panelalphaHub.toast.denied',
            'settings.panelalphaHub.toast.pending',
            'settings.panelalphaHub.unreachable',
            'table.header.code',
            'table.header.data',
            'table.header.limits',
            'tasks.addedAgo',
            'tasks.details.error',
            'tasks.details.finished',
            'tasks.details.queued',
            'tasks.details.started',
            'tasks.details.stillRunning',
            'tasks.details.taskId',
            'tasks.filters.project',
            'tasks.groups.today',
            'tasks.groups.yesterday',
            'title.statistics',
            'tooltip.add_dns_record.pointer',
            'tooltip.backup.databases',
            'tooltip.backup.volumes',
            'tooltip.dnsIndicator.sslPointsElsewhere',
            'upgrade.compare',
            'upgrade.plans.business.for',
            'upgrade.plans.business.points.branding',
            'upgrade.plans.business.points.migrations',
            'upgrade.plans.business.points.plans',
            'upgrade.plans.business.points.stripe',
            'upgrade.plans.business.points.support',
            'upgrade.plans.pro.for',
            'upgrade.plans.pro.points.dns',
            'upgrade.plans.pro.points.logs',
            'upgrade.plans.pro.points.sharing',
            'upgrade.plans.pro.points.support',
            'upgrade.plans.pro.points.users',
        ];
    }

    public function test_the_keys_the_client_area_reads_with_inline_defaults_are_served(): void
    {
        // CA: src/frontend/client-area/src/app/i18n.ts:59 (the CA loads the bundle into i18next)
        $bundle = (array) $this->getJson('/api/en/translation.json')
            ->assertOk()
            ->json();

        $missing = array_values(array_filter(
            self::keysWithInlineDefaults(),
            function (string $key) use ($bundle): bool {
                $value = self::lookUp($bundle, explode('.', $key));

                return ! is_string($value) || $value === '';
            },
        ));

        $this->assertSame([], $missing, 'The Client Area shows only its English default for these keys.');
    }

    /**
     * The value of a key as i18next finds it: a segment of the bundle may itself hold a dot
     * (`heading.instance` has `advanced.projectUsage.server`), so every split of the remaining segments is tried.
     *
     * @param  list<string>  $segments
     */
    private static function lookUp(mixed $node, array $segments): mixed
    {
        if ($segments === []) {
            return $node;
        }
        if (! is_array($node)) {
            return null;
        }
        for ($length = 1; $length <= count($segments); $length++) {
            $key = implode('.', array_slice($segments, 0, $length));
            if (array_key_exists($key, $node)) {
                $value = self::lookUp($node[$key], array_slice($segments, $length));
                if (is_string($value)) {
                    return $value;
                }
            }
        }

        return null;
    }
}
