<?php

namespace PanelAlpha\ClientArea\Mcp;

use PanelAlpha\ClientArea\Contracts\ApplicationRepository;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Projects\StagingService;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\ClientArea\Support\SelfProject;

/**
 * The reach of a user's Connect AI tokens on one Engine: every
 * project of that user – live and staging – and nothing else.
 *
 * The user ↔ project relation is the edition's (`ApplicationRepository`, Community:
 * every project; Pro: the projects linked to the user), read from the mirror
 * only (`refresh: false`), so the scope never calls the Engine. The panel's own
 * project is never in it: the sync already skips it, and it is dropped here
 * again so a repository that returned it could not hand an AI client the
 * panel itself. A project that runs a panel is dropped
 * too, whatever its name and whoever installed it: its mirrored details carry
 * the panel archive's platform or the `PANELALPHA_SELF_PROJECT` override of a
 * `pae` deploy (`Application::isPanelInstallation()`).
 *
 * Never null: a token is always minted scoped, and an empty list means no
 * project (the Engine's `project` marker without names).
 */
final class McpProjectScope
{
    public function __construct(private readonly ApplicationRepository $applications) {}

    /**
     * The sorted, unique Engine usernames the user's tokens on this Engine may
     * reach. `$chosen` limits that to the projects a token was given (null:
     * every one); a chosen project the user no longer has drops out.
     *
     * @param  list<string>|null  $chosen
     * @return list<string>
     */
    public function for(PanelUser $user, int $engineId, ?array $chosen = null): array
    {
        // A numeric username is an int key; the Engine's names are strings.
        $usernames = array_map(static fn (int|string $username): string => (string) $username, array_keys($this->projects($user, $engineId)));
        if ($chosen !== null) {
            $usernames = array_values(array_intersect($usernames, $chosen));
        }

        return $usernames;
    }

    /**
     * The projects a token on this Engine may be given, for a choice: the
     * Engine username with the project's name and domain, sorted by username.
     *
     * @return list<array{username: string, name: string, domain: string|null}>
     */
    public function choices(PanelUser $user, int $engineId): array
    {
        $choices = [];
        foreach ($this->projects($user, $engineId) as $username => $application) {
            $choices[] = [
                'username' => (string) $username,
                // The name the project list shows (ProjectPresenter): without a
                // stored name the picker labelled the row with its domain twice.
                'name' => StagingService::displayName($application),
                'domain' => Payload::nullableString($application->domain),
            ];
        }

        return $choices;
    }

    /**
     * The projects a user MCP key may be limited to, on every server, as
     * {@see choices()} answers them: one row per Engine username (a key's
     * limit names usernames), sorted by it.
     *
     * @return list<array{username: string, name: string, domain: string|null}>
     */
    public function everyChoice(PanelUser $user): array
    {
        $choices = [];
        foreach ($this->reachable($user) as $application) {
            $username = (string) $application->engine_username;
            $choices[$username] ??= [
                'username' => $username,
                // The name the project list shows (ProjectPresenter): without a
                // stored name the picker labelled the row with its domain twice.
                'name' => StagingService::displayName($application),
                'domain' => Payload::nullableString($application->domain),
            ];
        }
        ksort($choices, SORT_STRING);

        return array_values($choices);
    }

    /**
     * Every project the user's tokens may reach, on every Engine, in the
     * repository's order: the same reach as {@see for()}, for a caller that
     * looks a project up by its Engine username.
     *
     * @return list<Application>
     */
    public function reachable(PanelUser $user): array
    {
        return array_values(array_filter(
            $this->applications->forUser($user, refresh: false)->all(),
            static fn (Application $application): bool => self::inReach($application),
        ));
    }

    /**
     * @return array<array-key, Application> keyed by Engine username, sorted
     */
    private function projects(PanelUser $user, int $engineId): array
    {
        $projects = [];
        foreach ($this->applications->forUser($user, refresh: false) as $application) {
            if (Payload::int($application->engine_id) !== $engineId || ! self::inReach($application)) {
                continue;
            }

            $projects[(string) $application->engine_username] ??= $application;
        }

        ksort($projects, SORT_STRING);

        return $projects;
    }

    private static function inReach(Application $application): bool
    {
        $username = Payload::nullableString($application->engine_username);

        return $username !== null && $username !== '' && ! SelfProject::matchesOn((int) $application->engine_id, $username) && ! $application->isPanelInstallation();
    }
}
