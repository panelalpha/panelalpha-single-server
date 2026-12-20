<?php

namespace PanelAlpha\ClientArea\Http\Controllers\Project;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use PanelAlpha\ClientArea\Http\Requests\Project\WordPress\AutoUpdateRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\WordPress\CoreUpdateRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\WordPress\InstallAssetRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\WordPress\SiteNameRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\WordPress\SearchEngineIndexingRequest;
use PanelAlpha\ClientArea\Http\Requests\Project\WordPress\ToggleStatusRequest;
use PanelAlpha\ClientArea\Contracts\WordPressSsoRestriction;
use PanelAlpha\ClientArea\Http\Requests\Project\WordPress\UserSsoRequest;
use Illuminate\Routing\Controller;
use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Http\Concerns\RequiresWordPressProject;
use PanelAlpha\ClientArea\Http\Middleware\LogSecretReveal;
use PanelAlpha\ClientArea\Http\RequestActivity;
use PanelAlpha\ClientArea\Http\Requests\WordPress\SecretRevealRequest;
use PanelAlpha\ClientArea\Http\Requests\WordPress\WordPressConfigCreateRequest;
use PanelAlpha\ClientArea\Http\Requests\WordPress\WordPressConfigDeleteRequest;
use PanelAlpha\ClientArea\Http\Requests\WordPress\WordPressConfigSetRequest;
use PanelAlpha\ClientArea\Http\Requests\WordPress\WordPressUserRequest;
use PanelAlpha\ClientArea\Http\Requests\WordPress\WordPressUserUpdateRequest;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\ProjectSecrets;
use PanelAlpha\ClientArea\Projects\ProjectWordPressDetails;
use PanelAlpha\ClientArea\Projects\WordPressService;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\DemoMode;
use PanelAlpha\EngineClient\Exceptions\EngineRequestException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * WordPress management for a project, backed by the
 * Engine `[wp]` endpoints. Reads and the simple settings keep their old
 * `wordpress.*` privileges.
 */
final class WordPressController extends Controller
{
    use RequiresWordPressProject;

    public const string WORDPRESS_USER_NOT_FOUND = 'WordPress has no user with this ID.';

    public const string PASSWORD_RESET_RUNNING = 'A password reset of this WordPress user is already running; try again when it has finished.';

    /** One reset of a WordPress user's password at a time; longer than the Engine call can take. */
    public const string PASSWORD_RESET_LOCK = 'wordpress-user-password-reset:';

    private const int PASSWORD_RESET_LOCK_SECONDS = 120;

    public const string PASSWORD_RESET_BODY_REFUSED = 'A password reset sets a new random password; to choose the password, update the user with it instead.';

    /** WordPress loads a must-use plugin itself: WP-CLI can neither deactivate nor delete it. */
    public const string MUST_USE_REFUSAL = 'Plugin "%s" is a must-use plugin: WordPress always loads it, so it cannot be disabled or removed.';

    /** WP-CLI's `plugin activate` does not see a must-use plugin and says it "could not be found". */
    public const string MUST_USE_ACTIVATE = 'Plugin "%s" is a must-use plugin: WordPress always loads it, so it is always active.';

    /** WordPress does not update a must-use plugin: a queued update of one only fails later. */
    public const string MUST_USE_UPDATE = 'Plugin "%s" is a must-use plugin: WordPress does not update it, it is updated with whatever put it in place, such as your hosting panel.';

    public function __construct(
        private readonly WordPressService $wordpress,
        private readonly WordPressSsoRestriction $ssoRestriction,
        private readonly ProjectSecrets $secrets,
        private readonly ProjectWordPressDetails $wordpressDetails,
    ) {
        // `setSiteName` serves every project: the panel name belongs to any
        // project type, and only the `blogname` write is WordPress-specific
        // (the service branches).
        $this->requireWordPressProject(['setSiteName']);
    }

    public function updates(Application $application): JsonResponse
    {
        return response()->json(['data' => $this->wordpress->updates($application)]);
    }

    public function maintenanceMode(Application $application): JsonResponse
    {
        return response()->json($this->wordpress->maintenance($application));
    }

    public function setMaintenanceMode(ToggleStatusRequest $request, Application $application): JsonResponse
    {
        $params = $request->validated();
        $this->wordpress->setMaintenance($application, (bool) $params['status']);

        return response()->json(['success' => true]);
    }

    public function debugMode(Application $application): JsonResponse
    {
        return response()->json($this->wordpress->debugMode($application));
    }

    public function setDebugMode(ToggleStatusRequest $request, Application $application): JsonResponse
    {
        $params = $request->validated();
        $this->wordpress->setDebugMode($application, (bool) $params['status']);

        return response()->json(['success' => true]);
    }

    public function searchEngineIndexing(Application $application): JsonResponse
    {
        return response()->json($this->wordpress->searchEngineIndexing($application));
    }

    public function setSearchEngineIndexing(SearchEngineIndexingRequest $request, Application $application): JsonResponse
    {
        $this->wordpress->setSearchEngineIndexing($application, $request->indexing());

        return response()->json(['success' => true]);
    }

    public function autoUpdate(Application $application): JsonResponse
    {
        return response()->json(['data' => $this->wordpress->autoUpdate($application)]);
    }

    public function setAutoUpdate(AutoUpdateRequest $request, Application $application): JsonResponse
    {
        $params = $request->validated();
        $this->wordpress->setAutoUpdate($application, $params);

        return response()->json(['success' => true]);
    }

    /** The status channel of an install: one that failed and left nothing stays listed a while with `install: failed`. */
    public function plugins(Application $application): JsonResponse
    {
        return response()->json(['data' => $this->wordpress->plugins($application, withFailedInstalls: true)]);
    }

    public function searchPlugins(Application $application, string $term): JsonResponse
    {
        return response()->json(['data' => $this->wordpress->searchPlugins($application, $term)]);
    }

    public function themes(Application $application): JsonResponse
    {
        return response()->json(['data' => $this->wordpress->themes($application, withFailedInstalls: true)]);
    }

    public function searchThemes(Application $application, string $term): JsonResponse
    {
        return response()->json(['data' => $this->wordpress->searchThemes($application, $term)]);
    }

    public function setSiteName(SiteNameRequest $request, Application $application): JsonResponse
    {
        $params = $request->validated();
        $this->wordpress->setSiteName($application, Payload::string($params['name'] ?? ''));

        return response()->json(['success' => true]);
    }

    public function clearCache(Application $application): JsonResponse
    {
        $this->wordpress->clearCache($application);

        return response()->json(['success' => true]);
    }

    public function installationDetails(Application $application): JsonResponse
    {
        return response()->json(['data' => $this->wordpress->installationDetails($application)]);
    }

    /**
     * POST /projects/{id}/secrets/reveal: the value of one masked wp-config
     * secret, for this one answer only. The route confirms the password first
     * and its middleware logs every request, granted or refused.
     */
    public function revealSecret(SecretRevealRequest $request, Application $application): JsonResponse
    {
        $secret = Payload::string($request->validated()['secret'] ?? '');

        // The granted entry of the project's log; a refusal is recorded by the
        // route's `log-secret-reveal` middleware.
        RequestActivity::attach(LogSecretReveal::grantedPayload(request()));

        return response()->json(['data' => [
            'secret' => $secret,
            'value' => $this->secrets->reveal($application, $secret),
        ]]);
    }

    public function activatePlugin(Application $application, string $plugin): JsonResponse
    {
        try {
            $this->wordpress->activatePlugin($application, $plugin);
        } catch (EngineValidationException|EngineRequestException $e) {
            // Only on a failure: the plugin list is read once WP-CLI refused.
            $this->refuseMustUse($application, $plugin, self::MUST_USE_ACTIVATE);
            throw $e;
        }

        return response()->json(['success' => true]);
    }

    public function deactivatePlugin(Application $application, string $plugin): JsonResponse
    {
        $this->refuseMustUse($application, $plugin, self::MUST_USE_REFUSAL);
        $this->wordpress->deactivatePlugin($application, $plugin);

        return response()->json(['success' => true]);
    }

    /**
     * WP-CLI can answer success and leave the plugin in place: the list read
     * after the delete decides, so the user is never told a plugin that is
     * still there was deleted.
     */
    public function deletePlugin(Application $application, string $plugin): JsonResponse
    {
        $this->refuseMustUse($application, $plugin, self::MUST_USE_REFUSAL);
        $warning = $this->wordpress->deletePlugin($application, $plugin);

        // The refreshed plugin list, as the old `PluginController::destroy`
        // answered; the CA feeds `response.data.data` straight into its table.
        $plugins = $this->wordpress->plugins($application);
        $this->wordpressDetails->pluginsChanged($application, $plugins);

        $stillListed = WordPressService::lists($plugins, $plugin);
        if ($stillListed) {
            $warning = sprintf(WordPressService::PLUGIN_STILL_INSTALLED, $plugin);
        }

        if ($warning === null) {
            return response()->json(['data' => $plugins]);
        }

        // The files are gone but the uninstall did not run: a refusal-shaped
        // answer shows the warning, with the refreshed list beside it.
        return response()->json(['message' => $warning, 'errors' => ['plugin' => [$warning]], 'data' => $plugins], 422);
    }

    /**
     * WordPress loads a must-use plugin itself (`status: must-use`, e.g. the
     * panel's own connector), and WP-CLI cannot manage it. A list the Engine
     * cannot give does not stop the call.
     *
     * @throws ValidationException
     */
    private function refuseMustUse(Application $application, string $plugin, string $refusal): void
    {
        try {
            // The rows of failed installs stay: the delete that may follow clears them.
            $rows = $this->wordpress->plugins($application, dropStaleStatuses: false);
        } catch (\Throwable $e) {
            report($e);

            return;
        }

        foreach ($rows as $row) {
            if (($row['name'] ?? null) === $plugin && ($row['status'] ?? null) === 'must-use') {
                throw ValidationException::withMessages(['plugin' => [sprintf($refusal, $plugin)]]);
            }
        }
    }

    /**
     * A demo panel is refused before the plugin list is read: it sends the Engine nothing for a change.
     */
    public function updatePlugin(Application $application, string $plugin): JsonResponse
    {
        DemoMode::refuse();
        $this->refuseMustUse($application, $plugin, self::MUST_USE_UPDATE);
        $this->wordpress->updatePlugin($application, $plugin);

        return response()->json(['success' => true], 202);
    }

    public function installPlugin(InstallAssetRequest $request, Application $application, string $name): JsonResponse
    {
        $params = array_merge(['slug' => $name], $request->validated());

        $this->wordpress->installPlugin($application, $params);

        return response()->json(['success' => true], 202);
    }

    /**
     * GET /projects/{application}/wordpress/themes/{theme}/screenshot – the
     * theme's screenshot, or the placeholder the old panel served when it ships
     * none. The CA builds this URL by hand for an `<img>`, so an `/instances`
     * alias exists (old ThemeController::screenshot).
     */
    public function themeScreenshot(Application $application, string $theme): Response
    {
        $shot = $this->wordpress->themeScreenshot($application, $theme);

        if ($shot === null) {
            // 1x1 transparent GIF, the old panel's "preview not available".
            $gif = (string) hex2bin('4749463839610100010000000021f90401000000002c00000000010001000002010000');

            return response($gif, 200, [
                'Content-Type' => 'image/gif',
                'Cache-Control' => 'private, max-age=604800',
            ]);
        }

        /** @var int<100, 599> $status */
        $status = $shot->status();

        return response($shot->body(), $status, array_filter([
            'Content-Type' => $shot->header('Content-Type') ?: null,
            'Cache-Control' => 'private, max-age=604800',
        ]));
    }

    public function activateTheme(Application $application, string $theme): JsonResponse
    {
        $this->wordpress->activateTheme($application, $theme);

        return response()->json(['success' => true]);
    }

    public function deleteTheme(Application $application, string $theme): JsonResponse
    {
        $this->wordpress->deleteTheme($application, $theme);

        return response()->json(['success' => true]);
    }

    public function updateTheme(Application $application, string $theme): JsonResponse
    {
        $this->wordpress->updateTheme($application, $theme);

        return response()->json(['success' => true], 202);
    }

    public function installTheme(InstallAssetRequest $request, Application $application, string $name): JsonResponse
    {
        $params = array_merge(['slug' => $name], $request->validated());

        $this->wordpress->installTheme($application, $params);

        return response()->json(['success' => true], 202);
    }

    public function updateCore(CoreUpdateRequest $request, Application $application): JsonResponse
    {
        $params = $request->validated();

        $this->wordpress->updateCore($application, $params);

        return response()->json(['success' => true], 202);
    }

    public function config(Application $application): JsonResponse
    {
        return response()->json(['data' => $this->wordpress->config($application)]);
    }

    public function createConfig(WordPressConfigCreateRequest $request, Application $application): JsonResponse
    {
        $this->wordpress->createConfig($application, $request->validated());

        return response()->json(['success' => true]);
    }

    public function setConfig(WordPressConfigSetRequest $request, Application $application, string $name): JsonResponse
    {
        $this->wordpress->setConfig($application, $name, $request->validated());

        return response()->json(['success' => true]);
    }

    public function deleteConfig(WordPressConfigDeleteRequest $request, Application $application, string $name): JsonResponse
    {
        // Old `ConfigController::destroy`: `type` is required and must be one of
        // constant/variable; the CA sends it in the DELETE body
        // (ConfigActionsMixin.js:41-45).
        $this->wordpress->deleteConfig($application, $name, Payload::string($request->validated()['type'] ?? ''));

        return response()->json(['success' => true]);
    }

    /**
     * GET /projects/{id}/wordpress/plugins/new/featured (old
     * `showFromPackagesList`): the plugins of the admin's packages for the
     * project's plan and service that the project does not have; Community has no
     * packages, so it is empty – the CA shows no featured
     * cards.
     */
    public function featuredPlugins(Application $application): JsonResponse
    {
        return response()->json(['data' => $this->wordpress->featuredPlugins($application)]);
    }

    /**
     * GET /projects/{id}/wordpress/themes/new/featured (old
     * `ThemeController::showFromPackagesList`), as the plugins.
     */
    public function featuredThemes(Application $application): JsonResponse
    {
        return response()->json(['data' => $this->wordpress->featuredThemes($application)]);
    }

    public function users(Request $request, Application $application): JsonResponse
    {
        // The old `role`/`for_sso` filters. The Engine has no `for_sso`: the SSO
        // picker of a user limited to one WordPress user lists only that user.
        $role = $request->query('role');
        $forSso = filter_var($request->query('for_sso', false), FILTER_VALIDATE_BOOLEAN);
        $user = $request->user();
        $only = $forSso && $user !== null ? $this->ssoRestriction->wordPressUserIdFor($user, $application) : null;

        return response()->json(['data' => $this->wordpress->users(
            $application,
            is_string($role) && $role !== '' ? $role : null,
            $only,
        )]);
    }

    public function createUser(WordPressUserRequest $request, Application $application): JsonResponse
    {
        $this->wordpress->createUser($application, $request->validated());

        return response()->json(['success' => true]);
    }

    public function updateUser(WordPressUserUpdateRequest $request, Application $application, string $userId): JsonResponse
    {
        $this->wordpress->updateUser($application, $userId, $request->validated());

        return response()->json(['success' => true]);
    }

    public function deleteUser(Application $application, string $userId): JsonResponse
    {
        $this->wordpress->deleteUser($application, $userId);

        return response()->json(['success' => true]);
    }

    /**
     * One password reset per user at a time; only the last Engine call's password would work. Others get 409.
     */
    public function resetUserPassword(Request $request, Application $application, string $userId): JsonResponse
    {
        // A reset sets a random password, so a `password` in the body (even an
        // empty one) is refused rather than silently ignored.
        $request->validate(['password' => ['prohibited']], ['password.prohibited' => self::PASSWORD_RESET_BODY_REFUSED]);

        $lock = Cache::lock(self::PASSWORD_RESET_LOCK.$application->id.':'.sha1($userId), self::PASSWORD_RESET_LOCK_SECONDS);
        if (! $lock->get()) {
            return response()->json(['message' => self::PASSWORD_RESET_RUNNING], 409);
        }

        try {
            $password = $this->wordpress->resetUserPassword($application, $userId);
        } finally {
            $lock->release();
        }

        return response()->json(['success' => true, 'new_password' => $password]);
    }

    public function userSsoUrl(UserSsoRequest $request, Application $application): JsonResponse
    {
        $params = $request->validated();
        $user = Payload::string($params['user'] ?? '');
        try {
            $result = $this->wordpress->userSsoUrl($application, $user);
        } catch (EngineValidationException|EngineRequestException $e) {
            // WP-CLI's answer for an unknown user starts with PHP notices, so a
            // user WordPress does not list gets a plain refusal; any other
            // failure stands.
            if ($this->wordPressUserMissing($application, $user)) {
                throw ValidationException::withMessages(['user' => [self::WORDPRESS_USER_NOT_FOUND]]);
            }
            throw $e;
        }

        return response()->json(['data' => ['sso_url' => $result['url'] ?? $result['sso_url'] ?? null]]);
    }

    /**
     * Whether WordPress's user list (`wp user list`) lacks the id; false when
     * the list cannot be read.
     */
    private function wordPressUserMissing(Application $application, string $user): bool
    {
        try {
            return $this->wordpress->users($application, null, Payload::int($user) ?? 0) === [];
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }
}
