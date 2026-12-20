<?php

namespace PanelAlpha\ClientArea\UserApi\Tools\Engine;

use PanelAlpha\ClientArea\Hosting\ServerAccountService;
use PanelAlpha\ClientArea\Hosting\WordPressConstants;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\UserApi\NativeAnswer;
use PanelAlpha\ClientArea\UserApi\Tools\McpToolCall;
use Throwable;

/**
 * For the Engine's MySQL user rename and password change: the Engine does not
 * rewrite wp-config.php, so a WordPress site whose own database user changed
 * would lose its database. As the Client Area's user update does
 * ({@see ServerAccountService::updateUser()}), the site's `DB_USER` is read
 * before the change, and when it names this user wp-config.php follows a 2xx
 * answer ({@see followInWordPress()}).
 */
trait FollowsWordPressDatabaseUser
{
    protected function call(McpToolCall $call): NativeAnswer
    {
        $project = $call->project;
        $user = Payload::nullableString($call->arguments['dbuser'] ?? null);

        $siteUser = null;
        if ($project !== null && $user !== null && $project->type === Application::TYPE_WORDPRESS) {
            try {
                $siteUser = WordPressConstants::get($project, 'DB_USER');
            } catch (Throwable $e) {
                // No readable wp-config.php (WordPress not installed, or
                // broken): the user is changed alone, as before.
                report($e);
            }
        }

        $answer = parent::call($call);

        // The Engine takes the user with or without the project prefix.
        if ($project !== null && $siteUser !== null && $answer->status >= 200 && $answer->status < 300
            && in_array($siteUser, [$user, $project->mysqlPrefix().$user], true)) {
            $this->followInWordPress($project, $call, $answer);
        }

        return $answer;
    }

    /**
     * Write the change into the site's wp-config.php: the user the site
     * connects as has just been changed.
     */
    abstract protected function followInWordPress(Application $project, McpToolCall $call, NativeAnswer $answer): void;
}
