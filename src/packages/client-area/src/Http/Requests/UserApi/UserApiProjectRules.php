<?php

namespace PanelAlpha\ClientArea\Http\Requests\UserApi;

use Closure;
use PanelAlpha\ClientArea\Access\PlanFeature;
use PanelAlpha\ClientArea\Contracts\PanelUser;
use PanelAlpha\ClientArea\Contracts\PlanFeatures;
use PanelAlpha\ClientArea\Mcp\McpProjectScope;
use PanelAlpha\ClientArea\Models\Application;

/**
 * The rules of a new token's `projects`: null or left out (every project of
 * the user, new ones included), or the projects the token is limited to, each
 * by its id (as `/projects/{id}` names it) or its Engine username (as MCP
 * tools name it). A project the user does not reach is refused (422), never
 * dropped: a key meant for one project must not reach the others. A plan
 * without {@see PlanFeature::PROJECT_SCOPED_KEYS} refuses any limit (422).
 */
final class UserApiProjectRules
{
    public const string NOT_OFFERED = 'Your plan does not offer keys limited to some projects. Leave projects out to make a key that reaches every project.';

    /**
     * @param  string  $presence  `sometimes` (left out: no limit) or `present` (the field must be sent)
     * @return array<string, mixed>
     */
    public static function rules(?PanelUser $user, McpProjectScope $scope, string $presence = 'sometimes'): array
    {
        return [
            'projects' => [$presence, 'nullable', 'array', 'list', 'min:1', 'max:500', static function (string $attribute, mixed $value, Closure $fail) use ($user, $scope): void {
                if (! is_array($value) || $user === null) {
                    return;
                }
                if (! app(PlanFeatures::class)->has(PlanFeature::PROJECT_SCOPED_KEYS)) {
                    $fail(self::NOT_OFFERED);

                    return;
                }
                $unknown = [];
                foreach ($value as $project) {
                    if ((is_int($project) || is_string($project)) && self::find($scope->reachable($user), $project) === null) {
                        $unknown[] = (string) $project;
                    }
                }
                if ($unknown !== []) {
                    $fail('You have no such project: '.implode(', ', array_slice($unknown, 0, 10)).(count($unknown) > 10 ? ', …' : '').'.');
                }
            }],
            'projects.*' => ['required', 'distinct', static function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_int($value) && ! (is_string($value) && $value !== '' && strlen($value) <= 255)) {
                    $fail('Each project is a project id or its username.');
                }
            }],
        ];
    }

    /**
     * The Engine usernames of the validated projects; null for no limit.
     *
     * @return list<string>|null
     */
    public static function value(mixed $projects, ?PanelUser $user, McpProjectScope $scope): ?array
    {
        if (! is_array($projects) || $user === null) {
            return null;
        }
        $reachable = $scope->reachable($user);
        $usernames = [];
        foreach ($projects as $project) {
            $application = (is_int($project) || is_string($project)) ? self::find($reachable, $project) : null;
            if ($application !== null) {
                $usernames[] = (string) $application->engine_username;
            }
        }

        return array_values(array_unique($usernames));
    }

    /**
     * @param  list<Application>  $reachable
     */
    private static function find(array $reachable, int|string $project): ?Application
    {
        foreach ($reachable as $application) {
            if (is_int($project) ? (int) $application->getKey() === $project : (string) $application->engine_username === $project) {
                return $application;
            }
        }

        return null;
    }
}
