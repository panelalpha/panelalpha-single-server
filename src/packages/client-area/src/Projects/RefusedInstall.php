<?php

namespace PanelAlpha\ClientArea\Projects;

use Illuminate\Validation\ValidationException;
use PanelAlpha\ClientArea\Models\Application;
use PanelAlpha\ClientArea\Models\WordPressInstall;
use PanelAlpha\ClientArea\Support\EngineErrors;
use PanelAlpha\ClientArea\Support\Payload;
use PanelAlpha\EngineClient\Exceptions\EngineException;
use PanelAlpha\EngineClient\Exceptions\EngineValidationException;

/**
 * A WordPress install refused after the domain step created its project. No
 * job runs for it, so the project is recorded as a failed install with the
 * reason; without that it reads as being created, and later as an active site
 * with nothing on it. The project stays the domain step's: a corrected form,
 * an import or a git deploy still takes it.
 */
final class RefusedInstall
{
    private const string MARK = 'refused';

    private const string WAY_OUT = 'WordPress was not installed: %s Delete this project and create the site again.';

    public static function record(Application $application, ValidationException|EngineException|EngineValidationException $refusal): void
    {
        $install = $application->wordpressInstall()->first();
        if ($install !== null && ! self::is($install)) {
            return;
        }

        WordPressInstall::query()->updateOrCreate(
            ['application_id' => $application->id],
            ['status' => WordPressInstall::FAILED, 'params' => [self::MARK => true], 'error' => self::reason($refusal)],
        );
        $application->unsetRelation('wordpressInstall');
    }

    public static function is(?WordPressInstall $install): bool
    {
        return $install !== null
            && $install->status === WordPressInstall::FAILED
            && ($install->params[self::MARK] ?? false) === true;
    }

    /**
     * The import or git deploy that takes the project over replaces the refusal.
     */
    public static function forget(Application $application): void
    {
        if (self::is($application->wordpressInstall)) {
            $application->wordpressInstall()->delete();
            $application->unsetRelation('wordpressInstall');
        }
    }

    /**
     * The refused form was not kept, so there is nothing to run again.
     *
     * @throws ValidationException
     */
    public static function refuseRetry(?WordPressInstall $install): void
    {
        if (self::is($install)) {
            throw ValidationException::withMessages([sprintf(self::WAY_OUT, Payload::string($install?->error))]);
        }
    }

    private static function reason(ValidationException|EngineException|EngineValidationException $refusal): string
    {
        return $refusal instanceof ValidationException
            ? Payload::string(collect($refusal->errors())->flatten()->first())
            : EngineErrors::message($refusal);
    }
}
